<?php

namespace App\Livewire;

use App\Models\Customer;
use App\Models\Meter;
use App\Services\CustomerConnectionLifecycleService;
use App\Sms\PhoneNumber;
use App\Support\BusinessDate;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Add / edit customer details in a flyout, and deactivate or reactivate a customer, for any Livewire
 * component that shows customers. All writes go through CustomerConnectionLifecycleService, which
 * checks the actor is an administrator and refuses to deactivate a customer whose water is still on.
 *
 * Subclasses override customerSaved() to react to a change.
 */
abstract class CustomerEditingComponent extends Component
{
    public bool $showForm = false;

    public ?int $editingCustomerId = null;

    /** When the customer being edited was last changed, as the form loaded it. */
    public ?string $editingVersion = null;

    public string $name = '';

    public string $phone = '';

    public string $status = 'ACTIVE';

    /** Customers can ask not to receive announcements; account texts still go out. */
    public bool $smsOptOut = false;

    /** Ticked to add a customer although one with the same name and phone exists. */
    public bool $confirmDuplicate = false;

    /** The only $details saved: a browser can send others (a customer number), which the form never offers. */
    private const DETAIL_FIELDS = ['kind', 'id_number', 'kra_pin', 'alt_phone', 'email', 'landlord_name', 'landlord_phone'];

    /**
     * More about who the customer is (optional). Keys match customers columns.
     *
     * @var array<string, string>
     */
    public array $details = ['kind' => 'PERSON', 'id_number' => '', 'kra_pin' => '', 'alt_phone' => '', 'email' => '', 'landlord_name' => '', 'landlord_phone' => ''];

    /**
     * A new customer's water connection, set up in the same form (optional). Staff looked for the zone on the
     * add-customer form and did not find it: it belongs to the connection, which was a second form after this one.
     * Keys match CustomerConnectionLifecycleService::createConnectionWithMeter().
     *
     * @var array{zone: string, address: string, connectedAt: string, meterNumber: string, initialReading: string}
     */
    public array $newConnection = ['zone' => '', 'address' => '', 'connectedAt' => '', 'meterNumber' => '', 'initialReading' => ''];

    public bool $showDeactivateConfirmation = false;

    public ?int $deactivatingCustomerId = null;

    public ?string $actionError = null;

    public function createCustomer(): void
    {
        $this->resetForm();
        $this->newConnection['connectedAt'] = BusinessDate::today()->toDateString();
        $this->showForm = true;
        $this->actionError = null;
    }

    public function editCustomer(int $customerId): void
    {
        $customer = Customer::findOrFail($customerId);
        $this->resetForm();
        $this->editingCustomerId = $customer->id;
        $this->editingVersion = $customer->updated_at?->toIso8601ZuluString('microsecond');
        $this->name = $customer->name;
        $this->phone = $customer->phone ?? '';
        $this->status = $customer->status;
        $this->smsOptOut = (bool) $customer->sms_opt_out;
        foreach (array_keys($this->details) as $field) {
            $this->details[$field] = (string) ($customer->{$field} ?? ($field === 'kind' ? 'PERSON' : ''));
        }
        $this->showForm = true;
        $this->actionError = null;
        $this->cancelDeactivateCustomer();
    }

