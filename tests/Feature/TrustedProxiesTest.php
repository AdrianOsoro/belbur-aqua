<?php

use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_test/ip', fn () => request()->ip())->middleware('web');
});

it('ignores a forwarded address unless it comes from a trusted proxy', function () {
    config(['app.trusted_proxies' => '127.0.0.1']);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeader('X-Forwarded-For', '1.2.3.4')
        ->get('/_test/ip')->assertSeeText('203.0.113.9');
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->withHeader('X-Forwarded-For', '1.2.3.4')
        ->get('/_test/ip')->assertSeeText('1.2.3.4');
});

it('keeps trusting any proxy by default, as before', function () {
    config(['app.trusted_proxies' => '*']);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeader('X-Forwarded-For', '1.2.3.4')
        ->get('/_test/ip')->assertSeeText('1.2.3.4');
});
