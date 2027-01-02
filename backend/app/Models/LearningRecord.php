<?php

namespace App\Models;

use App\Support\AttendanceStatus;
use App\Support\LearningRecordMutableOwnership;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $StudentID
 * @property int $StudentClassID
 * @property int $ClassSessionID
 * @property int $TeacherID
 * @property int|null $CreatedByUserID
 * @property string $Content
 * @property string|null $AttachmentUrl
 * @property string $Status
 * @property int|null $ApprovedBy
 * @property \Carbon\CarbonInterface|null $ApprovedAt
 * @property bool $SessionDeducted
 * @property \Carbon\CarbonInterface|null $created_at
 * @property \Carbon\CarbonInterface|null $updated_at
 * @property string|null $ReviewNote
 * @property string|null $Subject
 * @property string|null $SessionDate
 * @property string|null $StartTime
 * @property string|null $EndTime
 * @property string|null $HomeworkStatus
 * @property string|null $QuizScore
 * @property string|null $Progress
 * @property string|null $NextHomework
 * @property string|null $NextWeekTestScope
 * @property string|null $Performance
 * @property string|null $Comment
 * @property string|null $StuckPoints
 * @property string|null $Remedy
 * @property string|null $NextCheck
 * @property string|null $CheckResult
 * @property int|null $CheckOfRecordID
 * @property string|null $CheckedText
 * @property string|null $CheckedRemedy
 * @property \Carbon\CarbonInterface|null $VoidedAt
 * @property int|null $VoidedByUserID
 * @property string|null $VoidReason
 * @property bool $ExcludeFromSubjectCount
 * @property \App\Models\StudentClass|null $studentClass
 * @property string|null $due_date Optional projection/aggregate attribute; no schema change.
 * @property string|null $status Optional projection/aggregate attribute; no schema change.
 * @property string|null $student_name Optional projection/aggregate attribute; no schema change.
 * @property string|null $owner_name Optional projection/aggregate attribute; no schema change.
 * @property string|null $actor_name Optional projection/aggregate attribute; no schema change.
 * @property int|string|null $session_count Optional projection/aggregate attribute; no schema change.
 * @property string|null $teacher_name Optional projection/aggregate attribute; no schema change.
 * @property int|null $campus_id Optional projection/aggregate attribute; no schema change.
 * @property string|null $campus_name Optional projection/aggregate attribute; no schema change.
 * @property int|null $session_number Optional projection/aggregate attribute; no schema change.
 * @property array<string,mixed>|null $parent_feedback Optional projection/aggregate attribute; no schema change.
 * @property string|null $approved_at Optional projection/aggregate attribute; no schema change.
 * @property int|string|null $learning_record_id Optional projection/aggregate attribute; no schema change.
 */
class LearningRecord extends Model
{
    protected $table = 'LearningRecord';
    public $timestamps = true;

    protected $fillable = [
        'StudentClassID', 'ClassSessionID', 'TeacherID', 'CreatedByUserID',
        'Content', 'AttachmentUrl', 'Status', 'ApprovedBy', 'ApprovedAt',
        'SessionDeducted', 'ExcludeFromSubjectCount', 'ReviewNote', 'Subject',
        'SessionDate', 'StartTime', 'EndTime',
        'HomeworkStatus', 'QuizScore', 'Progress', 'NextHomework', 'NextWeekTestScope',
        'Performance', 'Comment',
        'StuckPoints', 'Remedy', 'NextCheck', 'CheckResult', 'CheckOfRecordID', 'CheckedText', 'CheckedRemedy',
        'VoidedAt', 'VoidedByUserID', 'VoidReason',
    ];

    /** The teacher-written body (same fields as LearningRecordMutableOwnership::filledByTeacherSql). */
    public const BODY_FIELDS = [
        'Content', 'Progress', 'NextHomework', 'NextWeekTestScope', 'QuizScore', 'HomeworkStatus', 'Performance', 'Comment', 'AttachmentUrl',
    ];

    /**
     * TrueFit V1 learning loop (#4970). Teacher-internal (hidden from parents). Kept out of BODY_FIELDS;
     * LearningRecordMutableOwnership still counts them as teacher-written content.
     * CheckResult grades the NextCheck of the record named by CheckOfRecordID (a reference, so not a loop field).
     */
    public const LOOP_FIELDS = ['StuckPoints', 'Remedy', 'NextCheck', 'CheckResult'];

    public const CHECK_RESULTS = ['independent', 'hinted', 'not_yet'];

    /** Server-set evidence of what a CheckResult graded (#6094): a reference plus copies, not teacher-written text. */
    public const CHECK_LINK_FIELDS = ['CheckOfRecordID', 'CheckedText', 'CheckedRemedy'];

    /**
     * #6094: copies of another lesson's check and remedy. Never serialized by default (lists, save responses): only
     * the profile timeline and the previous-check read return them, each after checking that lesson's visibility.
     */
    protected $hidden = ['CheckedText', 'CheckedRemedy'];

