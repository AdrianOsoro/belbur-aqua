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

    public string $name = '';

    public string $phone = '';

    public string $status = 'ACTIVE';

    /** Customers can ask not to receive announcements; account texts still go out. */
    public bool $smsOptOut = false;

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
        $this->name = $customer->name;
        $this->phone = $customer->phone ?? '';
        $this->status = $customer->status;
        $this->smsOptOut = (bool) $customer->sms_opt_out;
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
        ], ['phone.regex' => 'Use digits only, for example 0712 345 678.']);

        $editing = $this->editingCustomerId !== null;
        $customer = app(CustomerConnectionLifecycleService::class)->saveCustomer($this->editingCustomerId, [
            'name' => trim($validated['name']),
            'phone' => filled($validated['phone']) ? trim($validated['phone']) : null,
            'status' => $validated['status'],
            'sms_opt_out' => $this->smsOptOut,
        ], Auth::user());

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
        $this->showForm = false;
        $this->editingCustomerId = null;
        $this->name = '';
        $this->phone = '';
        $this->status = 'ACTIVE';
        $this->smsOptOut = false;
        $this->resetValidation();
    }
}
