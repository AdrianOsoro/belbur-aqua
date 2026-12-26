<?php

use App\Models\Activity;
use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;

// A long log is browsed by date: "what happened on 3 March?" without paging back through months.
it('shows only the entries of the chosen days, as days in Nairobi', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($admin);
    $at = function (string $nairobi, string $what): void {
        Activity::query()->create(['actor_id' => null, 'action' => 'updated', 'subject_type' => 'System', 'description' => $what])
            ->forceFill(['created_at' => Carbon::parse($nairobi, 'Africa/Nairobi')->utc()])->save();
    };
    $at('2026-03-02 23:50', 'late on the 2nd');
    // 00:30 in Nairobi is 21:30 the evening before in UTC: still the 3rd here.
    $at('2026-03-03 00:30', 'just after midnight on the 3rd');
    $at('2026-03-03 23:59', 'last thing on the 3rd');
    $at('2026-03-04 08:00', 'morning of the 4th');

    Livewire::test('admin.activity.activity-log')
        ->set('from', '2026-03-03')->set('until', '2026-03-03')
        ->assertSee('just after midnight on the 3rd')->assertSee('last thing on the 3rd')
        ->assertDontSee('late on the 2nd')->assertDontSee('morning of the 4th')
        ->set('until', '')->assertSee('morning of the 4th')->assertDontSee('late on the 2nd')
        ->set('from', '')->set('until', '2026-03-02')->assertSee('late on the 2nd')->assertDontSee('just after midnight on the 3rd')
        // A date the browser could not have sent changes nothing.
        ->set('until', 'yesterday')->set('from', '2026-13-45')->assertSee('late on the 2nd')->assertSee('morning of the 4th');
});
