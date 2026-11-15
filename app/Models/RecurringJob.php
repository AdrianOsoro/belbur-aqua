<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Maintenance done on a cycle (flush a tank, service a pump, check a zone's valves). The jobs:recurring
 * automation raises a job on each due date and moves the date on.
 *
 * @property string $type
 * @property string $title
 * @property int $every_days
 * @property CarbonImmutable $next_due_on
 * @property bool $active
 */
class RecurringJob extends Model
{
    use LogsActivity;

    /** Network and plant work only: customer jobs (reconnections, billing queries) are never on a cycle. */
    public const TYPES = ['LEAK', 'NO_WATER', 'LOW_PRESSURE', 'WATER_QUALITY', 'METER_CHECK', 'MAINTENANCE', 'OTHER'];

    protected $fillable = ['type', 'title', 'description', 'zone', 'assignee', 'every_days', 'next_due_on', 'active', 'created_by'];

    protected function casts(): array
    {
        return ['next_due_on' => 'immutable_date', 'every_days' => 'integer', 'active' => 'boolean'];
    }

    public function activityLabel(): string
    {
        return 'Repeating job: '.$this->title;
    }
}
