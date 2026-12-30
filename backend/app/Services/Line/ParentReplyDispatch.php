<?php

namespace App\Services\Line;

use App\Helpers\FeatureFlag;
use App\Models\Campus;
use App\Models\Guardian;
use App\Models\LineParentMessage;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Models\UserCampus;
use App\Models\UserCapabilityGrant;
use App\Services\ParentBinding\LineSubjectAccessLock;
use App\Services\ParentBinding\ParentGuardianAccessService;
use App\Services\StaffCapabilityAuthorizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Commit PREPARING -> SENDING at the transport callback, once. Only the transaction
 * which won that change may contact LINE. No network I/O or retries inside the locks.
 */
final class ParentReplyDispatch
{
    public function __construct(
        private readonly LineSubjectAccessLock $subjects,
        private readonly ParentMessageLog $messages,
        private readonly ParentReplyDraft $drafts,
        private readonly StaffCapabilityAuthorizer $staff,
    ) {}

    /** @return Builder<LineParentMessage> */
    public static function own(LineParentMessage $claim, string $state): Builder
    {
        return LineParentMessage::query()->whereKey($claim->id)
            ->where('campus_id', $claim->campus_id)->where('message_id', $claim->message_id)
            ->where('handled_as', $state)->where('handled_by', $claim->handled_by)
            ->where('handled_at', $claim->handled_at);
    }

    /**
     * @param list<int> $bound
     * @return string the campus token for this one send
     */
    public function begin(LineParentMessage $claim, StudentLineBinding $to, array $bound, ?string $shown): string
    {
        [$token, $started] = $this->subjects->withLock($claim->line_user_id, fn (): array => DB::transaction(function () use ($claim, $to, $bound, $shown): array {
            $campus = $claim->campus_id;
            $subject = $claim->line_user_id;
            // Same order as student purge. The message row serializes unsend, close and
            // retention. Row locks also cover paths which do not take the LINE lock.
            $ids = $claim->student_ids ?? [];
            Student::query()->whereKey($ids)->orderBy('id')->sharedLock()->get(['id']);
            $verified = StudentLineBinding::query()->verified()->whereIn('student_id', $ids)
                ->where('campus_id', $campus)->where('line_user_id', $subject)
                ->orderBy('id')->sharedLock()->get();
            if (ParentGuardianAccessService::portalDualReadEnabled()) {
                $guardians = Guardian::query()->where('line_user_id', $subject)->sharedLock()->pluck('id');
                StudentGuardian::query()->whereIn('guardian_id', $guardians)->whereIn('student_id', $ids)
                    ->orderBy('id')->sharedLock()->get(['id']);
            }
            $token = (string) Campus::query()->whereKey($campus)->sharedLock()->value('messaging_channel_token');
            $fresh = self::own($claim, LineParentMessage::PREPARING)->whereNull('erased_at')
                ->whereNotNull('body')->where('sent_at', '>=', now()->subDays(ParentMessageLog::RETENTION_DAYS))
                ->where('handled_at', '>=', now()->subMinutes(5))->lockForUpdate()->first();
            if (!$fresh || $subject === null || $fresh->line_user_id !== $subject || $fresh->student_ids !== $ids
                || $fresh->body !== $claim->body || $fresh->erased_at !== null) {
                throw new HttpException(409, '訊息已變更或已處理，沒有傳送。');
            }
            $this->assertDirector((int) $claim->handled_by, $campus);
            $recipient = $verified->firstWhere('id', $to->getKey());
            if ($token === '' || !$recipient || $recipient->getAttribute('line_user_id') !== $subject
                || $to->getAttribute('line_user_id') !== $subject
                || (int) $recipient->getAttribute('student_id') !== (int) $to->getAttribute('student_id')
                || !in_array((int) $recipient->getAttribute('student_id'), $bound, true)
                || $this->messages->stillBound($fresh) !== $bound || $this->drafts->for($fresh)['text'] !== $shown) {
                throw new HttpException(409, '學生、綁定或回覆內容已變更，沒有傳送。請重新核對。');
            }
            // Take the irreversible step last. A worker waking after close cannot
            // write through that decision, even if it cached an eligible recipient.
            $started = now()->startOfSecond();
            if (!FeatureFlag::enabled(ParentMessageLog::FLAG, $campus)
                || self::own($claim, LineParentMessage::PREPARING)->whereNull('erased_at')
                    ->where('sent_at', '>=', now()->subDays(ParentMessageLog::RETENTION_DAYS))
                    ->where('handled_at', '>=', now()->subMinutes(5))
                    ->update(['handled_as' => LineParentMessage::SENDING, 'handled_at' => $started]) !== 1) {
                throw new HttpException(409, '本次傳送已失效，請重新整理。');
            }
            return [$token, $started];
        }));
        $claim->handled_at = $started;
        return $token;
    }

    private function assertDirector(int $id, int $campus): void
    {
        $user = User::query()->whereKey($id)->sharedLock()->first();
        if (!$user || in_array(strtolower(trim((string) $user->status)), ['inactive', 'suspended'], true)) {
            throw new HttpException(403, '帳號已無法傳送訊息。');
        }
        if ($user->type === 'S') {
            return;
        }
        $links = UserCampus::query()->where('UserID', $id)->where('CampusID', $campus)->sharedLock()->get();
        if ($this->staff->enabled()) {
            if (Schema::hasTable('user_capability_grants')) {
                UserCapabilityGrant::query()->where('user_id', $id)->sharedLock()->get(['id']);
            }
            $allowed = $this->staff->hasCapabilityOnCampus($user, StaffCapabilityAuthorizer::CAP_DIRECTOR, $campus);
        } else {
            $allowed = !in_array($user->type, ['U', 'T'], true)
                && $links->contains(static fn (UserCampus $link) => UserCampus::isApproved($link->getAttribute('Approved')));
        }
        if (!$allowed) {
            throw new HttpException(403, '已無此分校的回覆權限。');
        }
    }
}
