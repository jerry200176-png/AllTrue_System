<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * #6468: one sentence typed to the home-page assistant, stored through AssistantSentenceText::masked(). No endpoint returns the text.
 *
 * @property int $id
 * @property int $campus_id
 * @property int $created_by
 * @property string $role
 * @property string $sentence
 * @property bool|null $understood null = the timetable could not be read
 * @property string|null $action
 * @property string|null $outcome confirmed|changed|cancelled|not_opened
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $outcome_at
 */
class AssistantSentence extends Model
{
    public const UPDATED_AT = null;

    /** Actions that open a dialog the director confirms, and so have an outcome. */
    public const DIALOGS = ['leave', 'reschedule', 'substitute', 'add-lesson'];

    public const PAGES = ['leave-list', 'attendance', 'calendar', 'tuition-collect'];

    protected $guarded = [];

    protected $casts = ['understood' => 'boolean', 'outcome_at' => 'datetime'];
}
