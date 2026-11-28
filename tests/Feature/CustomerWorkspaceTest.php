<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerNote;
use App\Models\Payment;
use App\Models\SmsCampaign;
use App\Models\User;
use App\Queries\CustomerDirectory;
use App\Queries\CustomerTimeline;
use App\Support\BusinessDate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['name' => 'Desk Admin', 'role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'WS-0001', 'name' => 'Grace Chebet', 'status' => 'ACTIVE', 'phone' => '0712 345 678']);
    Connection::create(['connection_number' => 'CON-WS-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'Belbur', 'address' => 'Plot 7']);
    $this->other = Customer::create(['customer_number' => 'WS-0002', 'name' => 'Other Person', 'status' => 'ACTIVE']);
    Connection::create(['connection_number' => 'CON-WS-2', 'customer_id' => $this->other->id, 'status' => 'ACTIVE', 'zone' => 'Kapsoya']);
});

it('shows the customer base at a glance and filters the list from the summary cards', function () {
    AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '1500.00', 'adjustment_date' => '2026-01-01', 'reason' => 'Cutover', 'created_by' => $this->admin->id]);
    Payment::create(['payment_number' => 'WS-P1', 'customer_id' => $this->other->id, 'amount' => '300.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id]);

    Livewire::test('admin.customers.manage-customers')
        ->assertSee('Active customers')->assertSee('KES 1,500.00')->assertSee('KES 300.00')->assertSee('Account health')
        ->assertSee('Grace Chebet')->assertSee('Other Person')
        ->call('show', 'owing')->assertSet('balanceFilter', 'OWING')->assertSet('sort', 'BALANCE_HIGH')
        ->assertSee('Grace Chebet')->assertDontSee('Other Person')
        ->call('show', 'credit')->assertSee('Other Person')->assertDontSee('Grace Chebet')
        ->call('show', 'no_phone')->assertSet('flag', 'no_phone')->assertSee('Other Person')->assertDontSee('Grace Chebet')
        ->call('clearFilters')->set('zone', 'Kapsoya')->assertSee('Other Person')->assertDontSee('Grace Chebet');
});

it('links each row to the customer page with the list it came from, and walks that list', function () {
    Livewire::test('admin.customers.manage-customers')->set('search', 'e')
        ->assertSeeHtml(e(route('admin.billing.accounts.show', ['customer' => $this->customer->id, 'list' => ['search' => 'e']])));

    $this->get(route('admin.billing.accounts.show', ['customer' => $this->customer->id, 'list' => ['search' => 'e']]))
        ->assertOk()->assertSee('Grace Chebet')->assertSee('1 of 2')
        ->assertSee(route('admin.billing.accounts.show', ['customer' => $this->other->id, 'list' => ['search' => 'e']]), false);

    expect(app(CustomerDirectory::class)->ids(['sort' => 'NAME']))->toBe([$this->customer->id, $this->other->id]);
});

it('sends old links to the customer page', function () {
    $this->get('/admin/billing/accounts/'.$this->customer->id)->assertRedirect(route('admin.billing.accounts.show', $this->customer->id));
    Livewire::withQueryParams(['customer' => $this->customer->id, 'edit' => 1])->test('admin.customers.manage-customers')
        ->assertRedirect(route('admin.billing.accounts.show', ['customer' => $this->customer->id, 'edit' => 1]));
    Livewire::withQueryParams(['customer' => 999999])->test('admin.customers.manage-customers')->assertNoRedirect();
});

it('edits, deactivates and reactivates a customer from their page', function () {
    $page = Livewire::test('admin.billing.customer-account-detail', ['customer' => $this->other])
        ->assertSee('Other Person')->assertSee('No phone number')
        ->call('editCustomer', $this->other->id)->assertSet('showForm', true)->assertSet('name', 'Other Person')
        ->set('phone', '0700 111 222')->set('smsOptOut', true)->call('saveCustomer')->assertHasNoErrors()
        ->assertSet('showForm', false)->assertSee('0700 111 222');
    expect($this->other->fresh())->phone->toBe('0700 111 222')->sms_opt_out->toBeTrue();

    $page->set('phone', 'call me')->call('editCustomer', $this->other->id)->set('phone', 'call me')->call('saveCustomer')->assertHasErrors('phone');

    // Water is still on: refused until disconnected.
    $page->call('requestDeactivateCustomer', $this->other->id)->assertSet('showDeactivateConfirmation', false)->assertSee('still has an active water connection');
    Connection::query()->where('customer_id', $this->other->id)->update(['status' => 'DISCONNECTED']);
    $page->call('requestDeactivateCustomer', $this->other->id)->assertSee('Confirm deactivation')->call('deactivateCustomer');
    expect($this->other->fresh()->status)->toBe('INACTIVE');
    $page->call('reactivateCustomer', $this->other->id);
    expect($this->other->fresh()->status)->toBe('ACTIVE');

    Livewire::withQueryParams(['edit' => 1])->test('admin.billing.customer-account-detail', ['customer' => $this->customer])
        ->assertSet('showForm', true)->assertSet('editingCustomerId', $this->customer->id);
});

it('keeps notes on a customer, pinned ones on the page header and all in the timeline', function () {
    $notes = Livewire::test('admin.customers.customer-notes', ['customerId' => $this->customer->id])
        ->call('add')->assertHasErrors('body')
        ->set('body', 'Agreed to pay half on the 15th')->call('add')->assertHasNoErrors()->assertDispatched('customer-notes-changed')
        ->assertSee('Agreed to pay half on the 15th')->assertSee('Desk Admin');
    $note = CustomerNote::sole();
    $notes->call('togglePin', $note->id);
    expect($note->fresh()->pinned)->toBeTrue();

    Livewire::test('admin.billing.customer-account-detail', ['customer' => $this->customer])->assertSee('Agreed to pay half on the 15th');
    Livewire::test('admin.customers.customer-overview', ['customerId' => $this->customer->id])
        ->assertSee('Pinned note')->assertSee('Water use, last 12 months')
        ->set('kind', 'payment')->assertDontSee('Pinned note');

    // Another customer's note cannot be touched from here.
    $foreign = CustomerNote::create(['customer_id' => $this->other->id, 'body' => 'Theirs', 'created_by' => $this->admin->id]);
    try {
        $notes->call('delete', $foreign->id);
    } catch (ModelNotFoundException) {
    }
    expect($foreign->fresh())->not->toBeNull();
    Livewire::test('admin.customers.customer-notes', ['customerId' => $this->customer->id])->call('delete', $note->id);
    expect(CustomerNote::query()->whereKey($note->id)->exists())->toBeFalse();
});

it('merges bills, payments, adjustments, notes and changes into one timeline, newest first', function () {
    AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '200.00', 'adjustment_date' => now()->subDays(3)->toDateString(), 'reason' => 'Cutover', 'created_by' => $this->admin->id]);
    Payment::create(['payment_number' => 'WS-P2', 'customer_id' => $this->customer->id, 'amount' => '150.00', 'method' => 'MPESA', 'transaction_reference' => 'QX12AB', 'paid_at' => now()->subDay(), 'recorded_by' => $this->admin->id]);
    CustomerNote::create(['customer_id' => $this->customer->id, 'body' => 'Gate code 4411', 'created_by' => $this->admin->id]);

    $events = app(CustomerTimeline::class)->for($this->customer);

    expect($events->where('kind', '!=', 'change')->pluck('kind')->take(3)->all())->toBe(['note', 'payment', 'adjustment'])
        ->and($events->firstWhere('kind', 'payment')['detail'])->toContain('QX12AB');
});

