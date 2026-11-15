<?php

use App\Support\SystemHealth;
use Illuminate\Support\Facades\Mail;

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

it('warns on System health when production cannot send email, so "Forgot password" would not work', function () {
    config(['monitoring.expected' => true, 'mail.default' => 'log']);
    expect(SystemHealth::problems())->toHaveKey('mail');

    config(['mail.default' => 'smtp']);
    expect(SystemHealth::problems())->not->toHaveKey('mail');
});

it('sends a test email, and refuses when emails only go to the log', function () {
    Mail::fake();
    config(['mail.default' => 'log']);
    $this->artisan('mail:test', ['to' => 'owner@example.test'])->assertFailed();

    config(['mail.default' => 'smtp']);
    $this->artisan('mail:test', ['to' => 'owner@example.test'])->expectsOutputToContain('Sent to owner@example.test')->assertSuccessful();
});

it('keeps every page out of search engines', function () {
    $this->get(route('login'))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    expect(file_get_contents(public_path('robots.txt')))->toContain("Disallow: /\n");
});
