<?php

/*
 * Boundaries the code is organised around (architecture step E). Each rule is one that held when it was added:
 * a failure means new code crossed a line on purpose or by accident, so look before relaxing it.
 */

arch('no debugging calls are left in the app')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

arch('money services announce what happened; texts and collections react (App\Reactions)')
    ->expect(['App\Services\PaymentService', 'App\Services\BillingService'])
    ->not->toUse(['App\Sms\CustomerNotifications', 'App\Jobs\AdvanceReconnections']);

arch('reactions and events are small final classes')
    ->expect(['App\Reactions', 'App\Events'])
    ->toBeFinal();

arch('reactions are not called directly, only through their events')
    ->expect('App\Reactions')
    ->toOnlyBeUsedIn(['App\Providers']);

arch('statuses and kinds are enums')
    ->expect('App\Enums')
    ->toBeEnums();

arch('models hold data, not workflows')
    ->expect('App\Models')
    ->not->toUse(['App\Services', 'App\Queries', 'App\Jobs', 'App\Reactions']);

arch('controllers only receive requests: no SQL of their own')
    ->expect('App\Http\Controllers')
    ->not->toUse('Illuminate\Support\Facades\DB');