it('messages and exports the ticked customers', function () {
    Bus::fake();
    $this->other->update(['phone' => '0711 000 111']);
    $list = Livewire::test('admin.customers.manage-customers')
        ->set('selected', [(string) $this->customer->id, (string) $this->other->id])->assertSee('2 selected');
    $list->call('export')->assertFileDownloaded('customers-'.BusinessDate::today()->toDateString().'.csv');
    $list->call('messageSelected')->assertRedirect(route('admin.messages.compose', ['customers' => $this->customer->id.','.$this->other->id]));

    Livewire::withQueryParams(['customers' => $this->customer->id.','.$this->other->id])->test('admin.messages.compose')
        ->assertSet('audience', 'selected')->assertSee('Grace Chebet, Other Person')->assertSee('2 customers')
        ->set('body', 'Hello {first_name}')->call('review')->call('send')->assertHasNoErrors();
    expect(SmsCampaign::sole())->audience->toBe('selected')->audience_label->toBe('2 chosen customers');
});

it('finds customers for the command palette and remembers the ones opened recently', function () {
    $this->getJson(route('admin.customers.lookup', ['q' => 'grace']))->assertOk()
        ->assertJsonPath('recent', false)->assertJsonCount(1, 'customers')
        ->assertJsonPath('customers.0.name', 'Grace Chebet')
        ->assertJsonPath('customers.0.url', route('admin.billing.accounts.show', $this->customer->id, absolute: false));

    $this->getJson(route('admin.customers.lookup'))->assertOk()->assertJsonPath('recent', true)->assertJsonCount(0, 'customers');
    $this->get(route('admin.billing.accounts.show', $this->other->id))->assertOk();
    config(['billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670']);
    $this->get(route('admin.billing.accounts.show', $this->customer->id))->assertOk()
        ->assertSee('Paybill 522533, Account 8104670');
    $this->getJson(route('admin.customers.lookup'))->assertJsonPath('customers.0.name', 'Grace Chebet')->assertJsonPath('customers.1.name', 'Other Person');

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->getJson(route('admin.customers.lookup', ['q' => 'grace']))->assertForbidden();
});

