<?php

use App\Support\SystemHealth;

/*
 * /up is what the outside uptime monitor calls (DEPLOYMENT.md). It must fail for the problems the staff
 * alert text cannot report on its own: no database, a stopped scheduler, a nearly full disk.
 */

beforeEach(function () {
    config(['monitoring.expected' => false, 'monitoring.min_free_disk_percent' => 0]);
});

it('answers up when the database is reachable', function () {
    $this->getJson('/up')->assertOk()->assertJson(['status' => 'up']);
});

it('answers down when the scheduler is expected but has stopped', function () {
    config(['monitoring.expected' => true, 'monitoring.heartbeat_minutes' => 15]);
    $this->getJson('/up')->assertStatus(500); // never run

    SystemHealth::beat('scheduler');
    $this->getJson('/up')->assertOk();

    $this->travel(16)->minutes();
    $this->getJson('/up')->assertStatus(500);
});

it('answers down when the disk is nearly full', function () {
    config(['monitoring.min_free_disk_percent' => 101]); // more than can ever be free
    $this->getJson('/up')->assertStatus(500);
});