    public function saveCustomer(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+\s(),;\/-]*$/'],
            'status' => ['required', Rule::in(['ACTIVE', 'INACTIVE'])],
            'details.kind' => ['required', Rule::in(['PERSON', 'BUSINESS', 'INSTITUTION'])],
            'details.id_number' => ['nullable', 'string', 'max:30'],
            'details.kra_pin' => ['nullable', 'string', 'max:20'],
            'details.alt_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s()-]*$/'],
            'details.email' => ['nullable', 'email', 'max:150'],
            'details.landlord_name' => ['nullable', 'string', 'max:150'],
            'details.landlord_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s()-]*$/'],
        ], ['phone.regex' => 'Use digits only, for example 0712 345 678.', 'details.alt_phone.regex' => 'Use digits only.', 'details.landlord_phone.regex' => 'Use digits only.'], [
            // The words staff see on the form, not the internal field names ("details.kra pin").
            'details.kind' => 'customer type', 'details.id_number' => 'ID number', 'details.kra_pin' => 'KRA PIN',
            'details.alt_phone' => 'other phone', 'details.email' => 'email', 'details.landlord_name' => 'landlord\'s name',
            'details.landlord_phone' => 'landlord\'s phone',
        ]);

        // Two numbers typed in Phone ("0728718748 0740383614"): the first is the phone, the second the second phone, and
        // texts go to both. Kept together, neither was a number the app could text, so the customer got none.
        $typed = PhoneNumber::list((string) ($validated['phone'] ?? ''));
        if (count($typed) > 1) {
            $second = PhoneNumber::kenyan($this->details['alt_phone'] ?? null);
            if (count($typed) > 2 || ($second !== null && $second !== $typed[1])) {
                $this->addError('phone', count($typed) > 2
                    ? 'Enter at most two numbers: one here and one in Second phone.'
                    : 'Second phone already has a number. Put one number here, or clear Second phone first.');

                return;
            }
            $validated['phone'] = $this->phone = '0'.substr($typed[0], 4);
            $this->details['alt_phone'] = '0'.substr($typed[1], 4);
        }

        $editing = $this->editingCustomerId !== null;
        $connection = $editing ? null : $this->validatedNewConnection();
        // Saved by someone else since this form opened: saving it would put back what they changed (a corrected
        // phone was lost when a second admin saved only a new name).
        if ($editing && Customer::query()->whereKey($this->editingCustomerId)->first()?->updated_at?->toIso8601ZuluString('microsecond') !== $this->editingVersion) {
            $this->addError('name', 'Someone else changed this customer since you opened the form. Close it and open Edit details again to see their changes.');

            return;
        }
        // Someone already on file with the same name and phone: most likely the same person. Added again, they
        // got a second account, and payment search showed two of them with the same phone.
        $attributes = [
            'name' => trim($validated['name']),
            // Kept as 0712345678 however it was typed: "+254 712 345 678" was shown as typed beside everyone's 07….
            'phone' => PhoneNumber::forStorage($validated['phone']),
            'status' => $validated['status'],
            'sms_opt_out' => $this->smsOptOut,
        ] + array_merge(array_map(fn ($value) => filled($value) ? trim((string) $value) : null, Arr::only($this->details, self::DETAIL_FIELDS)),
            ['alt_phone' => PhoneNumber::forStorage($this->details['alt_phone'] ?? null), 'landlord_phone' => PhoneNumber::forStorage($this->details['landlord_phone'] ?? null)]);
        $lifecycle = app(CustomerConnectionLifecycleService::class);
        // Customer and connection together or not at all: a meter number already in use must not leave a customer
        // behind without the connection the form showed as part of them.
        try {
            $customer = DB::transaction(function () use ($lifecycle, $attributes, $editing, $connection) {
                $customer = $lifecycle->saveCustomer($this->editingCustomerId, $attributes, Auth::user(), $editing ? $this->editingVersion : null, refuseTwin: ! $editing && ! $this->confirmDuplicate);
                if ($connection !== null) {
                    $lifecycle->createConnectionWithMeter($customer->id, $connection, Auth::user());
                }

                return $customer;
            });
        } catch (ValidationException $exception) {
            // The connection's checks name its own fields (connectedAt): show them under this form's fields.
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors[array_key_exists($field, $this->newConnection) ? 'newConnection.'.$field : $field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }

        $this->resetForm();
        $this->announceCustomerChange($customer, $editing ? 'Customer details saved.' : "{$customer->name} added as {$customer->customer_number}".($connection !== null ? ' with meter '.trim($connection['meterNumber']) : '').'.');
    }

    /**
     * The new customer's connection, or null when the form's connection section was left empty (added later on
     * the customer's page). A zone or directions without a meter number are refused: they belong to a connection.
     *
     * @return array{connectedAt: string, zone: string|null, address: string|null, meterNumber: string, initialReading: string}|null
     */
    private function validatedNewConnection(): ?array
    {
        $this->newConnection = array_map(fn ($value) => trim((string) $value), $this->newConnection);
        $started = $this->newConnection['meterNumber'] !== '' || $this->newConnection['zone'] !== '' || $this->newConnection['address'] !== '';
        if (! $started) {
            return null;
        }
        $this->validate([
            'newConnection.meterNumber' => ['required', 'string', 'max:50', Meter::installableRule()],
            'newConnection.zone' => ['nullable', 'string', 'max:100'],
            'newConnection.address' => ['nullable', 'string', 'max:255'],
            'newConnection.connectedAt' => ['required', 'date'],
            'newConnection.initialReading' => ['required', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/'],
        ], [
            'newConnection.meterNumber.required' => 'Add the meter number, or clear the zone and directions to set up the connection later.',
            'newConnection.initialReading.regex' => 'Enter the first meter reading as a plain number, for example 25.5.',
            'newConnection.meterNumber.unique' => 'This meter is already installed at another connection.',
        ], [
            'newConnection.meterNumber' => 'meter number', 'newConnection.zone' => 'zone', 'newConnection.address' => 'directions',
            'newConnection.connectedAt' => 'connection date', 'newConnection.initialReading' => 'first meter reading',
        ]);

        return [
            'connectedAt' => $this->newConnection['connectedAt'],
            'zone' => $this->newConnection['zone'] !== '' ? $this->newConnection['zone'] : null,
            'address' => $this->newConnection['address'] !== '' ? $this->newConnection['address'] : null,
            'meterNumber' => $this->newConnection['meterNumber'],
            'initialReading' => $this->newConnection['initialReading'],
        ];
    }

    public function cancelForm(): void
    {
        $this->resetForm();
    }

    public function requestDeactivateCustomer(int $customerId): void
    {
        $customer = Customer::query()->findOrFail($customerId);
        if ($customer->connections()->where('status', 'ACTIVE')->exists()) {
            $this->actionError = 'This customer still has an active water connection. Disconnect the active service before deactivating the customer account.';
            $this->dispatch('toast', message: $this->actionError, type: 'error');
            $this->cancelDeactivateCustomer();

            return;
        }

        $this->deactivatingCustomerId = $customer->id;
        $this->showDeactivateConfirmation = true;
        $this->actionError = null;
    }

    public function cancelDeactivateCustomer(): void
    {
        $this->showDeactivateConfirmation = false;
        $this->deactivatingCustomerId = null;
    }

    public function deactivateCustomer(): void
    {
        if (! $this->deactivatingCustomerId) {
            return;
        }

        try {
            $customer = app(CustomerConnectionLifecycleService::class)
                ->saveCustomer($this->deactivatingCustomerId, ['status' => 'INACTIVE'], Auth::user());
        } catch (ValidationException $exception) {
            $this->actionError = $exception->errors()['status'][0] ?? 'The customer could not be deactivated.';
            $this->cancelDeactivateCustomer();

            return;
        }

        $this->cancelDeactivateCustomer();
        $this->announceCustomerChange($customer, "{$customer->name} has been deactivated. All billing, payment and service history is kept.");
    }

    public function reactivateCustomer(int $customerId): void
    {
        $customer = app(CustomerConnectionLifecycleService::class)
            ->saveCustomer($customerId, ['status' => 'ACTIVE'], Auth::user());

        $this->announceCustomerChange($customer, "{$customer->name} has been reactivated.");
    }

    private function announceCustomerChange(Customer $customer, string $message): void
    {
        $this->actionError = null;
        $this->dispatch('toast', message: $message, type: 'success');
        $this->customerSaved($customer, $message);
    }

    /** Called after a customer is added, edited, deactivated or reactivated. */
    protected function customerSaved(Customer $customer, string $message): void {}

    protected function resetForm(): void
    {
        $this->confirmDuplicate = false;
        $this->showForm = false;
        $this->editingCustomerId = null;
        $this->name = '';
        $this->phone = '';
        $this->status = 'ACTIVE';
        $this->smsOptOut = false;
        $this->details = ['kind' => 'PERSON', 'id_number' => '', 'kra_pin' => '', 'alt_phone' => '', 'email' => '', 'landlord_name' => '', 'landlord_phone' => ''];
        $this->newConnection = ['zone' => '', 'address' => '', 'connectedAt' => '', 'meterNumber' => '', 'initialReading' => ''];
        $this->resetValidation();
    }
}
