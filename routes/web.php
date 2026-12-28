<?php

use App\Http\Controllers\BackupReportController;
use App\Http\Controllers\CustomerLookupController;
use App\Http\Controllers\DismissFailedTextController;
use App\Http\Controllers\InboundSmsController;
use App\Http\Controllers\KcbNotificationController;
use App\Http\Controllers\MpesaCallbackController;
use App\Http\Controllers\MpesaPromptCallbackController;
use App\Http\Controllers\OfflineReadingController;
use App\Http\Controllers\PrintableDocumentController;
use App\Http\Controllers\ReadingPhotoController;
use App\Http\Controllers\ReceiptVerifyController;
use App\Http\Controllers\SmsDeliveryReportController;
use App\Http\Controllers\SourceReadingPhotoController;
use App\Http\Controllers\StatementLinkController;
use App\Models\OfflineReading;
use App\Models\TariffSchedule;
use App\Queries\AdminOverview;
use App\Queries\TariffSimulation;
use App\Support\Staff;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::redirect('/', '/dashboard')->name('home');

// Calls from outside services (Safaricom M-Pesa C2B, Africa's Talking, the backup tool): no CSRF token;
// each is guarded by a secret token in the URL. Laravel 13's web group runs PreventRequestForgery, so that
// is the class to leave out: leaving out its old name (ValidateCsrfToken) kept the check and every call
// was refused with 419 outside tests, where the check is skipped (CallbackCsrfTest).
// Each has its own limit (AppServiceProvider): with one shared counter per address, a burst of delivery
// reports from Africa's Talking used up the limit for customers' texts coming in from the same servers.
Route::withoutMiddleware([PreventRequestForgery::class])->group(function () {
    Route::post('/mpesa/c2b/{token}/validation', [MpesaCallbackController::class, 'validation'])->name('mpesa.c2b.validation')->middleware('throttle:webhook-mpesa');
    Route::post('/sms/inbound/{token}', InboundSmsController::class)->name('sms.inbound')->middleware('throttle:webhook-sms-inbound');
    // A bulk send brings a burst of delivery reports: 120 a minute dropped some, leaving texts "Sent" for good.
    Route::post('/sms/delivery/{token}', SmsDeliveryReportController::class)->name('sms.delivery')->middleware('throttle:webhook-sms-delivery');
    Route::post('/mpesa/c2b/{token}/confirmation', [MpesaCallbackController::class, 'confirmation'])->name('mpesa.c2b.confirmation')->middleware('throttle:webhook-mpesa');
    // The backup tool reporting each run (deploy/backup/); guarded by BACKUP_REPORT_TOKEN.
    Route::post('/backups/report/{token}', BackupReportController::class)->name('backups.report')->middleware('throttle:webhook-backup');
});

// Receipts anyone can check (the QR code on each receipt; App\Support\ReceiptSignature): public, no login. None of
// the web group: no session (a session row for every scan, for a page that keeps nothing), no cookies, no user. Its
// own rate limit (AppServiceProvider).
Route::get('/verify', ReceiptVerifyController::class)->name('receipts.verify')
    ->withoutMiddleware('web')->middleware('throttle:receipt-verify');

// A customer's own statement, from the link in their bill text (StatementLinkController, StatementLinks): public, no
// login, none of the web group (no session, no cookies), its own rate limit. A wrong or stopped link: the same 404.
// Each with its own rate limit (AppServiceProvider): the PDF, which runs Typst, much tighter, per link.
Route::withoutMiddleware('web')->group(function () {
    Route::get('/s/{token}', [StatementLinkController::class, 'show'])->name('statement-links.show')->middleware('throttle:statement-link');
    Route::get('/s/{token}/pdf', [StatementLinkController::class, 'pdf'])->name('statement-links.pdf')->middleware('throttle:statement-link-pdf');
});
// Safaricom's result for an M-Pesa prompt (App\Mpesa\PayPrompts): none of the web group (no session, cookies or
// CSRF token), like /verify; the secret token in the URL and the prompt's own CheckoutRequestID guard it.
Route::post('/mpesa/stk/{token}/callback', MpesaPromptCallbackController::class)->name('mpesa.stk.callback')
    ->withoutMiddleware('web')->middleware('throttle:webhook-mpesa');

// KCB's payment notifications (App\Kcb): none of the web group, like the one above. The secret token in the URL and KCB's
// signature over the body guard it.
Route::post('/kcb/ipn/{token}', KcbNotificationController::class)->name('kcb.ipn')
    ->withoutMiddleware('web')->middleware('throttle:webhook-kcb');

Route::middleware(['auth', 'verified'])->group(function () {
    // Meter agents only record readings, so they go straight to that screen.
    Route::get('dashboard', fn (AdminOverview $overview) => Staff::permits(request()->user(), 'manage')
        ? view('dashboard', $overview->data())
        : redirect()->route('readings.record')
    )->name('dashboard');
});

