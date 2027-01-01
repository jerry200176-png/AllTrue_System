<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * #6468: the shape of one sentence typed to the home-page assistant. Never the sentence, a name, or who typed it:
 * every column is a closed list, a boolean, the campus or the day.
 *
 * @property int $id
 * @property int $campus_id
 * @property string $role
 * @property string $intent
 * @property bool|null $has_student null = nobody looked at the timetable
 * @property string $date_kind the first day in the sentence
 * @property bool $has_time
 * @property bool $has_teacher
 * @property bool $has_subject
 * @property bool|null $understood null = the timetable could not be read
 * @property string|null $action
 * @property string|null $outcome
 * @property string $created_on
 */
class AssistantSentence extends Model
{
    public $timestamps = false;

    /** Days a row is kept; privacy:prune-logs deletes it after that. */
    public const KEEP_DAYS = 180;

    /** Actions that open a dialog the director confirms, and so have an outcome. */
    public const DIALOGS = ['leave', 'reschedule', 'substitute', 'add-lesson', 'teacher-leave', 'mark-attendance'];

    public const PAGES = ['leave-list', 'attendance', 'calendar', 'tuition-collect'];

    /** What the sentence is about. `several` = leave and move in one sentence; `student-only` = a name and nothing else. */
    public const INTENTS = [...self::DIALOGS, ...self::PAGES, 'several', 'student-only', 'not_understood'];

    /** 週三 | 下週三 | 明天 | 12/30 */
    public const DATE_KINDS = ['none', 'weekday', 'week', 'near', 'date'];

    public const OUTCOMES = ['confirmed', 'changed', 'cancelled', 'not_opened'];

    protected $guarded = [];

    protected $casts = ['has_student' => 'boolean', 'has_time' => 'boolean', 'has_teacher' => 'boolean', 'has_subject' => 'boolean', 'understood' => 'boolean'];
}