    protected $casts = [
        'SessionDeducted'        => 'boolean',
        'ExcludeFromSubjectCount' => 'boolean',
        'ApprovedAt'             => 'datetime',
        'VoidedAt'               => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->whereNull('VoidedAt');
    }

    public function scopeVoided($query)
    {
        return $query->whereNotNull('VoidedAt');
    }

    /**
     * 堂次已請假 (ClassSession.Status in leave / leave_requested / leave_adjusted / excused) 時，
     * pending / changes_requested 評量不應出現在待填／待審清單。
     * 已核准等狀態仍保留可查詢。
     *
     * FR-005 (2026-04-22): 新增 'excused' — 與 AttendanceController::LEAVE_STATUSES 及
     * 前端 SmartCalendar LEAVE_STATUSES 對齊。
     * in-app #194 / GitHub #1099 (2026-07-08): 新增 'leave_requested' — 家長請假待審核時
     * ClassSession.Status='leave_requested'（無 StudentSingIn），評量暫不需填；
     * 審核退回後堂次回 scheduled，評量自動恢復待填。
     */
    public function scopeExcludeLeaveSessionPendingReview($query)
    {
        $t = $query->getModel()->getTable();

        // 請假狀態的「單一真相」其實是 StudentSingIn.Status='leave'（請假是用簽到記錄記的）。
        // 但部分請假路徑沒有同步把 ClassSession.Status 改成 leave（殘留 scheduled），
        // 只看 ClassSession.Status 會讓請假堂的 pending 評量漏進待審清單（in-app #170）。
        // 因此除了 ClassSession.Status，再排除「該堂有未作廢的請假簽到」的情況。
        return $query->where(function ($outer) use ($t) {
            $outer->whereNotIn("{$t}.Status", ['pending', 'changes_requested'])
                ->orWhere(function ($keep) use ($t) {
                    $keep->whereDoesntHave('classSession', function ($cs) {
                        $cs->whereIn('Status', SessionStatus::leaveFamily());
                    })->whereNotExists(function ($sub) use ($t) {
                        $sub->selectRaw('1')
                            ->from('StudentSingIn as ssi_leave')
                            ->whereColumn('ssi_leave.ClassSessionID', "{$t}.ClassSessionID")
                            ->whereNull('ssi_leave.VoidedAt')
                            ->whereIn('ssi_leave.Status', ['leave', 'excused', 'leave_requested']);
                    });
                });
        });
    }

    /**
     * 課程暫停 (StudentClass.Stop=1) 時，待審／需修改評量不應再出現在清單（不需填寫）；
     * 已核准等狀態仍保留可查詢。
     *
     * 例外：課程已 Stop、但連結的 ClassSession 仍為 scheduled 且堂次結束時間已過（未及時點名／狀態未回寫）
     * 時，待審評量仍應出現在清單，否則會發生「最後一堂／結束後評量永遠載不出」且主任無法退回／審核。
     */
    public function scopeExcludePausedCoursePendingReview($query, bool $includeFillRateLessons = false)
    {
        $t = $query->getModel()->getTable();
        $now = Carbon::now()->format('Y-m-d H:i:s');

        return $query->where(function ($outer) use ($t, $now, $includeFillRateLessons) {
            $outer->whereNotIn("{$t}.Status", ['pending', 'changes_requested'])
                ->orWhereHas('classSession', function ($cs) use ($includeFillRateLessons) {
                    $statuses = $includeFillRateLessons
                        ? [...AttendanceStatus::requiresLogSessionStatuses(), 'absent']
                        : ['attended', 'late', 'absent'];
                    $cs->whereIn('Status', $statuses);
                })
                ->orWhereHas('studentClass', function ($sc) {
                    $sc->where(function ($w) {
                        $w->where('Stop', 0)->orWhereNull('Stop');
                    });
                })
                ->orWhere(function ($q) use ($t, $now) {
                    $q->whereIn("{$t}.Status", ['pending', 'changes_requested'])
                        ->whereHas('studentClass', function ($sc) {
                            $sc->where('Stop', 1);
                        })
                        ->whereHas('classSession', function ($cs) use ($now) {
                            $tbl = $cs->getModel()->getTable();
                            $cs->whereRaw('LOWER(`' . $tbl . '`.`Status`) = ?', ['scheduled'])
                                ->whereRaw(
                                    "CONCAT(`{$tbl}`.`SessionDate`, ' ', COALESCE(`{$tbl}`.`EndTime`, '23:59:59')) < ?",
                                    [$now]
                                );
                        });
                })
                // #6996 (in-app #708): keep pending/changes_requested assessments created by backfilling an ended
                // lesson on a completed unlocked count course so teachers can still see and submit them.
                ->orWhere(function ($q) use ($t) {
                    $q->whereIn("{$t}.Status", ['pending', 'changes_requested'])
                        ->whereHas('studentClass', function ($sc) {
                            $sc->where('Stop', 1)
                                ->where('closed_reason', 'completed')
                                ->whereNull('settlement_locked_at')
                                ->where(fn ($m) => $m->where('ScheduleMode', 'count')->orWhereNull('ScheduleMode'));
                        })
                        ->whereHas('classSession', function ($cs) {
                            $tbl = $cs->getModel()->getTable();
                            $cs->whereRaw('LOWER(`' . $tbl . '`.`Status`) = ?', ['completed'])
                                ->where(function ($noteQ) {
                                    foreach (StudentClass::CLOSED_MAKEUP_NOTE_MARKERS as $marker) {
                                        $noteQ->orWhere('Note', 'like', "%{$marker}%");
                                    }
                                });
                        });
                });
        });
    }

