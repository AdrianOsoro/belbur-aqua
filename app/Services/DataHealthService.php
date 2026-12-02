<?php

namespace App\Services;

use App\Health\DataHealth;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Runs data health checks live against current data. The report page reads stored scans instead
 * (App\Health\DataHealthScanner); this is for scans, tests and ad-hoc checks.
 */
class DataHealthService
{
    public function __construct(private DataHealth $health) {}

    /** @return array<string, array{key: string, label: string, description: string, guidance: string, audience: string, severity: string}> */
    public function checks(): array
    {
        return array_map(fn ($check) => $check->metadata(), $this->health->all());
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        return array_map(fn ($check) => $this->count($check->key()), $this->health->all());
    }

    public function count(string $check): int
    {
        return DB::query()->fromSub($this->health->get($check)->query(), 'findings')->count();
    }

    /** @return LengthAwarePaginator<int, \stdClass> */
    public function findings(string $check, int $perPage = 25): LengthAwarePaginator
    {
        $health = $this->health->get($check);

        return $health->order(DB::query()->fromSub($health->query(), 'findings'))->paginate(max(1, min(100, $perPage)));
    }
}
