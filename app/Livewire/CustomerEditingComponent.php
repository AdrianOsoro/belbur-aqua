<?php

namespace App\Livewire;

use App\Models\Customer;
use App\Services\CustomerConnectionLifecycleService;
use Illuminate\Support\Facades\Auth;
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

    /**
     * More about who the customer is (optional). Keys match customers columns.
     *
     * @var array<string, string>
     */
    public array $details = ['kind' => 'PERSON', 'id_number' => '', 'kra_pin' => '', 'alt_phone' => '', 'email' => '', 'landlord_name' => '', 'landlord_phone' => ''];

    public bool $showDeactivateConfirmation = false;

    public ?int $deactivatingCustomerId = null;

    public ?string $actionError = null;

    public function createCustomer(): void
    {
        $this->resetForm();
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
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s()-]*$/'],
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

        $editing = $this->editingCustomerId !== null;
        // Saved by someone else since this form opened: saving it would put back what they changed (a corrected
        // phone was lost when a second admin saved only a new name).
        if ($editing && Customer::query()->whereKey($this->editingCustomerId)->first()?->updated_at?->toIso8601ZuluString('microsecond') !== $this->editingVersion) {
            $this->addError('name', 'Someone else changed this customer since you opened the form. Close it and open Edit details again to see their changes.');

            return;
        }
        // Someone already on file with the same name and phone: most likely the same person. Added again, they
        // got a second account, and payment search showed two of them with the same phone.
        if (! $editing && ! $this->confirmDuplicate && filled($validated['phone'])) {
            $digits = substr((string) preg_replace('/\D/', '', (string) $validated['phone']), -9);
            // Spaces inside the name ignored too: "Grace  Wanjiku" typed with two spaces got past the check.
            $twin = Customer::query()->whereRaw("LOWER(REGEXP_REPLACE(TRIM(name), '\\s+', ' ', 'g')) = ?", [mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($validated['name'])))])
                ->whereRaw("RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g'), 9) = ?", [$digits])->first(['customer_number']);
            if ($twin !== null) {
                $this->addError('confirmDuplicate', $twin->customer_number.' already has this name and phone. Open that customer instead, or tick "Add a new customer anyway".');

                return;
            }
        }
        $customer = app(CustomerConnectionLifecycleService::class)->saveCustomer($this->editingCustomerId, [
            'name' => trim($validated['name']),
            'phone' => filled($validated['phone']) ? trim($validated['phone']) : null,
            'status' => $validated['status'],
            'sms_opt_out' => $this->smsOptOut,
        ] + array_map(fn ($value) => filled($value) ? trim((string) $value) : null, $this->details), Auth::user(), $editing ? $this->editingVersion : null);

        $this->resetForm();
        $this->announceCustomerChange($customer, $editing ? 'Customer details saved.' : "{$customer->name} added as {$customer->customer_number}.");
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
        $this->resetValidation();
    }
}