// The eye button in the admin header: hide or show money amounts on screen. Saved without the activity log
// (a display preference, pressed many times a day).
Route::middleware(['auth', 'ability:manage'])->post('/preferences/amounts', function () {
    $user = request()->user();
    $user->forceFill(['hide_amounts' => request()->boolean('hidden')])->saveQuietly();

    return response()->noContent();
})->name('preferences.amounts');

/*
|--------------------------------------------------------------------------
| Meter operations
|--------------------------------------------------------------------------
|
| Both Admin and Meter Agent can record meter readings.
|
*/

Route::middleware([
    'auth',
    'ability:record-readings',
])->group(function () {

    Route::livewire(
        '/readings',
        'meter-readings.record-reading'
    )->name('readings.record');

    // The meter photo kept with a reading (private storage; staff only).
    Route::get('/readings/{reading}/photo', ReadingPhotoController::class)->name('readings.photo');

    // Readings taken with no signal (OfflineReadingService): the round's meters for the phone to keep, and each
    // reading sent once the signal is back. A walk through a dead zone sends a few dozen at once.
    Route::get('/readings/offline/round', [OfflineReadingController::class, 'round'])->name('readings.offline.round')->middleware('throttle:20,1');
    Route::post('/readings/offline', [OfflineReadingController::class, 'store'])->name('readings.offline.store')->middleware('throttle:180,1');

    // The scheme's own borehole, domestic and bulk supply meters, read monthly.
    Route::livewire(
        '/readings/source',
        'meter-readings.source-readings'
    )->name('readings.source');

    // The photo kept with a source meter reading.
    Route::get('/readings/source/{sourceReading}/photo', SourceReadingPhotoController::class)->name('readings.source.photo');
});

/*
|--------------------------------------------------------------------------
| Admin operations
|--------------------------------------------------------------------------
|
| Only administrators can access billing, payments, customers,
| meters, reports, settings, etc.
|
*/

