<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class LearningRecordTeacherComment extends Model
{
    protected $table = 'learning_record_teacher_comments';

    protected $fillable = [
        'learning_record_id',
        'student_id',
        'student_class_id',
        'class_session_id',
        'teacher_id',
        'campus_id',
        'author_user_id',
        'content',
        'last_read_by_teacher_at',
    ];

    protected $casts = [
        'last_read_by_teacher_at' => 'datetime',
    ];

    /**
     * Save the director's one note to the teacher for this record (latest wins, unread again).
     * Used by the 主任評語 box and by 需修改, so the director writes the note once.
     * Call inside a transaction; returns null when the record has no course or student.
     */
    public static function saveFor(LearningRecord $record, int $authorUserId, string $content): ?self
    {
        $class = StudentClass::find($record->StudentClassID);
        $studentId = (int) ($record->StudentID ?: ($class->StudentID ?? 0));
        $student = $studentId > 0 ? Student::find($studentId) : null;
        if (!$class || !$student) {
            return null;
        }
        DB::table('LearningRecord')->where('id', (int) $record->id)->lockForUpdate()->value('id');

        return self::updateOrCreate(
            ['learning_record_id' => (int) $record->id],
            [
                'student_id' => $studentId,
                'student_class_id' => (int) $record->StudentClassID,
                'class_session_id' => $record->ClassSessionID ? (int) $record->ClassSessionID : null,
                'teacher_id' => (int) $record->TeacherID,
                'campus_id' => (int) $student->CampusID,
                'author_user_id' => $authorUserId,
                'content' => $content,
                'last_read_by_teacher_at' => null,
            ]
        );
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<LearningRecord, $this> */
    public function learningRecord()
    {
        return $this->belongsTo(LearningRecord::class, 'learning_record_id', 'id');
    }
}
