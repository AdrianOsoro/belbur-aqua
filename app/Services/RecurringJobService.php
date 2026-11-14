<?php

namespace App\Services;

use App\Models\RecurringJob;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Zone;
use App\Support\BusinessDate;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Repeating maintenance: kept here, raised as ordinary jobs on their due dates by the jobs:recurring automation. */
class RecurringJobService
{
    public function __construct(private WorkOrderService $jobs) {}

    /** @param  array{type?: string, title?: string, description?: string|null, zone?: string|null, assignee?: string|null, every_days?: int|string, next_due_on?: string} $data */
    public function save(array $data, User $actor, ?RecurringJob $job = null): RecurringJob
    {
        $actor = Staff::admin($actor);
        $type = (string) ($data['type'] ?? '');
        if (! in_array($type, RecurringJob::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Choose network or plant work.']);
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 150) {
            throw ValidationException::withMessages(['title' => 'Say what is done each time (up to 150 characters).']);
        }
        $every = (int) ($data['every_days'] ?? 0);
        if ($every < 1 || $every > 366) {
            throw ValidationException::withMessages(['every_days' => 'Repeat every 1 to 366 days.']);
        }
        try {
            $next = CarbonImmutable::parse((string) ($data['next_due_on'] ?? ''));
        } catch (\Throwable) {
            throw ValidationException::withMessages(['next_due_on' => 'Enter the next due date.']);
        }
        if ($next->toDateString() < BusinessDate::today()->toDateString() || BusinessDate::isLongAgo($next)) {
            throw ValidationException::withMessages(['next_due_on' => 'The next due date must be today or later.']);
        }
        $values = [
            'type' => $type, 'title' => $title,
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'zone' => filled($data['zone'] ?? null) ? Zone::ensure((string) $data['zone']) : null,
            'assignee' => filled($data['assignee'] ?? null) ? mb_substr(trim((string) $data['assignee']), 0, 100) : null,
            'every_days' => $every, 'next_due_on' => $next->toDateString(),
        ];

        return DB::transaction(function () use ($values, $actor, $job) {
            if ($job === null) {
                return RecurringJob::query()->create($values + ['active' => true, 'created_by' => $actor->id]);
            }
            $job = RecurringJob::query()->lockForUpdate()->findOrFail($job->id);
            $job->update($values);

            return $job;
        });
    }

    public function setActive(RecurringJob $job, bool $active, User $actor): RecurringJob
    {
        Staff::admin($actor);
        $job->update(['active' => $active]);

        return $job;
    }

    /**
     * Raise every repeating job due by today, once each: the due date moves on in the same transaction, and the
     * job's source names the cycle, so a rerun (or two at once) never raises it twice. Cycles missed while the
     * server was down raise one job, not a backlog. Returns how many jobs were raised.
     */
    public function raiseDue(?CarbonImmutable $today = null): int
    {
        $today ??= BusinessDate::today();
        $system = Staff::automatic();
        $raised = 0;
        $due = RecurringJob::query()->where('active', true)->whereDate('next_due_on', '<=', $today->toDateString())->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id);
        foreach ($due as $id) {
            $raised += DB::transaction(function () use ($id, $today, $system): int {
                $job = RecurringJob::query()->lockForUpdate()->find($id);
                // Compared as calendar days: the stored date is midnight UTC, today is midnight in Nairobi.
                if ($job === null || ! $job->active || $job->next_due_on->toDateString() > $today->toDateString()) {
                    return 0; // paused, deleted or already done meanwhile
                }
                $dueOn = CarbonImmutable::parse($job->next_due_on->toDateString());
                $todayDate = $today->toDateString();
                $order = $this->jobs->raise('recurring:'.$job->id.':'.$dueOn->toDateString(), [
                    'type' => $job->type, 'title' => $job->title, 'priority' => 'NORMAL', 'zone' => $job->zone, 'assignee' => $job->assignee,
                    'description' => trim(($job->description ? $job->description."\n\n" : '').'Repeats every '.$job->every_days.' days (raised automatically).'),
                    'due_on' => max($dueOn->toDateString(), $todayDate),
                ], $system);
                $next = $dueOn;
                while ($next->toDateString() <= $todayDate) {
                    $next = $next->addDays($job->every_days);
                }
                $job->update(['next_due_on' => $next->toDateString()]);

                return $order->wasRecentlyCreated ? 1 : 0;
            });
        }

        return $raised;
    }

    /**
     * Connections with repeated faults (leaks, no water, low pressure, meter faults) in the last 90 days: the same
     * trouble keeps coming back, so the cause needs looking at rather than another patch.
     *
     * @return Collection<int, \stdClass>
     */
    public function repeatedFaults(int $atLeast = 3, int $days = 90): Collection
    {
        return DB::table('work_orders as w')->join('connections as c', 'c.id', '=', 'w.connection_id')->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->whereIn('w.type', ['LEAK', 'NO_WATER', 'LOW_PRESSURE', 'METER_FAULT', 'WATER_QUALITY'])
            ->where('w.created_at', '>=', now()->subDays($days))->where('w.status', '!=', 'CANCELLED')
            ->groupBy('c.id', 'c.connection_number', 'cu.id', 'cu.name')
            ->havingRaw('COUNT(*) >= ?', [$atLeast])
            ->orderByRaw('COUNT(*) DESC')
            ->get(['c.id', 'c.connection_number', 'cu.id as customer_id', 'cu.name', DB::raw('COUNT(*) AS faults')]);
    }

    /** @return array<string, string> the job types a repeating job may have, with labels */
    public static function typeOptions(): array
    {
        return array_intersect_key(WorkOrder::TYPES, array_flip(RecurringJob::TYPES));
    }
}