Route::middleware([
    'auth',
    'ability:manage',
])->prefix('admin')->name('admin.')->group(function () {

    Route::livewire(
        '/reports/data-health',
        'admin.reports.data-health'
    )->name('reports.data-health');

    Route::livewire('/reports/finance', 'admin.reports.finance')->name('reports.finance');

    Route::livewire(
        '/reports/water',
        'admin.reports.water-statistics'
    )->name('reports.water');

    // WASREB's yearly performance indicators for a financial year, with the figures entered by hand.
    Route::livewire('/reports/wasreb', 'admin.reports.wasreb')->name('reports.wasreb');

    Route::livewire(
        '/payments',
        'admin.payments.record-payment'
    )->name('payments.record');

    Route::livewire('/payments/mpesa', 'admin.payments.mpesa')->name('payments.mpesa');
    // A statement held against what is recorded, both ways (reads only).
    Route::livewire('/payments/mpesa/check', 'admin.payments.reconcile')->name('payments.reconcile');

    Route::livewire(
        '/customers/cutover',
        'admin.customers.cutover'
    )->name('customers.cutover');

    Route::livewire(
        '/customers/import',
        'admin.customers.import-customers'
    )->name('customers.import');

    Route::livewire(
        '/customers',
        'admin.customers.manage-customers'
    )->name('customers.index');

    // The old account list duplicated Customers; keep the address working for bookmarks.
    Route::redirect('/billing/accounts', '/admin/customers')->name('billing.accounts');

    // A customer's page. The route name is kept from when it lived under Billing; old links redirect.
    Route::livewire(
        '/customers/{customer}',
        'admin.billing.customer-account-detail'
    )->whereNumber('customer')->name('billing.accounts.show');

    Route::get('/billing/accounts/{customer}', fn (string $customer) => redirect()->route('admin.billing.accounts.show', $customer, 301))
        ->whereNumber('customer');

    Route::livewire(
        '/readings/corrections',
        'admin.readings.correct-reading'
    )->name('readings.corrections');

    // Readings taken with no signal that could not be saved as they stood, for the office to decide.
    Route::livewire(
        '/readings/offline',
        'admin.readings.offline-readings'
    )->name('readings.offline');

    // The photo sent with such a reading (kept until it is saved; then the reading has it too).
    Route::get('/readings/offline/{offlineReading}/photo', function (OfflineReading $offlineReading) {
        $disk = Storage::disk('reading-photos');
        abort_unless($offlineReading->photo_path !== null && $disk->exists($offlineReading->photo_path), 404);

        return $disk->response($offlineReading->photo_path, 'offline-reading-'.$offlineReading->id.'.'.pathinfo($offlineReading->photo_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    })->name('readings.offline.photo');

    Route::livewire(
        '/service-management/new-service-fees',
        'admin.service-management.new-service-fees'
    )->name('service-fees.index');

    Route::livewire(
        '/service-management/disconnections',
        'admin.service-management.disconnections'
    )->name('disconnections.index');

    Route::livewire(
        '/service-management/reconnections',
        'admin.service-management.reconnections'
    )->name('reconnections.index');

    Route::get('/billing/bills/{bill}/print', [PrintableDocumentController::class, 'bill'])->name('billing.bills.print');
    Route::get('/billing/run/{month}/bills/print', [PrintableDocumentController::class, 'bills'])->name('billing.run.bills.print');
    Route::get('/billing/run/{month}/bills/pdf', [PrintableDocumentController::class, 'billsPdf'])->name('billing.run.bills.pdf')->middleware('throttle:6,1');
    Route::get('/billing/run/{month}/statements/pdf', [PrintableDocumentController::class, 'statementsPdf'])->name('billing.run.statements.pdf')->middleware('throttle:6,1');
    Route::get('/payments/{payment}/receipt', [PrintableDocumentController::class, 'receipt'])->name('payments.receipt');
    Route::get('/money-flow/{month}/print', [PrintableDocumentController::class, 'moneyFlow'])->name('money-flow.print');
    Route::get('/customers/lookup', CustomerLookupController::class)->name('customers.lookup');
    Route::get('/customers/{customer}/statement/print', [PrintableDocumentController::class, 'statement'])->name('customers.statement.print');
    Route::get('/customers/{customer}/statement/pdf', [PrintableDocumentController::class, 'statementPdf'])->name('customers.statement.pdf')->middleware('throttle:20,1');

    Route::livewire(
        '/billing/run',
        'admin.billing.billing-run'
    )->name('billing.run');

    Route::livewire(
        '/billing/tariffs',
        'admin.billing.tariffs'
    )->name('billing.tariffs');

    // What a bill would be for so much water, at the counter (worked out in the browser; nothing saved).
    Route::livewire('/billing/calculator', 'admin.billing.bill-calculator')->name('billing.calculator');

    // Try a tariff change on the last months' real bills before making it (worked out in the browser).
    Route::livewire('/billing/tariffs/try', 'admin.billing.tariff-simulator')->name('billing.tariffs.try');
    Route::get('/billing/tariffs/try/data', function (Request $request, TariffSimulation $simulation) {
        $category = (string) $request->query('category', 'DOMESTIC');
        abort_unless(array_key_exists($category, TariffSchedule::CATEGORIES), 404);

        return response()->json(['tariff' => $simulation->inForce($category), 'bills' => $simulation->pastBills($category)], headers: ['Cache-Control' => 'no-store']);
    })->name('billing.tariffs.try.data');

    Route::livewire('/settings', 'admin.settings.settings')->name('settings.index');
    Route::livewire('/jobs', 'admin.jobs.jobs')->name('jobs.index');
    Route::livewire('/approvals', 'admin.approvals.approvals')->name('approvals.index');
    Route::livewire('/meters', 'admin.meters.meters')->name('meters.index');
    Route::livewire('/meters/health', 'admin.meters.meter-health')->name('meters.health');
    // Its address while it was "Meters to replace first".
    Route::redirect('/meters/replace-first', '/admin/meters/health');
    Route::livewire('/plant', 'admin.plant.plant-log')->name('plant.index');
    Route::livewire('/money-flow', 'admin.money.money-flow')->name('money-flow');
    Route::livewire('/expenses', 'admin.money.expenses')->name('expenses.index');
    Route::livewire('/service-management/interruptions', 'admin.service-management.interruptions')->name('interruptions.index');
    Route::get('/jobs/print', [PrintableDocumentController::class, 'jobs'])->name('jobs.print');
    Route::get('/jobs/{order}/photo', [PrintableDocumentController::class, 'jobPhoto'])->name('jobs.photo');
    Route::livewire('/staff', 'admin.staff.manage-staff')->name('staff.index');
    Route::livewire('/activity', 'admin.activity.activity-log')->name('activity.index');
    Route::livewire('/backups', 'admin.backups.backups')->name('backups.index');
    Route::livewire('/system', 'admin.system.system-health')->name('system.index');
    Route::livewire('/messages', 'admin.messages.sms-messages')->name('messages.index');
    Route::post('/messages/{message}/dismiss', DismissFailedTextController::class)->name('messages.dismiss')->whereNumber('message');
    Route::livewire('/messages/new', 'admin.messages.compose')->name('messages.compose');
    Route::livewire('/messages/bill-texts', 'admin.messages.bill-texts')->name('messages.bills');
    Route::livewire('/messages/leaks', 'admin.messages.possible-leaks')->name('messages.leaks');

});

require __DIR__.'/settings.php';
