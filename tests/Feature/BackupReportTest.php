<?php

use App\Models\Activity;
use App\Models\BackupReport;
use App\Models\User;
use App\Queries\TodayChecklist;
use App\Support\AdminNavigation;
use App\Support\BackupStatus;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    $this->token = str_repeat('b', 40);
    // Pinned: CI runs with .env.example (APP_ENV=local), where backups are not expected.
    config(['backup.report_token' => $this->token, 'backup.expected' => true, 'backup.max_age_hours' => 26, 'backup.restore_check_max_age_days' => 8]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->report = fn (array $data = []) => $this->postJson('/backups/report/'.$this->token, $data + [
        'kind' => 'BACKUP', 'status' => 'OK', 'source' => 'belbur-backup.sh',
        'started_at' => now()->subMinutes(3)->toIso8601String(), 'finished_at' => now()->toIso8601String(),
        'size_bytes' => 48_234_112, 'location' => 's3://belbur-backups/db/2026/11/belbur-20261120T070000Z.dump', 'detail' => '61 tables',
    ]);
    $this->checklistKeys = fn () => collect(app(TodayChecklist::class)->items())->pluck('key')->all();
});

it('records a report from the backup tool', function () {
    ($this->report)()->assertCreated();

    expect(BackupReport::query()->sole())
        ->kind->toBe('BACKUP')->status->toBe('OK')->source->toBe('belbur-backup.sh')
        ->size_bytes->toBe(48_234_112)->location->toContain('s3://belbur-backups/');
});

it('refuses a wrong or missing token and stays off until a token is set', function () {
    $this->postJson('/backups/report/'.str_repeat('x', 40), ['kind' => 'BACKUP', 'status' => 'OK'])->assertNotFound();
    config(['backup.report_token' => 'short']);
    $this->postJson('/backups/report/short', ['kind' => 'BACKUP', 'status' => 'OK'])->assertNotFound();
    config(['backup.report_token' => null]);
    $this->postJson('/backups/report/', ['kind' => 'BACKUP', 'status' => 'OK'])->assertNotFound();

    expect(BackupReport::query()->count())->toBe(0);
});

it('rejects malformed reports', function (array $data) {
    ($this->report)($data)->assertUnprocessable();
    expect(BackupReport::query()->count())->toBe(0);
})->with([
    'unknown kind' => [['kind' => 'SNAPSHOT']],
    'unknown status' => [['status' => 'MAYBE']],
    'negative size' => [['size_bytes' => -1]],
    'odd source' => [['source' => '<script>']],
]);

it('never records a finish time in the future, so a wrong clock cannot hide a missing backup', function () {
    ($this->report)(['finished_at' => now()->addDays(5)->toIso8601String()])->assertCreated();

    expect(BackupReport::query()->sole()->finished_at->lte(now()))->toBeTrue();
});

it('warns on the dashboard until backups and restore checks report, then while they are overdue or failing', function () {
    expect(BackupStatus::backupProblem())->toContain('No database backup has ever been reported')
        ->and(BackupStatus::restoreCheckProblem())->toContain('No restore check has ever been reported')
        ->and(($this->checklistKeys)())->toContain('backup', 'restore-check');

    ($this->report)()->assertCreated();
    ($this->report)(['kind' => 'RESTORE_CHECK', 'detail' => 'Restored: 812 customers'])->assertCreated();
    expect(BackupStatus::backupProblem())->toBeNull()->and(BackupStatus::restoreCheckProblem())->toBeNull()
        ->and(($this->checklistKeys)())->not->toContain('backup')->not->toContain('restore-check');

    $this->travel(27)->hours();
    expect(BackupStatus::backupProblem())->toContain('No database backup since 20 Nov 10:00')
        ->and(BackupStatus::restoreCheckProblem())->toBeNull();

    ($this->report)(['status' => 'FAILED', 'detail' => 'Failed while uploading the database backup to S3 (exit 1).', 'size_bytes' => null])->assertCreated();
    expect(BackupStatus::backupProblem())->toContain('The last database backup failed')->toContain('uploading the database backup to S3')->toContain('Last good one: 20 Nov 10:00');

    $this->travel(8)->days();
    expect(BackupStatus::restoreCheckProblem())->toContain('No restore check since');
});

