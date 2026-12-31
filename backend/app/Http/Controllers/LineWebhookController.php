<?php

namespace App\Http\Controllers;

use App\Helpers\FeatureFlag;
use App\Models\Student;
use App\Services\Line\BindingReply;
use App\Services\Line\LinePush;
use App\Services\Line\ParentMessageLog;
use App\Services\Line\BindingAttempt;
use App\Models\StudentLineBinding;
use App\Models\SystemSetting;
use App\Services\ParentBinding\BindingRequestService;
use App\Services\ParentBinding\ParentBindingObservability;
use App\Services\ParentBinding\LineBindingWriter;
use App\Services\ParentBinding\LinePairingService;
use App\Services\ParentBinding\LineSubjectLockTimeoutException;
use App\Services\ParentBinding\LineSiblingLinkUnavailable;
use App\Support\ParentBinding\ParentBindingCodes;
use App\Support\LineNotifySettings;
use App\Support\StudentContactPhone;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class LineWebhookController extends Controller
{
    private const BIND_LABEL = '綁定孩子';

    // ─────────────────────────────────────────────────────────────────────────
    // Webhook: POST /api/v1/line/webhook/{campusId}
    // ─────────────────────────────────────────────────────────────────────────

    // Domain-based webhook: POST /api/v1/line/webhook (no campusId, detect from Host header)
    public function handleDomainBased(Request $request)
    {
        $host = $request->getHost(); // e.g. daan.lifenet.com.tw
        // Match against Campus.URL — strip scheme and trailing slash, compare host portion
        $campus = \Illuminate\Support\Facades\DB::table('Campus')
            ->where(function ($q) {
                $q->whereNull('is_test')->orWhere('is_test', false);
            })
            ->whereNotNull('URL')
            ->where('URL', '!=', '')
            ->get()
            ->first(function ($c) use ($host) {
                $parsed = parse_url($c->URL ?? '', PHP_URL_HOST);
                // Also allow subdomain match: daan.lifenet.com.tw matches alltrue.daan.lifenet.com.tw
                if (!$parsed) return false;
                return $parsed === $host
                    || str_ends_with($parsed, '.' . $host)
                    || str_ends_with($host, '.' . ltrim($parsed, 'alltrue.'));
            });

        if (!$campus) {
            // Fallback: use current app campus (single-campus deployment)
            $appUrl = config('app.url', '');
            $appHost = parse_url($appUrl, PHP_URL_HOST);
            $campus = \Illuminate\Support\Facades\DB::table('Campus')
                ->where(function ($q) {
                    $q->whereNull('is_test')->orWhere('is_test', false);
                })
                ->where(function ($q) use ($host, $appHost) {
                    $q->where('URL', 'LIKE', '%' . $host . '%')
                        ->orWhere('URL', 'LIKE', '%' . ($appHost ?? '') . '%');
                })
                ->first();
        }

        if (!$campus) {
            return response()->json(['message' => 'Campus not found for host: ' . $host], 404);
        }

        return $this->handle($request, $campus->id);
    }

    public function handle(Request $request, int $campusId)
    {
        $campus = $this->getCampus($campusId);
        if (!$campus) {
            return response()->json(['message' => 'Campus not found'], 404);
        }

        // SEC-AUDIT-004 (#973): fail CLOSED. Previously, a campus with no configured
        // channel secret skipped verification entirely and processed events unsigned —
        // so a forged follow/message payload could drive the student-binding flow.
        // A webhook for an unconfigured campus is now rejected, and the HMAC compare
        // is constant-time.
        $channelSecret = $campus->messaging_channel_secret ?? '';
        if ($channelSecret === '') {
            \Illuminate\Support\Facades\Log::warning('line.webhook.no_secret', ['campus_id' => $campusId]);
            return response()->json(['message' => 'Webhook not configured'], 503);
        }
        $signature = $request->header('X-Line-Signature');
        $expected  = base64_encode(hash_hmac('sha256', $request->getContent(), $channelSecret, true));
        if (!is_string($signature) || !hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Invalid signature'], 400);
        }

        $events = $request->input('events', []);
        foreach ($events as $event) {
            $this->processEvent($event, $campus);
        }

        return response()->json(['status' => 'ok']);
    }

    private function processEvent(array $event, object $campus): void
    {
        $type       = $event['type'] ?? '';
        $lineUserId = $event['source']['userId'] ?? null;
        if (!$lineUserId) return;

        switch ($type) {
            case 'follow':
                $this->handleFollow($lineUserId, $campus);
                break;
            case 'message':
                $text        = $event['message']['text'] ?? '';
                $replyToken  = $event['replyToken'] ?? null;
                try {
                    $this->handleMessage($lineUserId, $text, $replyToken, $campus, (int) ($event['timestamp'] ?? now()->getTimestampMs()));
                } catch (\Throwable $e) {
                    if (is_string($text) && (str_starts_with(trim($text), '綁定') || BindingAttempt::nearMiss($text) || BindingAttempt::containsCode($text))) {
                        BindingReply::interrupted((int) $campus->id);
                    }
                    throw $e;
                }
                app(ParentMessageLog::class)->record($event, (int) $campus->id);
                break;
            case 'unsend':
                app(ParentMessageLog::class)->forget($event, (int) $campus->id);
                break;
        }
    }

    // ── Event handlers ───────────────────────────────────────────────────────

    private function handleFollow(string $lineUserId, object $campus): void
    {
        $studentIds = StudentLineBinding::where('line_user_id', $lineUserId)
            ->verified()
            ->where('campus_id', $campus->id)
            ->pluck('student_id');
        $students = $studentIds->isNotEmpty()
            ? Student::whereIn('id', $studentIds)->get()
            : collect();
        $notice = app(ParentMessageLog::class)->notice((int) $campus->id);

        if ($students->isNotEmpty()) {
            $names = $students->pluck('name')->implode('、');
            $this->sendFlexMessage(
                $lineUserId,
                "歡迎回來！",
                "已綁定學生：{$names}\n點選下方按鈕查看 {$campus->name} 的學習狀況 📚\n\n如需綁定其他孩子，請輸入「綁定 學生姓名 家長手機」。" . $notice,
                $this->getPortalUrl($campus),
                $campus
            );
            return;
        }

        if (BindingRequestService::enabled((int) $campus->id)) {
            $this->sendFlexMessage($lineUserId, "歡迎加入 {$campus->name}",
                "點下方按鈕填孩子的姓名和您的手機，分校確認後就完成綁定。\n\n綁定後可以在 LINE 查看課表、出缺勤和學習評量。" . $notice,
                $this->bindRequestUrl($campus), $campus, self::BIND_LABEL);
            return;
        }

        $this->sendMessage(
            $lineUserId,
            "您好！歡迎加入 {$campus->name} LINE 官方帳號。\n\n" .
            (FeatureFlag::enabled(LinePairingService::FLAG, (int) $campus->id) ? "掃 QR code 進來的，直接送出畫面上的文字就完成綁定。\n沒有 QR code，" : '') .
            "請輸入「綁定 學生姓名 家長手機」來連結您孩子的帳號。\n" .
            "例如：綁定 王小明 0912345678\n\n" .
            "綁定後即可透過 LINE 查看剩餘堂數、出缺勤記錄與學習評量。\n" .
            "如有多位孩子，可重複綁定。" . $notice,
            $campus
        );
    }

    private function handleMessage(string $lineUserId, string $text, ?string $replyToken, object $campus, int $sentAtMs): void
    {
        $trimmed = trim($text);
        // 貼圖、圖片等非文字事件沒有 text，不應自動回覆（避免洗版）
        if ($trimmed === '') {
            return;
        }

        // TrimStrings handles edge whitespace. Never guess at a name, code or phone containing invisible separators.
        if (str_starts_with($trimmed, '綁定') && preg_match('/[\x{200B}\x{FEFF}\x{2060}]/u', $trimmed)) {
            $this->replyMessage($replyToken, '文字中有隱藏字元。請直接輸入「綁定 學生姓名 家長手機」，各欄之間留一個空格。', $campus);
            return;
        }

        // PB-06 (#1442): the filled-in form arrives as this message, so LINE itself says who is asking.
        if (str_starts_with($trimmed, '綁定申請') && BindingRequestService::enabled((int) $campus->id)) {
            $this->handleBindingRequest($lineUserId, $trimmed, $replyToken, $campus, $sentAtMs);
            return;
        }
        if (($trimmed === '綁定' || $trimmed === self::BIND_LABEL) && BindingRequestService::enabled((int) $campus->id)) {
            $this->replyFlexMessage($replyToken, self::BIND_LABEL, '點下方按鈕填孩子的姓名和您的手機，分校確認後就完成綁定。',
                $this->bindRequestUrl($campus), $campus, self::BIND_LABEL);
            return;
        }

        // PB-05: one-time code from the staff-issued chat link. Never logged or echoed.
        if (preg_match('/^綁定碼\s*([0-9A-Za-z]{16})$/u', $trimmed, $m)) {
            $this->handleBindingByCode($lineUserId, $m[1], $replyToken, $campus);
            return;
        }

        // A bare code with the wrong length must stay silent. A 17th character is not a closing quote.
        if (preg_match('/^綁定碼\s*[0-9A-Za-z]+$/u', $trimmed)) return;

        if (BindingAttempt::containsCode($trimmed)) {
            $this->replyMessage($replyToken, '請重新開啟分校提供的連結，直接送出綁定碼，不要加引號或其他文字。', $campus);
            return;
        }

        // 綁定 {StudentID} {Phone}
        if (preg_match('/^綁定\s+(\d+)\s+([\d\-\+]+)$/', $trimmed, $m)) {
            $this->handleBindingById($lineUserId, (int) $m[1], $m[2], $replyToken, $campus);
            return;
        }
        // 綁定 {StudentID} only (no phone)
        if (preg_match('/^綁定\s+(\d+)$/', $trimmed, $m)) {
            $this->replyMessage(
                $replyToken,
                '為保護學生資料，綁定時請一起附上家長手機，例如：「綁定 1234 0912345678」。',
                $campus
            );
            return;
        }
        // 綁定 {姓名} {Phone}
        if (preg_match('/^綁定\s+(.+?)\s+([\d\-\+]+)$/u', $trimmed, $m)) {
            $this->handleBindingByName($lineUserId, trim($m[1]), $m[2], $replyToken, $campus);
            return;
        }
        // 綁定 {姓名} only (no phone)
        if (preg_match('/^綁定\s+(.+)$/u', $trimmed, $m)) {
            $this->replyMessage(
                $replyToken,
                '為保護學生資料，綁定時請一起附上家長手機，例如：「綁定 王小明 0912345678」。',
                $campus
            );
            return;
        }

        if (preg_match('/^綁定(?:$|\s)/u', $trimmed)) {
            $this->replyMessage($replyToken, '請在一則訊息中輸入「綁定 學生姓名 家長手機」，各欄之間留一個空格。', $campus);
            return;
        }

        // #6828: a bind attempt the patterns above cannot read (no space, a colon, quotes, words in front) used to get
        // no answer at all, so the parent and the campus could not tell it from a lost message.
        if (BindingAttempt::nearMiss($trimmed)) {
            $this->replyMessage($replyToken, '還差一點，請只輸入「綁定 學生姓名 家長手機」，各欄之間留一個空格，例如：綁定 王小明 0912345678。', $campus);
            return;
        }

        // 一般聊天不回覆：避免家長每傳一句就收到「綁定／入口」洗版。
        // 新用戶加好友時由 follow 事件說明綁定；已綁定者由綁定成功／歡迎回來訊息帶入口即可。
    }

    private function handleBindingByName(string $lineUserId, string $name, string $phone, ?string $replyToken, object $campus): void
    {
        $obs = app(ParentBindingObservability::class);
        $cid = $obs->newCorrelationId();
        $normalized = preg_replace('/[^0-9]/', '', $phone) ?? '';
        // #5572 sibling: a 4-byte character can never be in the 3-byte name column and makes MySQL fail with error 1267;
        // answer as "no such student". Never strip it: the remainder could be another student's name.
        $candidates = \App\Support\Utf8mb3SearchSanitizer::hasFourByte($name) ? collect()
            : Student::whereRaw('TRIM(name) = ?', [$name])->where('CampusID', $campus->id)->get();
        $c = $obs->classifier()->classifyLineNameCandidates($candidates, $normalized, (int) $campus->id, fn (int $sid) => $this->isAlreadyBound($sid, $lineUserId, (int) $campus->id));
        $obs->observe($cid, ParentBindingCodes::CHANNEL_LINE, ParentBindingCodes::METHOD_NAME, $c, $normalized !== '' ? $normalized : null);
        if ($c['outcome'] === ParentBindingCodes::OUTCOME_FAILURE) {
            // 不論是查無此人、手機不符、未登記手機或在他校，都回同一句：避免用回覆文字探測學生是否存在（no enumeration）。
            // 精確原因仍由 ParentBindingObservability 記錄給分校（綁定管理）。
            // 格式錯誤只看輸入本身（手機沒有任何數字），不看查詢結果，否則回覆差異會洩漏學生是否存在。
            if ($normalized === '') {
                $this->replyMessage($replyToken, "還差一點，請照這個格式輸入「綁定 學生姓名 手機號碼」，例如：綁定 王小明 0912345678。", $campus);
                return;
            }
            $this->replyMismatch($replyToken, $campus, '綁定 王小明 0912345678');
            return;
        }
        $student = $candidates->first(fn ($s) => StudentContactPhone::matchesNormalizedInput($s, $normalized));
        if (!$student) {
            $this->replyMismatch($replyToken, $campus, '綁定 王小明 0912345678');
            return;
        }
        $this->bindWithSiblings($student, $c['outcome'] === ParentBindingCodes::OUTCOME_NOOP, $lineUserId, $normalized, $replyToken, $campus);
    }

    private function handleBindingById(string $lineUserId, int $studentId, string $phone, ?string $replyToken, object $campus): void
    {
        $obs = app(ParentBindingObservability::class);
        $cid = $obs->newCorrelationId();
        $normalized = preg_replace('/[^0-9]/', '', $phone) ?? '';
        $student = Student::where('id', $studentId)->first();
        $c = $obs->classifier()->classifyLineStudentId($student, $normalized, (int) $campus->id, fn (int $sid) => $this->isAlreadyBound($sid, $lineUserId, (int) $campus->id));
        $obs->observe($cid, ParentBindingCodes::CHANNEL_LINE, ParentBindingCodes::METHOD_STUDENT_ID, $c, $normalized !== '' ? $normalized : null);
        if ($c['outcome'] === ParentBindingCodes::OUTCOME_FAILURE) {
            // 格式錯誤只看輸入本身（手機沒有任何數字），不看查詢結果，否則回覆差異會洩漏學生是否存在。
            if ($normalized === '') {
                $this->replyMessage($replyToken, "還差一點，請照這個格式輸入「綁定 學生代號 手機號碼」，例如：綁定 1234 0912345678。", $campus);
                return;
            }
            $this->replyMismatch($replyToken, $campus, '綁定 1234 0912345678');
            return;
        }
        $this->bindWithSiblings($student, $c['outcome'] === ParentBindingCodes::OUTCOME_NOOP, $lineUserId, $normalized, $replyToken, $campus);
    }

    /**
     * #6695: the typed phone proved this child, so the campus's other enabled children with the same contact phone are
     * bound in the same message. Only for a match by phone; a QR scan proves no phone and must never come here.
     */
    private function bindWithSiblings(Student $student, bool $alreadyBound, string $lineUserId, string $phone, ?string $replyToken, object $campus): void
    {
        $writer = app(LineBindingWriter::class);
        $bound = collect();
        if (!$alreadyBound) {
            $writer->bind($student, $lineUserId);
            $bound->push($student);
        }
        if ((int) $student->enable === 1) {
            try {
                $bound = $bound->concat($writer->bindSiblings((int) $student->id, (int) $campus->id, $lineUserId, $phone, 'line_webhook',
                    fn () => $writer->unboundSiblings((int) $campus->id, $lineUserId, $phone)));
            } catch (LineSiblingLinkUnavailable | DeadlockException | QueryException $e) {
                // At the outermost transaction boundary Laravel rethrows MySQL's original query exception.
                if ($e instanceof QueryException && (int) ($e->errorInfo[1] ?? 0) !== 1213) {
                    throw $e;
                }
                // Rolled back together; the named child is bound and still gets its reply.
                Log::warning('line.sibling_bind.unavailable', ['campus_id' => (int) $campus->id, 'error_class' => $e::class]);
            } catch (LineSubjectLockTimeoutException $e) {
                // The named child is bound; sending the message again binds the rest.
                Log::warning('line.sibling_bind.lock_timeout', ['campus_id' => (int) $campus->id, 'student_id' => (int) $student->id]);
            }
        }
        if ($bound->isEmpty()) {
            $this->replyMessage($replyToken, "「{$student->name}」已經綁定過了喔！如需綁定其他孩子，請輸入「綁定 學生姓名 家長手機」。", $campus);
            return;
        }

        $names = $bound->pluck('name')->implode('、');
        $boundCount = $this->boundCount($lineUserId, $campus->id);
        $extra = $boundCount > 1 ? "\n\n目前已綁定 {$boundCount} 位學生，如需綁定更多孩子，請繼續輸入「綁定 學生姓名 家長手機」。" : "\n\n如有多位孩子，可繼續輸入「綁定 學生姓名 家長手機」。";
        $this->replyFlexMessage(
            $replyToken,
            "✅ 綁定成功！",
            "{$names} 的帳號已連結至 {$campus->name}，點選下方按鈕查看學習狀況 📚" . $extra,
            $this->getPortalUrl($campus),
            $campus
        );
    }

    private function handleBindingByCode(string $lineUserId, string $code, ?string $replyToken, object $campus): void
    {
        $campusId = (int) $campus->id;
        $fail = fn () => $this->replyMessage($replyToken, "這個綁定碼已經不能用了，請向 {$campus->name} 索取新的 QR code。", $campus);
        if (!FeatureFlag::enabled(LinePairingService::FLAG, $campusId)) {
            $fail();
            return;
        }
        // 10 attempts / 10 min per LINE user (as Telegram), so a code cannot be guessed.
        if (!RateLimiter::attempt('line-pair:' . $campusId . ':' . hash('sha256', $lineUserId), 10, static fn () => true, 600)) {
            $this->replyMessage($replyToken, '嘗試次數過多，請 10 分鐘後再試。', $campus);
            return;
        }
        $pairing = app(LinePairingService::class);
        $credential = $pairing->find($code, $campusId);
        $student = $credential ? Student::where('id', $credential->student_id)->where('enable', 1)->where('CampusID', $campusId)->first() : null;
        if (!$credential || !$student) {
            $fail();
            return;
        }
        if ($this->isAlreadyBound((int) $student->id, $lineUserId, $campusId)) {
            $this->replyMessage($replyToken, "「{$student->name}」已經綁定過了喔！如需綁定其他孩子，請輸入「綁定 學生姓名 家長手機」。", $campus);
            return;
        }
        try {
            // #4335: acquire per-LINE lock outside DB::transaction() so pairing-code bind
            // and login/revoke always follow the same GET_LOCK -> InnoDB lock order.
            app(\App\Services\ParentBinding\LineSubjectAccessLock::class)->withLock($lineUserId, function () use ($student, $lineUserId, $pairing, $credential) {
                // Bind and consume commit together: a lost race on the code rolls the binding back.
                DB::transaction(function () use ($student, $lineUserId, $pairing, $credential) {
                    $binding = app(LineBindingWriter::class)->bind($student, $lineUserId, 'pairing_code');
                    if (!$pairing->consume($credential, (int) $binding->getKey())) {
                        throw new \RuntimeException('pairing code already consumed');
                    }
                });
            });
        } catch (\Throwable $e) {
            Log::warning('line.pairing_code.bind_failed', ['campus_id' => $campusId, 'error_class' => $e::class]);
            $fail();
            return;
        }
        $this->replyFlexMessage(
            $replyToken,
            "✅ 綁定成功！",
            "{$student->name} 的帳號已連結至 {$campus->name}，點選下方按鈕查看學習狀況 📚",
            $this->getPortalUrl($campus),
            $campus
        );
    }

    /**
     * 只把「本分校」的已驗證綁定當成已綁定。轉校後舊綁定的 campus_id 還是舊分校，
     * 不算已綁定 → 家長在新分校重新驗證時會走 LineBindingWriter::bind()，把那筆更新成新分校
     * （swipe-rfid LineIDs 只給刷卡分校的綁定，否則轉校家長永遠收不到）。
     */
    private function isAlreadyBound(int $studentId, string $lineUserId, int $campusId): bool
    {
        return StudentLineBinding::where('student_id', $studentId)
            ->where('line_user_id', $lineUserId)
            ->where('campus_id', $campusId)
            ->verified()
            ->exists();
    }

    /** Same answer for every kind of mismatch; where the campus takes requests it offers the form instead of a dead end. */
    private function replyMismatch(?string $replyToken, object $campus, string $example): void
    {
        if (BindingRequestService::enabled((int) $campus->id)) {
            $this->replyFlexMessage($replyToken, '還沒綁定成功',
                "姓名或手機和分校登記的不一樣。點下方按鈕送出申請，由 {$campus->name} 幫您確認。\n\n為保護學生資料，系統不會說明是哪一項不符。",
                $this->bindRequestUrl($campus), $campus, self::BIND_LABEL);
            return;
        }
        $this->replyMessage($replyToken, $this->bindMismatchReply($campus, $example), $campus);
    }

    private function bindRequestUrl(object $campus): string
    {
        return $this->resolveCampusBaseUrl($campus) . '/#/bind?campus=' . (int) $campus->id;
    }

    /** The answer is the same whether or not such a student exists. */
    private function handleBindingRequest(string $lineUserId, string $text, ?string $replyToken, object $campus, int $sentAtMs): void
    {
        $relationships = ['媽媽' => 'mother', '爸爸' => 'father', '其他家人' => 'other'];
        if (!preg_match('/^綁定申請\s+(\S.{0,31}?)\s+(媽媽|爸爸|其他家人)\s+(09\d{8})$/u', $text, $m)) {
            $this->replyFlexMessage($replyToken, '申請還沒送出', '內容不完整。請點下方按鈕重新填寫，再直接傳送，不要修改文字。',
                $this->bindRequestUrl($campus), $campus, self::BIND_LABEL);
            return;
        }
        $kept = app(BindingRequestService::class)->submit((int) $campus->id, $lineUserId, $m[1], $relationships[$m[2]], $m[3], $sentAtMs);
        $this->replyMessage($replyToken, $kept
            ? "已收到「{$m[1]}」的綁定申請。{$campus->name} 確認後，會在這裡通知您。"
            : '您已經送出好幾筆申請，請等分校確認完再送。', $campus);
    }

    /** @return array<string,mixed> a message with the button that opens this campus's parent portal */
    public function portalMessage(string $title, string $body, object $campus): array
    {
        return $this->buildFlexMessage($title, $body, $this->getPortalUrl($campus));
    }

    /**
     * 綁定比對失敗的統一回覆：告訴家長要檢查什麼、可以找誰，但不透露是姓名還是手機不符、
     * 學生是否存在或在哪一分校（避免被用來探測學生資料）。
     */
    private function bindMismatchReply(object $campus, string $example): string
    {
        return "在 {$campus->name} 找不到相符的資料，請檢查：\n"
            . "1. 學生姓名（或學生代號）要和報名時登記的一致\n"
            . "2. 手機要填報名時留給分校的「家長手機」，只輸入數字\n"
            . "範例：{$example}\n\n"
            . "為保護學生資料，系統不會說明是哪一項不符。若確認無誤仍無法綁定，可能是分校尚未登記或需要更新資料，請洽 {$campus->name} 主任協助。";
    }

    private function boundCount(string $lineUserId, int $campusId): int
    {
        return StudentLineBinding::where('line_user_id', $lineUserId)
            ->where('campus_id', $campusId)
            ->verified()
            ->count();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Director API: GET /api/v1/line/status
    // Director API: POST /api/v1/line/settings
    // ─────────────────────────────────────────────────────────────────────────

    public function status(Request $request): \Illuminate\Http\JsonResponse
    {
        // Accept explicit branch_id from query string (frontend passes currentBranch)
        $campusId = $request->query('branch_id') ? (int) $request->query('branch_id') : $this->getDirectorCampusId($request);
        if (!$campusId) {
            return response()->json(['message' => 'Campus not found'], 404);
        }
        // Verify director has access to this campus
        $authCampusIds = $request->attributes->get('auth_campus_ids', []);
        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin' && !in_array($campusId, array_map('intval', (array) $authCampusIds), true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $campus = $this->getCampus($campusId);
        if (!$campus) {
            return response()->json(['message' => 'Campus not found'], 404);
        }
        return response()->json($this->buildStatus($campus, $request));
    }

    public function saveSettings(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'branch_id'                => 'nullable|integer',
            'messaging_channel_token'  => 'nullable|string|max:512',
            'messaging_channel_secret' => 'nullable|string|max:64',
            'liff_id'                  => 'nullable|string|max:64',
        ]);

        $campusId = !empty($data['branch_id']) ? (int) $data['branch_id'] : $this->getDirectorCampusId($request);
        if (!$campusId) {
            return response()->json(['message' => 'Campus not found'], 404);
        }

        $authCampusIds = $request->attributes->get('auth_campus_ids', []);
        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin' && !in_array($campusId, array_map('intval', (array) $authCampusIds), true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $update = [];
        if (array_key_exists('messaging_channel_token', $data)) {
            $update['messaging_channel_token'] = $data['messaging_channel_token'] ?? '';
            \Illuminate\Support\Facades\Cache::forget('line_basic_id:' . $campusId); // a new channel means a new bot id for pairing links
        }
        if (array_key_exists('messaging_channel_secret', $data)) {
            $update['messaging_channel_secret'] = $data['messaging_channel_secret'] ?? '';
        }
        if (array_key_exists('liff_id', $data)) {
            $liffId = trim($data['liff_id'] ?? '');
            $update['LIFFID']   = $liffId;
            $update['LIFF_URL'] = $liffId ? "https://liff.line.me/{$liffId}" : '';
        }

        if (!empty($update)) {
            DB::table('Campus')->where('id', $campusId)->update($update);
        }

        $campus = $this->getCampus($campusId);
        return response()->json(['message' => 'LINE 設定已儲存', 'status' => $this->buildStatus($campus, $request)]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Director API: GET/PUT /api/v1/line/notify-settings
    // 每間分校的家長通知設定。主任只能改自己分校。
    // ─────────────────────────────────────────────────────────────────────────

    public function notifySettings(Request $request): \Illuminate\Http\JsonResponse
    {
        $campus = $this->authorizedCampus($request, $request->query('branch_id'));
        if ($campus instanceof \Illuminate\Http\JsonResponse) {
            return $campus;
        }

        return response()->json([
            'campus_id' => (int) $campus->id,
            'telegram_ready' => LineNotifySettings::telegramReady($campus),
            'settings' => LineNotifySettings::get((int) $campus->id),
        ]);
    }

    public function saveNotifySettings(Request $request): \Illuminate\Http\JsonResponse
    {
        $rules = ['branch_id' => 'nullable|integer', 'settings' => 'required|array'];
        foreach (array_keys(LineNotifySettings::DEFAULTS) as $type) {
            $rules["settings.{$type}"] = 'sometimes|boolean';
        }
        $data = $request->validate($rules);
        $unknown = array_diff(array_keys($request->input('settings', [])), array_keys(LineNotifySettings::DEFAULTS));
        if ($unknown) {
            return response()->json(['message' => '不明的通知類型：' . implode(', ', $unknown)], 422);
        }

        $campus = $this->authorizedCampus($request, $data['branch_id'] ?? null);
        if ($campus instanceof \Illuminate\Http\JsonResponse) {
            return $campus;
        }

        $enableTelegram = !empty($data['settings']['swipe_telegram']) || !empty($data['settings']['billing_telegram']);
        if ($enableTelegram && !LineNotifySettings::telegramReady($campus)) {
            return response()->json(['message' => '請先完成本分校的 Telegram 機器人與私聊驗證設定。'], 422);
        }

        LineNotifySettings::set((int) $campus->id, array_map('boolval', $data['settings']));
        Log::info('[line_notify_settings_changed]', [
            'operator_id' => $request->attributes->get('auth_user')->id ?? null,
            'campus_id' => (int) $campus->id,
            'settings' => $data['settings'],
        ]);

        return response()->json([
            'message' => '家長通知設定已儲存',
            'settings' => LineNotifySettings::get((int) $campus->id),
        ]);
    }

    /** super_admin 任一分校；其他人只能是自己 auth_campus_ids 裡的分校（空清單 = 沒權限）。 */
    private function authorizedCampus(Request $request, mixed $branchId): object
    {
        $campusId = $branchId ? (int) $branchId : $this->getDirectorCampusId($request);
        if (!$campusId) {
            return response()->json(['message' => 'Campus not found'], 404);
        }
        $authCampusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if ($request->attributes->get('auth_role') !== 'super_admin' && !in_array($campusId, $authCampusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return $this->getCampus($campusId) ?? response()->json(['message' => 'Campus not found'], 404);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function getCampus(int $campusId): ?object
    {
        return DB::table('Campus')
            ->where('id', $campusId)
            ->where(function ($q) {
                $q->whereNull('is_test')->orWhere('is_test', false);
            })
            ->first() ?: null;
    }

    private function getDirectorCampusId(Request $request): ?int
    {
        $campusIds = $request->attributes->get('auth_campus_ids', []);
        return !empty($campusIds) ? (int) $campusIds[0] : null;
    }

    private function buildStatus(object $campus, ?Request $request = null): array
    {
        $campusUrl = $this->resolveCampusBaseUrl($campus, $request);
        $liffId = $campus->LIFFID ?? '';

        // Prefer URL with campus id so LINE Verify works without relying on Host→Campus.URL matching
        // (Domain-only /line/webhook remains supported via handleDomainBased for existing setups.)
        $webhookUrl = "{$campusUrl}/api/v1/line/webhook/{$campus->id}";

        return [
            'campus_id'              => $campus->id,
            'campus_name'            => $campus->name,
            'channel_configured'     => !empty($campus->messaging_channel_token) && !empty($campus->messaging_channel_secret),
            'liff_configured'        => !empty($liffId),
            'webhook_url'            => $webhookUrl,
            'liff_url'               => $liffId ? "https://liff.line.me/{$liffId}" : null,
            'portal_url'             => $this->getPortalUrl($campus),
            'bound_count'            => StudentLineBinding::where('campus_id', $campus->id)->verified()->count(),
            'unverified_bound_count' => StudentLineBinding::where('campus_id', $campus->id)
                ->whereNull('verified_at')
                ->count(),
            'has_channel_token'      => !empty($campus->messaging_channel_token),
            'has_channel_secret'     => !empty($campus->messaging_channel_secret),
            'liff_id_value'          => $liffId,
        ];
    }

    private function getPortalUrl(object $campus): string
    {
        $campusParam = 'campus_id=' . (int) $campus->id;

        if (!empty($campus->LIFF_URL)) {
            $base = rtrim((string) $campus->LIFF_URL, '/');
            $sep = (strpos($base, '?') !== false) ? '&' : '?';
            return $base . $sep . $campusParam;
        }
        if (!empty($campus->LIFFID)) {
            return "https://liff.line.me/{$campus->LIFFID}?{$campusParam}";
        }
        $baseUrl = $this->resolveCampusBaseUrl($campus, null);
        return $baseUrl . '/?' . $campusParam . '#/parent';
    }

    private function resolveCampusBaseUrl(object $campus, ?Request $request = null): string
    {
        $isLocalHost = static function (?string $url): bool {
            if (empty($url)) {
                return true;
            }
            $host = parse_url($url, PHP_URL_HOST);
            if (empty($host)) {
                return true;
            }
            $host = strtolower($host);
            return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        };

        $campusUrl = !empty($campus->URL) ? rtrim((string) $campus->URL, '/') : '';
        if (!$isLocalHost($campusUrl)) {
            return $campusUrl;
        }

        $appUrl = rtrim((string) config('app.url'), '/');
        if (!$isLocalHost($appUrl)) {
            return $appUrl;
        }

        if ($request) {
            return rtrim($request->getSchemeAndHttpHost(), '/');
        }

        // Last-resort fallback to preserve previous behavior if request context is unavailable.
        return $appUrl ?: $campusUrl ?: 'http://localhost';
    }

    // ─────────────────────────────────────────────────────────────────────────
    // LINE messaging helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function buildFlexMessage(string $title, string $body, string $url, string $label = '查看學習狀況'): array
    {
        return [
            'type'     => 'flex',
            'altText'  => $title,
            'contents' => [
                'type'   => 'bubble',
                'size'   => 'mega',
                'header' => [
                    'type'            => 'box',
                    'layout'          => 'vertical',
                    'backgroundColor' => '#06C755',
                    'paddingAll'      => '16px',
                    'contents'        => [[
                        'type'   => 'text',
                        'text'   => $title,
                        'weight' => 'bold',
                        'size'   => 'lg',
                        'color'  => '#ffffff',
                    ]],
                ],
                'body'   => [
                    'type'       => 'box',
                    'layout'     => 'vertical',
                    'paddingAll' => '16px',
                    'contents'   => [[
                        'type'  => 'text',
                        'text'  => $body,
                        'wrap'  => true,
                        'size'  => 'sm',
                        'color' => '#475569',
                    ]],
                ],
                'footer' => [
                    'type'       => 'box',
                    'layout'     => 'vertical',
                    'paddingAll' => '12px',
                    'contents'   => [[
                        'type'   => 'button',
                        'style'  => 'primary',
                        'color'  => '#06C755',
                        'action' => ['type' => 'uri', 'label' => $label, 'uri' => $url],
                    ]],
                ],
            ],
        ];
    }

    private function sendFlexMessage(string $lineUserId, string $title, string $body, string $url, object $campus, string $label = '查看學習狀況'): void
    {
        $token = $campus->messaging_channel_token ?? '';
        if (!$token) return;
        try {
            app(LinePush::class)->send($token, $lineUserId, [$this->buildFlexMessage($title, $body, $url, $label)]);
        } catch (\Exception $e) {
            Log::error("LINE push flex [{$campus->name}]: " . $e->getMessage());
        }
    }

    private function replyFlexMessage(?string $replyToken, string $title, string $body, string $url, object $campus, string $label = '查看學習狀況'): void
    {
        BindingReply::send($campus, $replyToken, $this->buildFlexMessage($title, $body, $url, $label));
    }

    private function sendMessage(string $lineUserId, string $text, object $campus): void
    {
        $token = $campus->messaging_channel_token ?? '';
        if (!$token) {
            Log::warning("LINE token not configured for campus {$campus->name}");
            return;
        }
        try {
            app(LinePush::class)->send($token, $lineUserId, [['type' => 'text', 'text' => $text]]);
        } catch (\Exception $e) {
            Log::error("LINE push [{$campus->name}]: " . $e->getMessage());
        }
    }

    private function replyMessage(?string $replyToken, string $text, object $campus): void
    {
        BindingReply::send($campus, $replyToken, ['type' => 'text', 'text' => $text]);
    }
}
