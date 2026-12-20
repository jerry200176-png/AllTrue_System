<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * #6468: one scheduling fact about one student, written by a director and obeyed by RescheduleChainPlanner.
 *
 * @property int $id
 * @property int $campus_id
 * @property int $student_id
 * @property string $kind fixed|unavailable
 * @property int|null $weekday
 * @property string|null $start_time
 * @property string|null $end_time
 * @property int|null $created_by
 * @property int|null $removed_by
 * @property \Illuminate\Support\Carbon|null $removed_at
 */
class SchedulingNote extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['removed_at' => 'datetime'];

    public function forbids(string $date, string $start, string $end): bool
    {
        if ($this->kind === 'fixed') {
            return true;
        }
        if ((int) $this->weekday !== \Carbon\Carbon::parse($date)->dayOfWeekIso) {
            return false;
        }

        return !$this->start_time || !$this->end_time
            || (substr($start, 0, 5) < substr($this->end_time, 0, 5) && substr($end, 0, 5) > substr($this->start_time, 0, 5));
    }

    public function text(): string
    {
        if ($this->kind === 'fixed') {
            return '課固定，不要動';
        }
        $day = '週' . ['', '一', '二', '三', '四', '五', '六', '日'][(int) $this->weekday];

        return $this->start_time && $this->end_time
            ? $day . ' ' . substr($this->start_time, 0, 5) . '–' . substr($this->end_time, 0, 5) . ' 不行'
            : $day . '整天不行';
    }
}