it('goes straight from adding a customer to adding their water connection and meter', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($admin);

    $list = Livewire::test('admin.customers.manage-customers')
        ->call('createCustomer')->set('name', 'Kilaon Bass')->set('phone', '0712345678')->call('saveCustomer')->assertHasNoErrors();
    $customer = Customer::query()->where('name', 'Kilaon Bass')->sole();
    $list->assertRedirect(route('admin.billing.accounts.show', ['customer' => $customer->id, 'tab' => 'connections', 'add' => 'connection', 'new' => 1]));

    // The page opens on the Connections tab with the form open and a word on what comes next.
    $this->get(route('admin.billing.accounts.show', ['customer' => $customer->id, 'tab' => 'connections', 'add' => 'connection', 'new' => 1]))->assertOk();
    Livewire::test('admin.customers.customer-connections', ['customerId' => $customer->id, 'openForm' => true, 'justAdded' => true])
        ->assertSet('showConnectionForm', true)
        ->assertSee('Kilaon Bass was added as '.$customer->customer_number.'. Now add their water connection and meter below')
        ->set('meterNumber', 'KB-METER-1')->set('initialReading', '0')->call('saveConnection')->assertHasNoErrors()
        ->assertSet('showConnectionForm', false)->assertDontSee('Now add their water connection');
    expect($customer->connections()->sole()->meterInstallations()->sole()->meter->meter_number)->toBe('KB-METER-1');

    // Until then, the customer page offers the same step from its "No water connection yet" warning.
    $other = Customer::create(['customer_number' => 'CUS-NOCON', 'name' => 'No Connection Yet', 'status' => 'ACTIVE']);
    $this->get(route('admin.billing.accounts.show', $other))->assertOk()
        ->assertSee('No water connection yet.')->assertSee('Add connection and meter')
        ->assertSee(route('admin.billing.accounts.show', ['customer' => $other->id, 'tab' => 'connections', 'add' => 'connection']));
    Livewire::test('admin.customers.customer-connections', ['customerId' => $other->id])->assertSet('showConnectionForm', false);
});

it('reads the customer page top to bottom: who, where the account and water stand, and what to do', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $customer = Customer::create(['customer_number' => 'CUS-HEAD', 'name' => 'Header Customer', 'status' => 'ACTIVE', 'phone' => '0712345678', 'email' => 'header@example.invalid']);
    Connection::create(['connection_number' => 'CON-HEAD', 'customer_id' => $customer->id, 'status' => 'DISCONNECTED', 'connected_at' => '2026-01-01']);

    $this->actingAs($admin)->get(route('admin.billing.accounts.show', $customer))->assertOk()
        ->assertSeeInOrder(['Header Customer', 'CUS-HEAD', 'Water off: disconnected', 'More details', 'header@example.invalid', 'Account balance', 'Overdue', 'Last payment', 'Record payment'])
        // On a phone four tabs stay in the row and the others sit under More.
        ->assertSee('max-md:hidden', false)->assertSee('aria-haspopup="true"', false);

    // The customer list folds its filters behind one button below laptop width.
    $this->get(route('admin.customers.index'))->assertOk()->assertSee('Filters and sort')->assertSee('aria-controls="customer-filters"', false);
});