it('does not warn where backups are not expected, such as a development machine', function () {
    config(['backup.expected' => false]);

    expect(BackupStatus::backupProblem())->toBeNull()->and(($this->checklistKeys)())->not->toContain('backup');
});

it('shows the backup history to administrators only', function () {
    ($this->report)()->assertCreated();
    ($this->report)(['kind' => 'RESTORE_CHECK', 'detail' => 'Restored: 812 customers, 9410 bills'])->assertCreated();

    $this->actingAs($this->admin)->get(route('admin.backups.index'))->assertOk()
        ->assertSee('Nightly backup')->assertSee('Restore check')->assertSee('Restored: 812 customers, 9410 bills')->assertSee('46.0 MB');

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.backups.index'))->assertForbidden();
});

it('tells administrators when backups are not reporting', function () {
    config(['backup.report_token' => null]);
    $this->actingAs($this->admin);

    Livewire::test('admin.backups.backups')->assertSee('Backups are not reporting here')->assertSee('No backup has reported yet');
});

it('lets an administrator dismiss a failure, and alerts again for a new failure or when a good one is overdue', function () {
    ($this->report)(['kind' => 'RESTORE_CHECK'])->assertCreated();
    ($this->report)()->assertCreated();
    $this->travel(1)->days();
    ($this->report)()->assertCreated();
    ($this->report)(['kind' => 'RESTORE_CHECK', 'status' => 'FAILED', 'detail' => 'Failed while checking the nightly seals: the night of 2026-11-11 is gone.'])->assertCreated();
    $failed = BackupReport::latestOf('RESTORE_CHECK');
    $badge = fn () => AdminNavigation::routeCounts()['admin.backups.index'] ?? 0;
    expect($badge())->toBe(1);

    $this->actingAs($this->admin);
    Livewire::test('admin.backups.backups')->assertSee('Restore check failed on 21 Nov 2026, 10:00.')->assertSee('Failed while checking the nightly seals.')
        ->call('dismiss', $failed->id)->assertRedirect(route('admin.backups.index'));
    $this->get(route('admin.backups.index'))->assertDontSee('Restore check failed on')->assertSee('Dismissed by '.$this->admin->name);
    expect(BackupStatus::restoreCheckProblem())->toBeNull()->and($badge())->toBe(0)
        ->and($failed->fresh())->status->toBe('FAILED')->dismissed_by->toBe($this->admin->id)
        ->and(Activity::query()->where('action', 'dismissed')->where('subject_type', 'BackupReport')->where('subject_id', (string) $failed->id)->count())->toBe(1);
    // A second click changes nothing.
    expect(BackupStatus::dismiss($failed->fresh(), $this->admin))->toBeFalse();

    // The next failure is its own alert.
    ($this->report)(['kind' => 'RESTORE_CHECK', 'status' => 'FAILED', 'detail' => 'Failed while downloading.'])->assertCreated();
    expect(BackupStatus::restoreCheckProblem())->toContain('Failed while downloading');
    expect(BackupStatus::dismiss(BackupReport::latestOf('RESTORE_CHECK'), $this->admin))->toBeTrue();

    // Dismissed, but no check has passed for over 8 days: that cannot be dismissed.
    $this->travel(8)->days();
    expect(BackupStatus::restoreCheckProblem())->toContain('No restore check since 20 Nov 10:00')
        ->and(BackupStatus::dismissable('RESTORE_CHECK'))->toBeNull();
});

it('does not offer to dismiss a failure when there has never been a good one, nor to meter agents', function () {
    ($this->report)(['status' => 'FAILED', 'detail' => 'Failed while starting.'])->assertCreated();
    $failed = BackupReport::latestOf('BACKUP');
    expect(BackupStatus::dismiss($failed, $this->admin))->toBeFalse()->and(BackupStatus::backupProblem())->toContain('never been a good one');

    ($this->report)(['finished_at' => now()->subHour()->toIso8601String()])->assertCreated();
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    expect(fn () => BackupStatus::dismiss($failed, $agent))->toThrow(AuthorizationException::class)
        ->and($failed->fresh()->dismissed_at)->toBeNull();
});
