<?php

namespace App\Services\StaffReads;

use App\Services\TeacherScopeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Yaml;

final class SearchHelp implements ReadOperation
{
    private const CATALOG_CACHE = 'mcp.staff-updates.parsed-v1';
    private const DEFAULT_LIMIT = 5;
    private const MAX_LIMIT = 10;
    private const RENEWAL_THRESHOLD_TITLE = '怎麼找出快上完的學生，提前通知繳費？';

    public function read(Request $actor, array $input): array
    {
        $terms = preg_split('/\s+/u', mb_strtolower(mb_substr(trim((string) $input['query']), 0, 100)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $limit = min(max((int) ($input['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);
        $query = implode('', $terms);
        $renewalThreshold = self::isRenewalThresholdQuestion($query);
        if ($terms === [] || (!$renewalThreshold && self::requiresLiveAccess($query))) {
            return ['results' => []];
        }
        if ($renewalThreshold) {
            $terms = [self::RENEWAL_THRESHOLD_TITLE];
        }
        $hits = [];
        $visible = [];
        $allMatched = false;
        $role = (string) $actor->attributes->get('auth_role');
        foreach ($this->notes() as $note) {
            if (!self::visibleTo($note['audiences'], $role)
                || ($renewalThreshold && $note['title'] !== self::RENEWAL_THRESHOLD_TITLE)) {
                continue;
            }
            $visible[] = $note;
            $haystack = self::searchText($note);
            $score = count(array_filter($terms, fn (string $t) => str_contains($haystack, $t)));
            $allMatched = $allMatched || $score === count($terms);
            if ($score > 0) {
                $hits[] = [$score, $note];
            }
        }
        if (!$allMatched) {
            $question = self::asQuestion($terms);
            if ($question !== null) {
                $hits = self::questionHits($visible, $question);
                $limit = min($limit, 3);
            }
        }
        usort($hits, fn ($a, $b) => [$b[0], $b[1]['date']] <=> [$a[0], $a[1]['date']]);

        return ['results' => array_map(fn ($h) => ['title' => $h[1]['title'], 'date' => $h[1]['date'], 'text' => mb_substr($h[1]['text'], 0, 300)], array_slice($hits, 0, $limit))];
    }

    private static function isRenewalThresholdQuestion(string $query): bool
    {
        // Match a complete rule question with only a generic subject and a documented trigger.
        return preg_match('/\A(?:請問)?(?:學生|課程)?(?:還剩|剩餘|剩下|剩)(?:幾|多少)堂(?:時|的?時候)?'
            .'(?:(?:才|就)?算快上完|(?:要|該|需要)(?:(?:通知|提醒)(?:家長)?(?:續課|繳費)|續課)'
            .'|(?:才|就)?會(?:提醒(?:家長)?(?:續課|繳費)|(?:跳出|顯示|出現)續課提醒))[嗎呢]?[？?。！!]*\z/u', $query) === 1;
    }

    private static function requiresLiveAccess(string $query): bool
    {
        // The requested number can appear before or after 堂／堂數.
        $remaining = '(?:還有|還?剩(?:下|餘)?|可用)';
        $quantity = '(?:多少|幾)';
        $count = $remaining.'(?:的?堂數?(?:是|有|為)?'.$quantity.'|(?:是|有)?'.$quantity.'堂)'
            .'|堂數?(?:可用)?'.$remaining.$quantity;
        // Separate independent questions while keeping a trailing 為什麼 with its context.
        $questionEnding = '[嗎呢]|'.$quantity.'堂|堂數多少|'.$count;
        $sentences = preg_split('/(?<=[？?。！!；;])|(?:'.$questionEnding.')\K[，,](?!為什麼|為何)/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($sentences as $sentence) {
            if (self::asksForLiveLessonBalance($sentence, $count)) {
                return true;
            }
        }

        return preg_match('/幫我|替我|請你|直接|麻煩|^請?(?:先|把|將|更改|修改|變更|設定)/u', $query)
            && preg_match('/(?:改|開|調整|設定|升級|移除).{0,16}(?:權限|管理員|主任帳號)|(?:權限|帳號).{0,8}(?:改成|改為|調高|開放|提升)/u', $query);
    }

    private static function asksForLiveLessonBalance(string $sentence, string $count): bool
    {
        // A quantity can be the requested answer or context for a documented procedure.
        $balance = preg_match('/'.$count.'/u', $sentence);
        // A yes/no question about remaining lessons needs the same live data as a count.
        $lessons = '(?:(?:剩(?:餘|下)?|可用)的?)?堂(?:數)?(?:可用)?';
        $availability = preg_match('/(?:(?:有|還剩(?:下)?)'.$lessons.'[嗎呢？?]|(?:有沒有|是否還?有)'.$lessons.'[嗎呢]?'
            .'|'.$lessons.'(?:(?:還有|還剩(?:下)?)[嗎呢？?]|(?:還)?有沒有[嗎呢]?))[？?。！!；;]*$/u', $sentence);

        return ($balance || $availability)
            && !preg_match('/怎麼|如何|為什麼|為何|看得到|(?:哪裡|在哪|會不會|是否|可以|可否|能不能|能否)(?:看|查|顯示|轉|換)/u', $sentence);
    }

    /**
     * Keep short keyword searches (預排 點名) and complete literal matches. If a longer question
     * was split by typing pauses, one incidental keyword cannot stand in for the missing words.
     * Join only Han neighbours so two words or codes in Latin script stay distinct.
     *
     * @param list<string> $terms
     */
    private static function asQuestion(array $terms): ?string
    {
        if (count($terms) === 1) {
            return $terms[0];
        }
        $raw = implode(' ', $terms);
        if (!preg_match('/\p{sc=Han}/u', $raw)) {
            return null;
        }
        $joined = (string) preg_replace('/(?<=\p{sc=Han}) +(?=\p{sc=Han})/u', '', $raw);
        // Beyond a four-character phrase, or with a number or a question cue, check the entire request.
        return preg_match('/\p{sc=Han}{5}/u', $raw)
            || preg_match('/[?？0-9]|[嗎呢]$|怎麼|如何|哪|什麼|是否|還是|有沒有|(\p{sc=Han})不\1/u', $joined)
            ? $joined : null;
    }

    /**
     * A complete Chinese question often has no spaces. Only fall back without a complete literal match, and
     * only on text we can actually return or the reviewed phrasings of that same answer. Distinct neighbouring pairs give recall, longer phrases
     * add weight to wording like 點名進度. Cap suggestions to bound the reply.
     *
     * @param list<array{title:string, date:string, text:string, audiences:array, asks?:list<string>}> $cards
     * @return list<array{int, array{title:string, date:string, text:string, audiences:array, asks?:list<string>}}>
     */
    private static function questionHits(array $cards, string $question): array
    {
        // Script extensions also match punctuation such as 。 which changes the coverage threshold.
        preg_match_all('/(?=(\p{sc=Han}{2}))/u', $question, $pairs);
        $terms = array_unique($pairs[1]);
        if (count($terms) < 3) {
            return [];
        }
        preg_match_all('/(?=(\p{sc=Han}{4}))/u', $question, $phrases);
        $long = array_unique($phrases[1]);
        // Keep a stated balance with its unit, so e.g. a class size cannot match a lesson count.
        preg_match_all('/(?:還有|剩下|還剩|剩餘|剩)\h*[1-9][0-9]{0,2}\h*堂|[a-z0-9_]+/u', $question, $literal);
        $required = $literal[0];
        if ($required && self::isSubjectSchedulingProblem($question)) {
            // The transfer procedure applies regardless of the remaining balance.
            $required = array_filter($required, static fn (string $term): bool => !str_ends_with($term, '堂'));
        }
        // A question cue like 什麼時候 can match an unrelated article all by itself.
        $subject = array_diff($terms, ['什麼', '麼時', '時候', '怎麼', '如何', '在哪', '哪裡', '可以', '能不', '不能', '怎樣']);
        $minimum = max(3, (int) ceil(count($terms) * 0.4));
        // A condition in an answer (e.g. 已結案不能轉) is not the procedure the reader is asking about.
        // Prefer a reviewed question on that procedure, only among already eligible answers.
        $topic = self::courseProcedure($question);
        $hits = [];
        foreach ($cards as $card) {
            $text = self::searchText($card, 300);
            $has = static fn (string $s): bool => str_contains($text, $s);
            $matches = count(array_filter($terms, $has));
            if ($matches < $minimum || !array_filter($subject, $has) || count(array_filter($required, $has)) !== count($required)) {
                continue;
            }
            $priority = $topic !== null && isset($card['asks'])
                && preg_match($topic, $card['title'].' '.implode(' ', $card['asks']));
            $score = $matches + count(array_filter($long, $has));
            $hits[] = [$score + ($priority ? count($terms) + count($long) : 0), $card];
        }

        return $hits;
    }

    private static function courseProcedure(string $question): ?string
    {
        $transfer = '跨科(?:轉用)?|轉科|換科|轉移科目|(?:轉|換|給).{0,4}(?:另一|其他|別的)科';
        $procedures = [
            '改成不收|確認不收' => '/改成不收|確認不收/u',
            $transfer => '/跨科|轉科|換科|另一科/u',
        ];
        // 不續課 alone may explain a billing question. Only an explicit closure can take priority.
        if (preg_match('/堂|課程|暫停|續報|合約|'.$transfer.'/u', $question)) {
            $procedures['結案|結束課程'] = '/結案(?!後)|結束課程/u';
        }

        $topic = null;
        foreach ($procedures as $action => $answer) {
            // Ignore negated or completed steps for priority only. Keep the full question for scoring.
            $step = '(?:'.$action.')';
            $context = '(?:已經?|還?沒|無法|不(?:需要|打算|能|用|想|要|必)?)(?:再)?'.$step.'|'.$step.'(?:以|之)?後';
            $request = (string) preg_replace('/'.$context.'/u', ' ', $question);
            if (!preg_match('/'.$step.'/u', $request)) {
                continue;
            }
            if ($topic !== null) {
                return null; // Competing procedures keep their ordinary relevance scores.
            }
            $topic = $answer;
        }

        return $topic;
    }

    private static function isSubjectSchedulingProblem(string $question): bool
    {
        $blocked = '(?:排|轉)不(?:進|了|過)|(?:不能|無法)(?:再|繼續)?(?:排|轉)';
        if (!preg_match('/(?:'.$blocked.')/u', $question)
            || preg_match('/轉(?:到|去)?(?:分校|校區)|跨校/u', $question)) {
            return false;
        }
        if (preg_match('/跨科|轉科|換科|(?:另一(?:個|門)?|別的?|其他)科|轉移科目/u', $question)) {
            return true;
        }

        // A pair of course names can express the same request without the word "transfer".
        // Guess neither the meaning of unfamiliar labels nor whether a balance is available.
        if (!preg_match('/(\p{sc=Han}{2})課?(?:還有|剩下|還剩|剩餘|剩)\h*[1-9][0-9]{0,2}\h*堂.{0,10}?(\p{sc=Han}{2})課?(?:怎麼|卻)?(?:'.$blocked.')/u', $question, $names)) {
            return false;
        }

        return TeacherScopeService::subjectNameAliases($names[1]) !== []
            && TeacherScopeService::subjectNameAliases($names[2]) !== []
            && TeacherScopeService::normalizeSubjectName($names[1]) !== TeacherScopeService::normalizeSubjectName($names[2]);
    }

    /** @param array{title:string, text:string, asks?:list<string>} $card asks take part in matching and are never returned */
    private static function searchText(array $card, ?int $length = null): string
    {
        return mb_strtolower($card['title'].' '.mb_substr($card['text'], 0, $length)."\n".implode("\n", $card['asks'] ?? []));
    }

    /** The app's rule (frontend/src/lib/staffReleasePolicy.js roleMatchesNoteAudience): no audience = everyone staff; elevated roles also see director/teacher/super_admin cards. */
    private static function visibleTo(array $audiences, string $role): bool
    {
        if ($role === 'parent') {
            return false;
        }

        return $audiences === [] || in_array($role, $audiences, true)
            || ($role === 'super_admin' && array_intersect($audiences, ['director', 'teacher', 'super_admin']) !== []);
    }

    /**
     * Staff-facing release-note cards only (docs/staff-updates/*.yml plus the frozen docs/STAFF_UPDATES.yml): the user-visible
     * docs/changes fragments point at these cards, so fragment text is not searched. Silent-ship notes and engineering docs never appear.
     * docs/director-qa/*.md adds one reviewed answer per file (#6697).
     *
     * @return list<array{title: string, date: string, text: string, audiences: list<string>, asks?: list<string>}>
     */
    private function notes(): array
    {
        $files = glob(base_path('../docs/staff-updates/*.yml'));
        if (!$files) {
            throw new \RuntimeException('Staff help files unavailable.');
        }
        $files[] = base_path('../docs/STAFF_UPDATES.yml');
        $sources = [];
        foreach ($files as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                throw new \RuntimeException('Staff help source unavailable.');
            }
            $sources[] = $raw;
        }

        $answers = [];
        foreach (glob(base_path('../docs/director-qa/*.md')) ?: [] as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                throw new \RuntimeException('Staff help source unavailable.');
            }
            $answers[] = $raw;
        }

        // Check the exact bytes, including file boundaries and order. A release can preserve file size and mtime.
        $revision = hash('sha256', serialize([$sources, $answers]));
        try {
            $entry = Cache::get(self::CATALOG_CACHE);
            if (($entry['revision'] ?? null) === $revision && is_array($entry['cards'] ?? null)
                && $entry['cards'] && array_is_list($entry['cards'])) {
                return $entry['cards'];
            }
        } catch (\Throwable) {
            // The files still work when the optional cache is unavailable.
        }

        $notes = [];
        foreach ($sources as $source) {
            $entries = Yaml::parse($source)['updates'] ?? null;
            if (!is_array($entries) || !$entries || !array_is_list($entries)) {
                throw new \RuntimeException('Staff help catalog unavailable.');
            }
            foreach ($entries as $card) {
                $audiences = $card['audiences'] ?? null;
                $items = $card['items'] ?? null;
                if (!is_array($audiences) || !$audiences || !array_is_list($audiences)
                    || array_filter($audiences, static fn ($a) => !in_array($a, ['director', 'teacher', 'super_admin'], true))
                    || !is_string($card['title'] ?? null) || trim($card['title']) === ''
                    || !is_string($card['summary'] ?? null) || trim($card['summary']) === ''
                    || !is_string($card['published_at'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $card['published_at'])
                    || !is_array($items) || !$items || !array_is_list($items)) {
                    throw new \RuntimeException('Invalid staff help card.');
                }
                $text = [$card['summary']];
                foreach ($items as $item) {
                    if (!is_string($item['text'] ?? null) || trim($item['text']) === '') {
                        throw new \RuntimeException('Invalid staff help item.');
                    }
                    $text[] = $item['text'];
                }
                $notes[] = ['title' => $card['title'], 'date' => $card['published_at'], 'text' => implode(' ', $text), 'audiences' => $audiences];
            }
        }

        foreach ($answers as $answer) {
            $card = self::answerCard($answer);
            if ($card !== null) {
                $notes[] = $card;
            }
        }

        try {
            // One shared set of validated staff cards. Role checks and search always run on this request.
            Cache::put(self::CATALOG_CACHE, ['revision' => $revision, 'cards' => $notes], 1800);
        } catch (\Throwable) {
            // Never discard a valid answer because the cache could not store the cards.
        }

        return $notes;
    }

    /**
     * YAML front matter, then the answer. A draft is null; a file we cannot read as ready or draft is an error.
     * audiences takes director and teacher; visibleTo() decides who reads the card.
     *
     * @return array{title: string, date: string, text: string, audiences: list<string>, asks: list<string>}|null
     */
    private static function answerCard(string $raw): ?array
    {
        $meta = preg_match('/\A---\R(.+?)\R---\R(.*)\z/su', $raw, $parts) ? Yaml::parse($parts[1]) : null;
        $status = is_array($meta) ? ($meta['status'] ?? null) : null;
        if ($status === 'draft') {
            return null;
        }
        $filled = static fn ($v): bool => is_string($v) && trim($v) !== '';
        $list = static fn ($v): bool => is_array($v) && $v && array_is_list($v) && array_filter($v, $filled) === $v;
        $text = trim($parts[2] ?? '');
        if ($status !== 'ready' || !$filled($meta['question'] ?? null) || !$list($meta['asks'] ?? null)
            || !$list($meta['audiences'] ?? null) || array_diff($meta['audiences'], ['director', 'teacher']) || !$filled($meta['screen'] ?? null)
            || !$list($meta['evidence'] ?? null) || !is_string($meta['verified_at'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $meta['verified_at'])
            || $text === '' || mb_strlen($text) > 300) {
            throw new \RuntimeException('Invalid director answer.');
        }

        return ['title' => $meta['question'], 'date' => $meta['verified_at'], 'text' => $text, 'audiences' => $meta['audiences'], 'asks' => $meta['asks']];
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->min(1)->max(100)->description('操作關鍵字或中文問句，例如「各科輪流排」「預排課會算進點名進度嗎？」')->required(),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::DEFAULT_LIMIT),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return ['results' => $schema->array()->max(self::MAX_LIMIT)->items($schema->object([
            'title' => $schema->string()->required(),
            'date' => $schema->string()->required(),
            'text' => $schema->string()->max(300)->required(),
        ])->withoutAdditionalProperties())->required()];
    }
}
