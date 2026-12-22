<?php

use App\Support\RustTool;

/*
 * The runner every report tool goes through (App\Support\RustTool): the contract in belbur-aqua-rust's AGENTS.md,
 * exit 0 nothing to report, 1 something found, anything else a failure with the reason on stderr.
 */

beforeEach(function () {
    $this->dir = storage_path('framework/testing/rust-tool-'.uniqid());
    mkdir($this->dir, 0755, true);
    // A stand-in tool: $script is the shell body; "$2" is the export's path or "-".
    $this->tool = function (string $script): RustTool {
        file_put_contents($this->dir.'/tool', "#!/bin/sh\n".$script."\n");
        chmod($this->dir.'/tool', 0755);

        return new RustTool('test-tool', $this->dir.'/tool');
    };
});

afterEach(function () {
    array_map('unlink', glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('reads the report on exit 0 and on exit 1, which means something was found', function (int $exit) {
    $tool = ($this->tool)("cat \"\$2\"\nexit {$exit}");

    expect($tool->reportOnFile(fn ($stream) => fwrite($stream, '{"findings":[1,2]}'), 10))->toBe(['findings' => [1, 2]])
        ->and($tool->reportOnInput(['findings' => [3]], 10))->toBe(['findings' => [3]]);
})->with([0, 1]);

it('says a failed exit with the tool\'s own reason, even when it printed a report', function () {
    $tool = ($this->tool)("echo '{\"findings\":[]}'\necho 'test-tool: bad format 9' >&2\nexit 2");

    expect(fn () => $tool->reportOnFile(fn ($stream) => fwrite($stream, '{}'), 10))->toThrow(RuntimeException::class, 'test-tool failed (exit 2): test-tool: bad format 9')
        ->and(fn () => $tool->reportOrNullOnInput([], 10))->toThrow(RuntimeException::class, 'test-tool failed (exit 2)');
});

it('refuses output that is not a JSON object, unless the caller refuses it in its own words', function (string $output) {
    $tool = ($this->tool)("echo '{$output}'");

    expect(fn () => $tool->reportOnInput([], 10))->toThrow(RuntimeException::class, 'test-tool failed (exit 0)')
        ->and($tool->reportOrNullOnInput([], 10))->toBeNull();
})->with(['Segmentation fault', '42', '"text"']);

it('never leaves the export behind, even when the tool fails or the export cannot be written', function () {
    $paths = $this->dir.'/paths';
    $tool = ($this->tool)("echo \"\$2\" >> {$paths}\nexit 3");
    expect(fn () => $tool->reportOnFile(fn ($stream) => fwrite($stream, '{}'), 10))->toThrow(RuntimeException::class);
    $used = trim((string) file_get_contents($paths));
    expect($used)->not->toBe('')->and(file_exists($used))->toBeFalse();

    // (fuzzy-match's export holds names and phone numbers.)
    $before = glob(sys_get_temp_dir().'/test-tool-*') ?: [];
    expect(fn () => $tool->reportOnFile(fn ($stream) => throw new RuntimeException('export broke'), 10))->toThrow(RuntimeException::class, 'export broke')
        ->and(glob(sys_get_temp_dir().'/test-tool-*') ?: [])->toBe($before);
});

it('is installed only as an executable file', function () {
    $tool = ($this->tool)('exit 0');
    expect($tool->installed())->toBeTrue();

    chmod($this->dir.'/tool', 0644);
    expect($tool->installed())->toBeFalse()
        ->and((new RustTool('test-tool', $this->dir.'/missing'))->installed())->toBeFalse();
});
