<?php

namespace Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Tests\Support\AccountSnapshotTestCase;

final class FinancialActorLockPostgresTest extends AccountSnapshotTestCase
{
    public function test_authorization_share_lock_allows_tariff_fk_insert_but_blocks_actor_revocation(): void
    {
        $config = $this->configuration;
        $other = new PDO(
            "pgsql:host={$config['host']};port={$config['port']};dbname=belbur_aqua_test",
            $config['username'], $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $other->exec("SET statement_timeout = '500ms'");
        $date = CarbonImmutable::parse((string) DB::table('tariff_schedules')->min('effective_from'))
            ->startOfMonth()->subMonth()->toDateString();
        DB::beginTransaction();
        $other->beginTransaction();
        try {
            DB::table('users')->where('id', $this->fixture->actor)->sharedLock()->first();
            $lock = $other->prepare('SELECT id FROM tariff_schedules WHERE id = ? FOR UPDATE');
            $lock->execute([$this->fixture->tariff]);
            // The creator FK requires KEY SHARE. An exclusive actor lock would
            // block it and enable the opposing actor/tariff wait cycle.
            $insert = $other->prepare('INSERT INTO tariff_schedules (name, effective_from, effective_to, standing_fee, due_days, created_by) VALUES (?, ?, ?, 0, 15, ?)');
            self::assertTrue($insert->execute([$this->fixture->marker.'-FK', $date, $date, $this->fixture->actor]));
            $other->rollBack();

            $other->beginTransaction();
            try {
                $revoke = $other->prepare('UPDATE users SET active = false WHERE id = ?');
                $revoke->execute([$this->fixture->actor]);
                self::fail('Actor revocation must wait for the authorization transaction.');
            } catch (PDOException $exception) {
                self::assertSame('57014', $exception->getCode());
            }
        } finally {
            if ($other->inTransaction()) {
                $other->rollBack();
            }
            DB::rollBack();
        }
        self::assertTrue((bool) DB::table('users')->where('id', $this->fixture->actor)->value('active'));
    }
}