    /**
     * 老師評量清單：已取消堂次（ClassSession.Status=cancelled）不應出現；
     * 主任仍可查（不在全域套用 excludeLeaveSessionPendingReview 以免影響主任）。
     *
     * 無綁定 ClassSessionID 的列仍保留（主任手動補登等邊界）。
     */
    public function scopeExcludeCancelledClassSessionForTeacherList($query)
    {
        $t = $query->getModel()->getTable();

        return $query->where(function ($outer) use ($t) {
            $outer->where(function ($q) use ($t) {
                $q->whereNull("{$t}.ClassSessionID")->orWhere("{$t}.ClassSessionID", '<=', 0);
            })->orWhereHas('classSession', function ($cs) {
                $tbl = $cs->getModel()->getTable();
                $cs->whereRaw('LOWER(`' . $tbl . '`.`Status`) != ?', ['cancelled']);
            });
        });
    }

    public function isVoided(): bool
    {
        return $this->VoidedAt !== null;
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<StudentClass, $this> */
    public function studentClass()
    {
        return $this->belongsTo(StudentClass::class, 'StudentClassID', 'ID');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ClassSession, $this> */
    public function classSession()
    {
        return $this->belongsTo(ClassSession::class, 'ClassSessionID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function teacher()
    {
        return $this->belongsTo(User::class, 'TeacherID', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasOne<LearningRecordFeedback, $this> */
    public function feedback()
    {
        return $this->hasOne(LearningRecordFeedback::class, 'learning_record_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<LearningRecordAuthorSnapshot, $this> */
    public function authorSnapshots()
    {
        return $this->hasMany(LearningRecordAuthorSnapshot::class, 'learning_record_id', 'id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasOne<LearningRecordTeacherComment, $this> */
    public function teacherComment()
    {
        return $this->hasOne(LearningRecordTeacherComment::class, 'learning_record_id', 'id');
    }

    protected static function booted(): void
    {
        // TD-074: changing a teacher-written body keeps the previous version. new_teacher_id=0 rows are history only:
        // never authorship evidence, never the 「原內容已保存」 note (both read new_teacher_id > 0).
        static::updating(function (self $record): void {
            if (!$record->isDirty([...self::BODY_FIELDS, ...self::LOOP_FIELDS, ...self::CHECK_LINK_FIELDS])) {
                return;
            }
            $before = (new self())->setRawAttributes($record->getRawOriginal(), true);
            if (!LearningRecordMutableOwnership::isFilledByTeacher($before)) {
                return;
            }
            LearningRecordAuthorSnapshot::create([
                'learning_record_id' => (int) $record->id,
                'author_teacher_id' => (int) $before->TeacherID ?: null,
                'new_teacher_id' => 0,
                'status_at_snapshot' => (string) $before->Status,
                'payload' => $before->makeVisible(self::CHECK_LINK_FIELDS)->toArray(),
                'created_by' => (int) (request()->attributes->get('auth_user')->id ?? 0) ?: null,
                'reason' => 'edited',
            ]);
        });

        // TD-074 / #4907: a delete keeps the teacher-written body as an insert-only snapshot. Bulk deletes must
        // load the models and delete them one by one, or this never runs (LearningRecordDeleteThroughModelTest).
        static::deleting(function (self $record): void {
            $comment = $record->loadMissing('teacherComment')->teacherComment; // eager: bulk get() rows refuse lazy loads outside production
            if ($comment === null && !LearningRecordMutableOwnership::isFilledByTeacher($record)) {
                return;
            }
            LearningRecordAuthorSnapshot::create([
                'learning_record_id' => (int) $record->id,
                'author_teacher_id' => (int) $record->TeacherID ?: null,
                'new_teacher_id' => 0, // no successor: the record is deleted
                'status_at_snapshot' => (string) $record->Status,
                'payload' => (clone $record)->makeVisible(self::CHECK_LINK_FIELDS)->toArray() + ['teacher_comment' => $comment?->toArray()],
                'created_by' => (int) (request()->attributes->get('auth_user')->id ?? 0) ?: null,
                'reason' => 'deleted',
            ]);
        });
    }
}
