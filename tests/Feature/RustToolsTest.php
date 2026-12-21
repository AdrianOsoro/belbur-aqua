<?php

use App\Models\User;
use App\Support\RustTools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

// System health → Rust tools: what is installed, at which version, how it is set, and how it is doing.

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->dir = storage_path('framework/testing/rust-tools-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    // A stand-in for an installed tool: an executable file and the version the installer wrote beside it.
    $this->install = function (string $tool, string $version): string {
        $path = $this->dir.'/'.$tool;
        file_put_contents($path, "#!/bin/sh\nexit 2\n");
        chmod($path, 0755);
        file_put_contents($path.'.version', $version."\n");

        return $path;
    };
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('reads the pinned versions', function () {
    expect(RustTools::pinned())->toMatchArray(['statement-reader' => '0.1.2', 'bill-checker' => '0.5.0', 'collection-priority' => '0.1.1'])
        ->and(RustTools::pinned())->not->toHaveKey('load-test');
});

it('shows each tool installed or not, its version against the pinned one, its mode and its last run', function () {
    config([
        'billing.bill_checker_binary' => ($this->install)('bill-checker', '0.1.0'),
        'mpesa.statement.rust_binary' => ($this->install)('statement-reader', '0.1.0'),
        'mpesa.statement.reader' => 'compare',
        'data-health.meter_patterns_binary' => $this->dir.'/meter-patterns',
    ]);
    DB::table('automation_runs')->insert(['automation' => 'billing:check', 'started_at' => now(), 'finished_at' => now(), 'summary' => 'Bill check: 0 findings.']);
    foreach (range(1, 12) as $n) {
        RustTools::recordComparison('statement-reader', true);
    }

    $tools = collect(RustTools::all())->keyBy('tool');
    expect($tools['bill-checker'])->toMatchArray(['installed' => true, 'version' => '0.1.0', 'pinned' => '0.5.0'])
        ->and($tools['meter-patterns']['installed'])->toBeFalse()
        ->and($tools['statement-reader'])->toMatchArray(['mode' => 'compare', 'agreed' => 12, 'disagreed' => 0]);

    Livewire::actingAs($this->admin)->test('admin.system.system-health')
        ->assertSee('Rust tools')
        ->assertSee('The app expects 0.5.0: run deploy/fetch-rust-tools.sh bill-checker.')
        ->assertSee('Bill check: 0 findings.')
        ->assertSeeText('12 agreed, 0 disagreed with PHP in the last 30 days.')
        ->assertSee('Ready to switch to rust.')
        ->assertSee('Not installed');
});

it('says when a tool disagreed with PHP, and does not call it ready', function () {
    config(['customer-imports.normalizer' => 'compare']);
    foreach (range(1, 15) as $n) {
        RustTools::recordComparison('customer-import-normalizer', $n !== 7);
    }

    Livewire::actingAs($this->admin)->test('admin.system.system-health')
        ->assertSeeText('14 agreed, 1 disagreed with PHP in the last 30 days.')
        ->assertSee('The log says which rows and fields differed.')
        ->assertDontSee('Ready to switch to rust.');
});
