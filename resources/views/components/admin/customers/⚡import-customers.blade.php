<?php

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityExecutionGate;
use App\Imports\Customers\CustomerIdentityImportSnapshot;
use App\Imports\Customers\CustomerIdentityLocalImport;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\CustomerIdentityApproval;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerIdentityPermit;
use App\Models\CustomerIdentityReconciliation;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

new class extends Component
{
    use WithFileUploads, WithPagination;

    #[Locked]
    public ?string $batchId = null;

    #[Locked]
    public ?string $identityPlanId = null;

    public string $proposedCustomerStatus = '';

    public string $expectedHash = '';

    public array $pilotItemIds = [];

    public string $expectedSelectionHash = '';

    #[Locked]
    public string $executionPurpose = 'PILOT';

    #[Locked]
    public ?string $pilotReconciliationId = null;

    public string $approvalReason = '';

    public bool $identityAcknowledged = false;

    public $upload;

    public string $categoryFilter = '';

    public function boot(): void
    {
        $this->administrator();
    }

    public function mount(): void
    {
        $batchId = request()->query('batch');
        $planId = request()->query('plan');
        if ($batchId !== null) {
            abort_unless(is_string($batchId) && Str::isUuid($batchId), 404);
            $this->batchId = (string) CustomerImportBatch::query()->findOrFail($batchId)->id;
        }
        if ($planId !== null) {
            abort_unless($this->batchId !== null && is_string($planId) && Str::isUuid($planId), 404);
            $plan = CustomerImportRun::query()->where('batch_id', $this->batchId)
                ->where('stage', 'IDENTITY')->findOrFail($planId);
            $this->identityPlanId = (string) $plan->id;
            $this->restoreSavedRemainderScope($plan);
        }
    }

    public function stage(CustomerImportPreview $preview): void
    {
        $actor = $this->administrator();
        $this->resetValidation();
        $this->validate(['upload' => ['required', 'file']]);

        try {
            // File format, size and preview policy remain authoritative in the service.
            $batch = $preview->stage($this->upload, $actor);
        } catch (ValidationException|AuthorizationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403], true)) {
                throw $exception;
            }

            Log::warning('Customer import preview could not be staged.', [
                'exception_class' => $exception::class,
            ]);
            $this->addError('upload', 'Unable to prepare this preview. Please try again or contact support.');

            return;
        }

        $this->batchId = (string) $batch->getKey();
        if ($this->upload instanceof TemporaryUploadedFile) {
            $this->upload->delete();
            // Livewire deletes the payload but leaves its original-filename metadata sidecar.
            FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($this->upload->getFilename().'.json'));
        }
        $this->reset('upload', 'identityPlanId', 'proposedCustomerStatus');
        $this->resetIdentityPilotScope();
        $this->categoryFilter = '';
        $this->resetPage();
        $this->resetPage('identityPage');
        $this->dispatch('customer-import-tab', tab: 'preview', batch: $this->batchId, plan: null);
    }

    public function selectExistingBatch(string $uuid): void
    {
        $this->administrator();
        abort_unless(Str::isUuid($uuid), 404);

        $batch = CustomerImportBatch::query()->findOrFail($uuid);

        $this->batchId = (string) $batch->getKey();
        $this->reset('identityPlanId', 'proposedCustomerStatus');
        $this->resetIdentityPilotScope();
        $this->categoryFilter = '';
        $this->resetPage();
        $this->resetPage('identityPage');
        $this->resetValidation();
        $this->dispatch('customer-import-tab', tab: 'preview', batch: $this->batchId, plan: null);
    }

    public function prepareIdentityPlan(CustomerIdentityPlanning $planning): void
    {
        $actor = $this->administrator();
        $this->resetValidation(['identity_plan', 'proposedCustomerStatus']);

        if ($this->batchId === null) {
            $this->addError('identity_plan', 'Select a saved preview batch before preparing an identity plan.');

            return;
        }

        abort_unless(Str::isUuid($this->batchId), 404);
        $batch = CustomerImportBatch::query()->findOrFail($this->batchId);
        $this->validate(['proposedCustomerStatus' => ['required', Rule::in(['ACTIVE', 'INACTIVE'])]]);

        try {
            $plan = $planning->prepare($batch, $actor, $this->proposedCustomerStatus);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (ValidationException) {
            $this->addError('identity_plan', 'This preview cannot be planned. Review its saved evidence or prepare a new preview.');

            return;
        } catch (\Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403], true)) {
                throw $exception;
            }

            Log::warning('Customer identity plan could not be prepared.', [
                'exception_class' => $exception::class,
            ]);
            $this->addError('identity_plan', 'Unable to prepare this identity plan. Please try again or contact support.');

            return;
        }

        $this->identityPlanId = (string) $plan->getKey();
        $this->resetIdentityPilotScope();
        $this->resetPage('identityPage');
        $this->dispatch('customer-import-tab', tab: 'plan', batch: $this->batchId, plan: $this->identityPlanId);
    }

    public function selectIdentityPlan(string $uuid): void
    {
        $this->administrator();
        abort_unless($this->batchId !== null && Str::isUuid($this->batchId) && Str::isUuid($uuid), 404);

        $plan = CustomerImportRun::query()->where('batch_id', $this->batchId)
            ->where('stage', 'IDENTITY')->findOrFail($uuid);

        $this->identityPlanId = (string) $plan->getKey();
        $this->resetIdentityPilotScope();
        $this->restoreSavedRemainderScope($plan);
        $this->resetPage('identityPage');
        $this->resetValidation('identity_plan');
        $this->dispatch('customer-import-tab', tab: 'plan', batch: $this->batchId, plan: $this->identityPlanId);
    }

    public function updatedPilotItemIds(): void
    {
        $this->administrator();
        $this->resetIdentityExecutionConfirmation();
        $this->resetValidation('pilotItemIds');
        abort_unless(app()->environment('local'), 403);

        $plan = $this->selectedIdentityExecutionPlan();
        try {
            if ($this->executionPurpose !== 'PILOT') {
                $this->pilotItemIds = [];
            } elseif (count($this->pilotItemIds) >= 5 && $this->pilotSelectionIds($plan) === null) {
                $this->addError('pilotItemIds', 'Select exactly five ready identities from this saved plan.');
            }
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $this->addError('pilotItemIds', 'Unable to review this selection. Reload the saved plan or contact support.');
        }
    }

    public function prepareRemainingIdentityPlan(CustomerIdentityPlanning $planning): void
    {
        $actor = $this->administrator();
        abort_unless(app()->environment('local'), 403);
        $plan = $this->selectedIdentityExecutionPlan();
        $this->resetValidation('identity_execution');

        try {
            $scope = $this->localIdentityReview($plan, $this->savedIdentityApproval($plan));
            if (! $scope['canPrepareRemainder']) {
                $this->addError('identity_execution', 'A passed five-customer safety check for this saved pilot is required before preparing the remaining plan.');

                return;
            }
            $batch = CustomerImportBatch::query()->findOrFail($plan->batch_id);
            $remaining = $planning->prepare($batch, $actor, $plan->proposed_customer_status);
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $this->addError('identity_execution', 'Unable to prepare the remaining plan. Review the saved pilot results, then try again or contact support.');

            return;
        }

        $this->resetIdentityPilotScope();
        $this->identityPlanId = (string) $remaining->id;
        $this->proposedCustomerStatus = $remaining->proposed_customer_status;
        $this->executionPurpose = 'REMAINDER';
        $this->pilotReconciliationId = (string) $scope['reconciliation']->id;
        $this->resetPage('identityPage');
        $this->dispatch('customer-import-tab', tab: 'plan', batch: $this->batchId, plan: $this->identityPlanId);
    }

    public function approveIdentityPlan(): void
    {
        $actor = $this->administrator();
        abort_unless($this->identityExecutionAvailable(), 403);
        $plan = $this->selectedIdentityExecutionPlan();
        $this->resetValidation('identity_execution');
        $this->validate([
            'expectedHash' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/', Rule::in([$plan->plan_hash])],
            'approvalReason' => ['required', 'string', 'max:1000'],
            'identityAcknowledged' => ['accepted'],
        ]);

        $scope = null;
        if (app()->environment('local')) {
            try {
                $scope = $this->localIdentityReview($plan, $this->savedIdentityApproval($plan));
            } catch (\Throwable $exception) {
                $this->reportIdentityExecutionFailure($exception);
                $this->addError('identity_execution', 'Unable to review this import scope. Reload the saved plan or contact support.');

                return;
            }
            if (! $scope['canApprove']) {
                if ($this->executionPurpose === 'PILOT' && $scope['itemIds'] === []) {
                    $this->addError('pilotItemIds', 'Select exactly five ready identities from this saved plan.');
                } else {
                    $this->addError('identity_execution', 'A new scoped approval is unavailable. Review the saved plan and safety checks.');
                }

                return;
            }
            $this->validate([
                'expectedSelectionHash' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/', Rule::in([$scope['selectionHash']])],
            ]);
        }

        try {
            if ($scope !== null && $scope['purpose'] === 'REMAINDER') {
                app(CustomerIdentityLocalImport::class)->approveRemainder($plan, $actor, $this->expectedHash, $this->expectedSelectionHash, $this->pilotReconciliationId, $this->approvalReason, $this->identityAcknowledged);
            } elseif ($scope !== null) {
                app(CustomerIdentityLocalImport::class)->approvePilot($plan, $actor, $this->expectedHash, $this->expectedSelectionHash, $scope['itemIds'], $this->approvalReason, $this->identityAcknowledged);
            } else {
                app(CustomerIdentityExecution::class)->approve($plan, $actor, $this->expectedHash, $this->approvalReason, $this->identityAcknowledged);
            }
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $this->addError('identity_execution', 'Unable to complete this identity action. Review the saved plan and approval, then try again or contact support.');

            return;
        }

        $this->resetIdentityExecutionConfirmation();
    }

    public function executeIdentityChunk(): void
    {
        $actor = $this->administrator();
        abort_unless($this->identityExecutionAvailable(), 403);
        $plan = $this->selectedIdentityExecutionPlan();
        $this->resetValidation('identity_execution');

        try {
            $approval = $this->currentIdentityApproval($plan);
            if ($approval === null) {
                $this->addError('identity_execution', 'This saved plan has no current matching approval. Review and approve this exact plan before executing a chunk.');

                return;
            }

            if (app()->environment('local')) {
                $scope = $this->localIdentityReview($plan, $approval);
                if (! $scope['canExecute']) {
                    $this->resetIdentityExecutionConfirmation();
                    $this->addError('identity_execution', 'Import is paused or has no pending identities under a current scoped approval. Review the saved safety checks.');

                    return;
                }
                $permit = $scope['permit'];
                $result = app(CustomerIdentityLocalImport::class)->execute($permit, $actor, $permit->purpose === 'PILOT' ? 5 : 25);
                $this->showFailedIdentityCheck($result);
            } else {
                // Preserve the original explicitly enabled testing API and its bounded chunks.
                app(CustomerIdentityExecution::class)->execute($approval, $actor, 25);
            }
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            if (app()->environment('local')) {
                $this->resetIdentityExecutionConfirmation();
            }
            $this->addError('identity_execution', 'Unable to complete this identity action. Review the saved plan and approval, then try again or contact support.');
        }
    }

    public function reconcileIdentityImport(): void
    {
        $actor = $this->administrator();
        abort_unless(app()->environment('local') && $this->identityExecutionAvailable(), 403);
        $plan = $this->selectedIdentityExecutionPlan();
        $this->resetValidation('identity_execution');

        try {
            $approval = $this->savedIdentityApproval($plan);
            $permit = $approval === null ? null : $this->identityPermitForApproval($approval);
            if ($permit === null) {
                $this->addError('identity_execution', 'This plan has no saved scoped approval to check.');

                return;
            }
            $this->showFailedIdentityCheck(app(CustomerIdentityLocalImport::class)->reconcile($permit, $actor));
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $this->addError('identity_execution', 'Unable to refresh the safety check. Review the saved results or contact support.');
        }
    }

    public function updatedCategoryFilter(): void
    {
        $this->administrator();
        $this->resetPage();
        $this->resetValidation('categoryFilter');

        if (! in_array($this->categoryFilter, ['', ...CustomerImportPreview::CATEGORIES], true)) {
            $this->categoryFilter = '';
            $this->addError('categoryFilter', 'Choose one of the available preview categories.');
        }
    }

    public function downloadTemplate(): StreamedResponse
    {
        $this->administrator();

        return response()->streamDownload(static function (): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, [
                'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address',
                'ConnectionDate', 'OpeningReading', 'OpeningArrears', 'Status',
                'DisconnectedDate', 'DisconnectedReason', 'ReconnectedDate',
                'DisconnectedBy', 'DisconnectedNote',
            ], ',', '"', '');
            fclose($output);
        }, 'customer-import-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function with(): array
    {
        $this->administrator();

        $batch = null;
        if ($this->batchId !== null) {
            abort_unless(Str::isUuid($this->batchId), 404);
            $batch = CustomerImportBatch::query()->findOrFail($this->batchId);
        }

        $identityPlan = null;
        if ($this->identityPlanId !== null) {
            abort_unless($batch !== null && Str::isUuid($this->identityPlanId), 404);
            $identityPlan = CustomerImportRun::query()->where('batch_id', $batch->id)
                ->where('stage', 'IDENTITY')->findOrFail($this->identityPlanId);
        }

        $filter = in_array($this->categoryFilter, CustomerImportPreview::CATEGORIES, true)
            ? $this->categoryFilter : '';
        $maxFileKb = config('customer-imports.max_file_kb', 5120);

        return [
            ...$this->identityExecutionReview($identityPlan),
            'batch' => $batch,
            'rows' => $batch?->rows()
                ->when($filter !== '', fn ($query) => $query->where('category', $filter))
                ->orderBy('source_row')->orderBy('id')->paginate(25),
            // All active administrators may review batch metadata, regardless of creator.
            'recentBatches' => CustomerImportBatch::query()
                ->select(['id', 'created_by', 'source_name', 'source_type', 'status', 'created_at'])
                ->latest()->orderByDesc('id')->limit(10)->get(),
            'identityPlan' => $identityPlan,
            'identityItems' => $identityPlan?->items()->orderBy('source_row')->orderBy('id')
                ->paginate(25, ['*'], 'identityPage'),
            'recentPlans' => $batch === null ? collect() : CustomerImportRun::query()
                ->where('batch_id', $batch->id)->where('stage', 'IDENTITY')
                ->select(['id', 'batch_id', 'created_by', 'status', 'policy_version', 'plan_hash', 'proposed_customer_status', 'created_at'])
                ->latest()->orderByDesc('id')->limit(10)->get(),
            'identityPolicyVersion' => CustomerIdentityPlanning::POLICY_VERSION,
            'categories' => CustomerImportPreview::CATEGORIES,
            'policyVersion' => CustomerImportPreview::POLICY_VERSION,
            'maxUploadMiB' => (is_int($maxFileKb) && $maxFileKb > 0 ? $maxFileKb : 5120) / 1024,
        ];
    }

    private function identityExecutionAvailable(): bool
    {
        return app()->environment('local', 'testing')
            && class_exists(CustomerIdentityExecutionGate::class) && CustomerIdentityExecutionGate::available();
    }

    private function selectedIdentityExecutionPlan(): CustomerImportRun
    {
        abort_unless($this->batchId !== null && Str::isUuid($this->batchId)
            && $this->identityPlanId !== null && Str::isUuid($this->identityPlanId), 404);

        return CustomerImportRun::query()->where('batch_id', $this->batchId)
            ->where('stage', 'IDENTITY')->findOrFail($this->identityPlanId);
    }

    private function currentIdentityApproval(CustomerImportRun $plan): ?CustomerIdentityApproval
    {
        // Approval identity is never browser state. Re-resolve it for this exact saved plan/hash.
        return CustomerIdentityApproval::query()->where('run_id', $plan->id)->where('plan_hash', $plan->plan_hash)
            ->where('acknowledged', true)
            ->where('approved_at', '<=', now()->format('Y-m-d H:i:sP'))
            ->where('expires_at', '>', now()->format('Y-m-d H:i:sP'))
            ->orderByDesc('approved_at')->orderByDesc('id')->first();
    }

    private function savedIdentityApproval(CustomerImportRun $plan): ?CustomerIdentityApproval
    {
        return CustomerIdentityApproval::query()->useWritePdo()
            ->where('run_id', $plan->id)->where('plan_hash', $plan->plan_hash)->where('acknowledged', true)
            ->orderByDesc('approved_at')->orderByDesc('id')->first();
    }

    private function identityPermitForApproval(CustomerIdentityApproval $approval): ?CustomerIdentityPermit
    {
        // Only the saved approval establishes a local permit, never a browser-provided permit ID.
        return CustomerIdentityPermit::query()->useWritePdo()->where('approval_id', $approval->id)
            ->select(['id', 'approval_id', 'purpose', 'item_ids', 'selection_hash', 'baseline_hash', 'pilot_reconciliation_id', 'approved_by', 'approved_at', 'expires_at'])
            ->first();
    }

    private function latestIdentityReconciliation(CustomerIdentityPermit $permit): ?CustomerIdentityReconciliation
    {
        return CustomerIdentityReconciliation::query()->useWritePdo()->where('permit_id', $permit->id)
            ->orderByDesc('recorded_at')->orderByDesc('id')->first();
    }

    /** @return list<int>|null */
    private function pilotSelectionIds(CustomerImportRun $plan): ?array
    {
        if (count($this->pilotItemIds) !== 5 || ! array_is_list($this->pilotItemIds)) {
            return null;
        }
        $ids = [];
        foreach ($this->pilotItemIds as $id) {
            if ((! is_int($id) && ! is_string($id)) || (string) (int) $id !== (string) $id || (int) $id < 1) {
                return null;
            }
            $ids[] = (int) $id;
        }
        if (count(array_unique($ids)) !== 5
            || $plan->items()->whereIn('id', $ids)->where('identity_readiness', 'READY')->count() !== 5) {
            return null;
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private function sourceIdentityImportPaused(CustomerImportRun $plan): bool
    {
        return CustomerIdentityReconciliation::query()->useWritePdo()
            ->join('customer_identity_permits as permit', 'permit.id', '=', 'customer_identity_reconciliations.permit_id')
            ->join('customer_identity_approvals as approval', 'approval.id', '=', 'permit.approval_id')
            ->join('customer_import_runs as run', 'run.id', '=', 'approval.run_id')
            ->where('run.source_system', $plan->source_system)->where('run.source_checksum', $plan->source_checksum)
            ->where('customer_identity_reconciliations.status', 'FAILED')->exists();
    }

    private function identityPilotPassed(CustomerImportRun $plan, CustomerIdentityPermit $permit, ?CustomerIdentityReconciliation $receipt): bool
    {
        if ($permit->purpose !== 'PILOT' || count($permit->item_ids) !== 5 || $receipt?->status !== 'PASSED'
            || $receipt->permit_id !== $permit->id
            || ! hash_equals($receipt->report_hash, CustomerIdentityImportSnapshot::hash($receipt->report))) {
            return false;
        }
        $counts = $receipt->report['counts'] ?? [];
        foreach (['selected_total' => 5, 'created' => 5, 'held' => 5, 'identical_retry' => 0, 'pending' => 0,
            'conflict' => 0, 'skipped' => 0, 'customer_mismatches' => 0, 'unexpected_domain_tables' => 0,
            'unexpected_existing_customers' => 0] as $key => $expected) {
            if (($counts[$key] ?? null) !== $expected) {
                return false;
            }
        }

        return ($receipt->report['hashes']['baseline'] ?? null) === $permit->baseline_hash
            && ($receipt->report['hashes']['selection'] ?? null) === $permit->selection_hash
            && ($receipt->report['hashes']['source'] ?? null) === $plan->source_checksum;
    }

    private function restoreSavedRemainderScope(CustomerImportRun $plan): void
    {
        if (! app()->environment('local') || (int) ($plan->summary['review_required'] ?? 0) === 0) {
            return;
        }

        // A saved plan with reviewed identities cannot become a fresh pilot merely
        // because the administrator returned to this page. Never trust a browser receipt.
        $this->executionPurpose = 'REMAINDER';
        $approval = $this->savedIdentityApproval($plan);
        $permit = $approval === null ? null : $this->identityPermitForApproval($approval);
        if ($permit !== null) {
            $this->pilotReconciliationId = $permit->purpose === 'REMAINDER' ? $permit->pilot_reconciliation_id : null;

            return;
        }

        $candidates = CustomerIdentityReconciliation::query()->useWritePdo()
            ->join('customer_identity_permits as permit', 'permit.id', '=', 'customer_identity_reconciliations.permit_id')
            ->join('customer_identity_approvals as approval', 'approval.id', '=', 'permit.approval_id')
            ->join('customer_import_runs as pilot', 'pilot.id', '=', 'approval.run_id')
            ->where('customer_identity_reconciliations.status', 'PASSED')
            ->where('pilot.batch_id', $plan->batch_id)->where('pilot.stage', 'IDENTITY')
            ->where('pilot.source_system', $plan->source_system)->where('pilot.source_checksum', $plan->source_checksum)
            ->where('pilot.proposed_customer_status', $plan->proposed_customer_status)
            ->where('pilot.id', '!=', $plan->id)
            ->where('pilot.created_at', '<=', $plan->created_at)
            ->orderByDesc('customer_identity_reconciliations.recorded_at')
            ->limit(10)
            ->get(['customer_identity_reconciliations.id', 'pilot.id as pilot_run_id']);

        foreach ($candidates as $candidate) {
            $receipt = CustomerIdentityReconciliation::query()->useWritePdo()->find($candidate->id);
            $pilotPermit = $receipt === null ? null : CustomerIdentityPermit::query()->useWritePdo()->find($receipt->permit_id);
            $pilotPlan = CustomerImportRun::query()->find($candidate->pilot_run_id);
            if ($pilotPermit !== null && $pilotPlan !== null && $this->identityPilotPassed($pilotPlan, $pilotPermit, $receipt)
                && $this->latestIdentityReconciliation($pilotPermit)?->id === $receipt->id) {
                $this->pilotReconciliationId = (string) $receipt->id;

                return;
            }
        }
    }

    private function remainderPilotReceipt(CustomerImportRun $plan): ?CustomerIdentityReconciliation
    {
        if ($this->pilotReconciliationId === null || ! Str::isUuid($this->pilotReconciliationId)) {
            return null;
        }
        $receipt = CustomerIdentityReconciliation::query()->useWritePdo()->find($this->pilotReconciliationId);
        $permit = $receipt === null ? null : CustomerIdentityPermit::query()->useWritePdo()->find($receipt->permit_id);
        $approval = $permit === null ? null : CustomerIdentityApproval::query()->useWritePdo()->find($permit->approval_id);
        $pilot = $approval === null ? null : CustomerImportRun::query()->whereKey($approval->run_id)
            ->where('batch_id', $plan->batch_id)->where('stage', 'IDENTITY')
            ->where('plan_hash', $approval->plan_hash)->where('source_system', $plan->source_system)
            ->where('source_checksum', $plan->source_checksum)->where('proposed_customer_status', $plan->proposed_customer_status)->first();
        if ($pilot === null || $pilot->id === $plan->id || $this->latestIdentityReconciliation($permit)?->id !== $receipt->id
            || ! $this->identityPilotPassed($pilot, $permit, $receipt)) {
            return null;
        }

        return $receipt;
    }

    /** Saved receipts and bounded/count queries only; fresh baseline verification belongs to explicit actions. */
    private function localIdentityReview(CustomerImportRun $plan, ?CustomerIdentityApproval $approval): array
    {
        $available = Schema::hasTable('customer_identity_permits') && Schema::hasTable('customer_identity_reconciliations');
        $permit = $available && $approval !== null ? $this->identityPermitForApproval($approval) : null;
        $receipt = $permit === null ? null : $this->latestIdentityReconciliation($permit);
        $purpose = $permit?->purpose ?? $this->executionPurpose;
        $pilotReceipt = $available && $permit === null && $purpose === 'REMAINDER' ? $this->remainderPilotReceipt($plan) : null;
        $ids = $permit?->item_ids ?? ($purpose === 'REMAINDER'
            ? $plan->items()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all()
            : ($this->pilotSelectionIds($plan) ?? []));
        $selectionHash = $permit?->selection_hash;
        if ($permit === null && $ids !== [] && ($purpose === 'PILOT' || $pilotReceipt !== null)) {
            $selectionHash = app(CustomerIdentityLocalImport::class)->selectionHash($plan, $ids, $purpose, $pilotReceipt?->id);
        }
        $counts = ['total' => count($ids), 'created' => 0, 'identical_retry' => 0, 'conflict' => 0, 'skipped' => 0, 'pending' => count($ids)];
        $unrecognizedOutcome = false;
        if ($permit !== null) {
            foreach (CustomerIdentityOutcome::query()->useWritePdo()->where('approval_id', $permit->approval_id)->whereIn('run_item_id', $ids)
                ->selectRaw('outcome, count(*) AS count')->groupBy('outcome')->toBase()->get() as $row) {
                $key = strtolower($row->outcome);
                if (in_array($key, ['created', 'identical_retry', 'conflict', 'skipped'], true)) {
                    $counts[$key] = (int) $row->count;
                    $counts['pending'] -= (int) $row->count;
                } else {
                    $unrecognizedOutcome = true;
                }
            }
        }
        $paused = ! $available || $unrecognizedOutcome || $this->sourceIdentityImportPaused($plan)
            || $counts['conflict'] > 0 || $counts['skipped'] > 0 || $counts['pending'] < 0;
        $sourceTotal = $plan->items()->count();
        $active = $approval !== null && $permit !== null && $approval->approved_at->lte(now()) && $approval->expires_at->gt(now())
            && $permit->approved_at->lte(now()) && $permit->expires_at->gt(now());

        return [
            'available' => $available, 'purpose' => $purpose, 'permit' => $permit, 'reconciliation' => $receipt,
            'itemIds' => $ids, 'selectionHash' => $selectionHash, 'counts' => $counts,
            'selectedCount' => $permit !== null || $purpose === 'REMAINDER' ? count($ids) : count($this->pilotItemIds),
            'sourceTotal' => $sourceTotal, 'outsideScope' => max(0, $sourceTotal - count($ids)), 'paused' => $paused,
            'canApprove' => $available && ! $paused && $approval === null && $selectionHash !== null,
            'canExecute' => $active && ! $paused && $counts['pending'] > 0,
            'canPrepareRemainder' => ! $paused && $permit !== null && $this->identityPilotPassed($plan, $permit, $receipt),
        ];
    }

    private function resetIdentityExecutionConfirmation(): void
    {
        $this->reset('expectedHash', 'expectedSelectionHash', 'approvalReason', 'identityAcknowledged');
        $this->resetValidation(['identity_execution', 'expectedHash', 'expectedSelectionHash', 'approvalReason', 'identityAcknowledged']);
        $this->resetPage('identityOutcomePage');
    }

    private function resetIdentityPilotScope(): void
    {
        $this->reset('pilotItemIds', 'executionPurpose', 'pilotReconciliationId');
        $this->resetValidation('pilotItemIds');
        $this->resetIdentityExecutionConfirmation();
    }

    private function showFailedIdentityCheck(CustomerIdentityReconciliation $result): void
    {
        if ($result->status === 'FAILED') {
            $this->resetIdentityExecutionConfirmation();
            $this->addError('identity_execution', 'Import paused because the safety check failed. Review the saved results before continuing.');
        }
    }

    private function reportIdentityExecutionFailure(\Throwable $exception): void
    {
        if ($exception instanceof AuthorizationException
            || ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403], true))) {
            throw $exception;
        }

        if (! $exception instanceof ValidationException) {
            Log::warning('Customer identity execution could not be completed.', ['exception_class' => $exception::class]);
        }
    }

    private function identityExecutionReview(?CustomerImportRun $plan): array
    {
        $review = [
            'identityExecutionAvailable' => $this->identityExecutionAvailable(),
            'identityApproval' => null,
            'identityExecutionSummary' => null,
            'identityOutcomes' => null,
            'identityExecutionReviewUnavailable' => false,
            'identityLocalWorkspace' => app()->environment('local'),
            'identityLocalReview' => null,
        ];
        if ($plan === null) {
            return $review;
        }

        // Keep A.1 review usable while the separate execution backend is not installed.
        if (! class_exists(CustomerIdentityExecution::class) || ! class_exists(CustomerIdentityApproval::class)
            || ! class_exists(CustomerIdentityOutcome::class)) {
            $review['identityExecutionReviewUnavailable'] = true;

            return $review;
        }

        try {
            // Read-only evidence is deliberately independent of the execution gate.
            $outcomes = CustomerIdentityOutcome::query()->where('run_id', $plan->id);
            if ($review['identityLocalWorkspace']) {
                $review['identityApproval'] = $this->savedIdentityApproval($plan);
                $scope = $this->localIdentityReview($plan, $review['identityApproval']);
                $review['identityLocalReview'] = $scope;
                $review['identityExecutionSummary'] = $scope['counts'];
                $review['identityExecutionReviewUnavailable'] = ! $scope['available'];
                if ($scope['permit'] === null) {
                    $outcomes->whereRaw('1 = 0');
                } else {
                    $outcomes->where('approval_id', $scope['permit']->approval_id)->whereIn('run_item_id', $scope['itemIds']);
                }
            } else {
                $review['identityExecutionSummary'] = app(CustomerIdentityExecution::class)->summary($plan);
                $review['identityApproval'] = $this->currentIdentityApproval($plan);
            }
            $review['identityOutcomes'] = $outcomes->orderBy('run_item_id')->orderBy('id')->paginate(25, ['*'], 'identityOutcomePage');
        } catch (\Throwable $exception) {
            $this->reportIdentityExecutionFailure($exception);
            $review['identityExecutionReviewUnavailable'] = true;
        }

        return $review;
    }

    private function administrator(): User
    {
        return CustomerImportPreview::assertAdministrator(Auth::user()?->fresh());
    }
};
?>

@php
    $requestedTab = request()->query('tab');
    $initialTab = is_string($requestedTab) && in_array($requestedTab, [
        'batches', 'preview', 'plan', 'approval',
    ], true) && ($requestedTab === 'batches' || $batch !== null)
        && ($requestedTab !== 'approval' || $identityPlan !== null)
            ? $requestedTab : ($identityPlan ? 'plan' : ($batch ? 'preview' : 'batches'));
@endphp
<div
    class="space-y-6"
    x-data="{
        activeTab: @js($initialTab),
        batchId: @js($batch?->id),
        planId: @js($identityPlan?->id),
        selectTab(tab) {
            this.activeTab = tab;
            const url = new URL(window.location.href);
            for (const [key, value] of Object.entries({ batch: this.batchId, plan: this.planId, tab })) {
                if (value) url.searchParams.set(key, value);
                else url.searchParams.delete(key);
            }
            window.history.replaceState(window.history.state, '', url);
        },
    }"
    x-on:customer-import-tab.window="batchId = $event.detail.batch; planId = $event.detail.plan; selectTab($event.detail.tab)"
>
    @php
        $categoryLabels = [
            'READY' => 'Ready — preview only',
            'DEFERRED' => 'Deferred — verification required',
            'CONFLICT' => 'Conflict — review required',
            'IDENTICAL_RETRY' => 'Identical retry — previous identical preview',
        ];
        $categoryColors = ['READY' => 'green', 'DEFERRED' => 'amber', 'CONFLICT' => 'red', 'IDENTICAL_RETRY' => 'zinc'];
        $identityLabels = ['READY' => 'Ready — data-eligible candidate', 'REVIEW_REQUIRED' => 'Review required', 'BLOCKED' => 'Blocked'];
        $identityColors = ['READY' => 'green', 'REVIEW_REQUIRED' => 'amber', 'BLOCKED' => 'red'];
        $executionCountLabels = ['total' => 'Total plan items', 'created' => 'Created — held identities', 'identical_retry' => 'Identical retry', 'conflict' => 'Conflict', 'skipped' => 'Skipped', 'pending' => 'Pending'];
        $executionOutcomeLabels = ['CREATED' => 'Created — migration hold retained', 'IDENTICAL_RETRY' => 'Identical retry — no duplicate identity', 'CONFLICT' => 'Conflict — review required', 'SKIPPED' => 'Skipped — not applied'];
        $executionCodeLabels = [
            'CREATED' => 'A customer identity was created with its migration hold retained.',
            'IDENTICAL_RETRY' => 'An identical saved identity was already applied; no duplicate was created.',
            'CONFLICT' => 'The live identity check found a conflict. Review is required.',
            'BINDING_CONFLICT' => 'The identity binding requires review. No replacement identity was created.',
            'SKIPPED' => 'This identity was skipped. No service or financial records were applied.',
            'IDENTITY_NOT_READY' => 'This identity was skipped. Its saved classification requires a new reviewed plan.',
            'ALREADY_IMPORTED' => 'An identical bound identity already exists. No duplicate or customer update was made.',
            'EXISTING_CUSTOMER_ID' => 'An unbound existing customer has this legacy ID. No customer was adopted or overwritten.',
            'POSSIBLE_CUSTOMER_MATCH' => 'A possible name and phone match needs manual review. No customers were merged.',
            'DRIFT_REVIEW' => 'The bound customer changed after import. No identity or hold was restored.',
        ];
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">Import customers</flux:heading>
            <flux:text class="mt-2">Upload a customer file, review the preview and prepare an identity-only import plan.</flux:text>
        </div>
        <flux:button :href="route('admin.customers.index')" wire:navigate>Manage customers</flux:button>
    </div>

    <section aria-labelledby="import-safety-notice" class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-5 text-amber-950 dark:bg-amber-950 dark:text-amber-100">
        <h2 id="import-safety-notice" class="font-semibold">Identity-only customer import</h2>
        <p class="text-sm">Only customer identities can be imported. Service and financial records are excluded. Imported customers remain on migration hold with billing locked; holds cannot be released here.</p>
        @if ($identityExecutionAvailable)
            <p role="status" class="text-sm font-medium">Customer identity import is enabled for this environment. A saved plan still requires approval.</p>
        @else
            <p role="status" class="text-sm font-medium">Customer import is not enabled for this environment.</p>
        @endif
        @error('identity_execution')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
    </section>

    <nav class="sticky top-3 z-20 rounded-xl border bg-white/95 p-2 shadow-sm backdrop-blur dark:bg-zinc-900/95" aria-label="Customer import workspace">
        <div class="grid grid-cols-2 gap-2 lg:grid-cols-4" role="tablist" aria-label="Import workspace sections">
            @foreach ([
                'batches' => ['Batches', 'Upload files and choose a saved batch'],
                'preview' => ['Source preview', 'Review validation and source evidence'],
                'plan' => ['Identity plan', 'Review readiness and immutable scope'],
                'approval' => ['Approval & progress', 'Review authorization and results'],
            ] as $tabKey => [$tabLabel, $tabDescription])
                <button
                    type="button"
                    role="tab"
                    id="customer-import-tab-{{ $tabKey }}"
                    aria-controls="customer-import-panel-{{ $tabKey }}"
                    @disabled(($tabKey !== 'batches' && ! $batch) || ($tabKey === 'approval' && ! $identityPlan))
                    x-on:click="selectTab('{{ $tabKey }}')"
                    x-on:keydown.right.prevent="$el.nextElementSibling?.focus()"
                    x-on:keydown.left.prevent="$el.previousElementSibling?.focus()"
                    x-bind:aria-selected="activeTab === '{{ $tabKey }}'"
                    x-bind:tabindex="activeTab === '{{ $tabKey }}' ? 0 : -1"
                    x-bind:class="activeTab === '{{ $tabKey }}' ? 'border-blue-600 bg-blue-50 text-blue-900 dark:bg-blue-950 dark:text-blue-100' : 'border-transparent hover:bg-zinc-50 dark:hover:bg-zinc-800'"
                    class="rounded-lg border px-3 py-2 text-left transition disabled:cursor-not-allowed disabled:opacity-50"
                >
                    <span class="block font-semibold">{{ $tabLabel }}</span>
                    <span class="mt-1 hidden text-xs text-zinc-500 sm:block">{{ $tabDescription }}</span>
                </button>
            @endforeach
        </div>
    </nav>

    @if ($batch || $identityPlan)
        <section class="rounded-xl border bg-zinc-50 p-4 text-sm dark:bg-zinc-900" aria-label="Current import context">
            <div class="flex flex-wrap gap-x-8 gap-y-2">
                @if ($batch)
                    <p><span class="font-medium">Batch:</span> {{ number_format((int) ($batch->summary['total'] ?? 0)) }} source rows · {{ $batch->status }}</p>
                @endif
                @if ($identityPlan)
                    <p><span class="font-medium">Plan:</span> {{ $identityPlan->proposed_customer_status }} · {{ number_format((int) ($identityPlan->summary['ready'] ?? 0)) }} ready · {{ number_format((int) ($identityPlan->summary['review_required'] ?? 0)) }} review required</p>
                @endif
                <p><span class="font-medium">Execution:</span> {{ $identityExecutionAvailable ? 'Enabled with scoped authorization' : 'Locked' }}</p>
            </div>
        </section>
    @endif

    <div id="customer-import-panel-batches" aria-labelledby="customer-import-tab-batches" x-show="activeTab === 'batches'" role="tabpanel" class="space-y-6">
    <form wire:submit="stage" x-data="{ uploading: false }"
        x-on:livewire-upload-start="uploading = true"
        x-on:livewire-upload-finish="uploading = false"
        x-on:livewire-upload-error="uploading = false"
        x-on:livewire-upload-cancel="uploading = false"
        class="space-y-4 rounded-xl border p-5">
        <flux:heading size="lg">Prepare a preview</flux:heading>
        <flux:text>Choose a frozen .xlsx workbook (Customers worksheet) or a .csv customer export. Maximum upload: {{ $maxUploadMiB }} MiB. File and row limits apply.</flux:text>
        <p class="text-sm text-zinc-500">Previewing does not import customers.</p>
        <p class="text-sm text-zinc-500">Source files contain personal data. Share them only with authorized administrators.</p>
        <p class="text-sm text-zinc-500">Source readings and arrears are unverified, not approved meter baselines or opening balances.</p>
        <flux:input type="file" wire:model="upload" accept=".xlsx,.csv" label="Customer workbook or CSV" wire:loading.attr="disabled" />
        <div class="flex flex-wrap gap-3">
            <flux:button type="submit" variant="primary" x-bind:disabled="uploading" wire:loading.attr="disabled">Prepare preview</flux:button>
            <flux:button type="button" wire:click="downloadTemplate" wire:loading.attr="disabled">Download blank CSV template</flux:button>
        </div>
        <p x-cloak x-show="uploading" role="status" aria-live="polite" class="text-sm">Uploading file. Please wait before preparing the preview.</p>
        <p wire:loading wire:target="stage,selectExistingBatch" role="status" aria-live="polite" class="text-sm">Preparing or loading preview. No operational or financial import will run.</p>
    </form>

    <section aria-labelledby="recent-import-batches" class="space-y-4 rounded-xl border p-5">
        <div>
            <flux:heading id="recent-import-batches" size="lg">Recent preview batches</flux:heading>
            <flux:text class="mt-1">The latest 10 batches, visible to all active administrators. Selecting one only loads its saved preview.</flux:text>
        </div>
        <ul class="divide-y">
            @forelse ($recentBatches as $recent)
                <li wire:key="recent-import-{{ $recent->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div class="min-w-0 space-y-1">
                        <p class="break-all font-medium">{{ $recent->source_name }}</p>
                        <p class="text-sm text-zinc-500">{{ $recent->status }} · {{ $recent->source_type }} · Administrator #{{ $recent->created_by }} · {{ $recent->created_at?->format('j M Y H:i:s T') ?? '—' }}</p>
                    </div>
                    <flux:button type="button" size="sm" wire:click="selectExistingBatch('{{ $recent->id }}')" wire:loading.attr="disabled" aria-pressed="{{ $batchId === (string) $recent->id ? 'true' : 'false' }}">Review preview</flux:button>
                </li>
            @empty
                <li class="py-3 text-sm text-zinc-500">No preview batches yet.</li>
            @endforelse
        </ul>
    </section>
    </div>

    @if ($batch)
        <div id="customer-import-panel-preview" aria-labelledby="customer-import-tab-preview" x-cloak x-show="activeTab === 'preview'" role="tabpanel" class="space-y-6">
        <section aria-labelledby="selected-import-batch" class="space-y-5 rounded-xl border p-5">
            <div>
                <flux:heading id="selected-import-batch" size="lg">Saved preview</flux:heading>
                <flux:text class="mt-1">This saved preview is unchanged. Upload a new file to create another batch.</flux:text>
            </div>
            @if ($batch->status === 'FAILED')
                <div role="alert" class="space-y-1 rounded-lg border border-red-300 p-4 text-red-700 dark:text-red-300">
                    <p class="font-medium">Preview failed. No operational or financial records were imported.</p>
                    <p>Check the upload format and prepare a new preview. Error code: {{ $batch->error_code ?? 'PREVIEW_FAILED' }}.</p>
                </div>
            @endif
            <dl class="grid gap-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium">Source filename</dt><dd class="break-all">{{ $batch->source_name }}</dd></div>
                <div><dt class="font-medium">Source type / preview status</dt><dd>{{ $batch->source_type }} / {{ $batch->status }}</dd></div>
                <div><dt class="font-medium">Created by / timestamp</dt><dd>Administrator #{{ $batch->created_by }} · {{ $batch->created_at?->format('j M Y H:i:s T') ?? '—' }}</dd></div>
            </dl>
            <details class="rounded-lg border p-3">
                <summary class="cursor-pointer font-medium">Technical details</summary>
                <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="font-medium">Batch UUID</dt><dd class="break-all font-mono">{{ $batch->id }}</dd></div>
                    <div><dt class="font-medium">Source checksum (SHA-256)</dt><dd class="break-all font-mono">{{ $batch->source_checksum }}</dd></div>
                    <div><dt class="font-medium">Preview policy version</dt><dd>{{ $batch->policy_version }} · Current policy: {{ $policyVersion }}</dd></div>
                </dl>
            </details>
            <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <div class="rounded-lg border p-3"><dt class="text-sm">Total source rows</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($batch->summary['total'] ?? 0) }}</dd></div>
                @foreach ($categories as $category)
                    <div class="rounded-lg border p-3"><dt class="text-sm">{{ $categoryLabels[$category] }}</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($batch->summary[strtolower($category)] ?? 0) }}</dd></div>
                @endforeach
            </dl>
        </section>

        <section aria-labelledby="import-preview-rows" class="overflow-hidden rounded-xl border">
            <div class="space-y-4 border-b p-5">
                <div>
                    <flux:heading id="import-preview-rows" size="lg">Preview rows</flux:heading>
                    <flux:text class="mt-1">Review source values and their normalized preview. Ready is not approval. An identical preview does not mean customers were imported.</flux:text>
                </div>
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <flux:select wire:model.live="categoryFilter" label="Preview category" class="max-w-sm" wire:loading.attr="disabled">
                        <flux:select.option value="">All categories</flux:select.option>
                        @foreach ($categories as $category)
                            <flux:select.option :value="$category">{{ $categoryLabels[$category] }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <p role="status" aria-live="polite" class="text-sm text-zinc-500">Showing {{ $rows->firstItem() ?? 0 }}–{{ $rows->lastItem() ?? 0 }} of {{ number_format($rows->total()) }} matching rows · 25 per page</p>
                </div>
                @error('categoryFilter')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
                <p wire:loading wire:target="categoryFilter,gotoPage,nextPage,previousPage" role="status" aria-live="polite" class="text-sm">Loading preview rows…</p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <caption class="sr-only">Saved customer preview rows and diagnostics. Source readings and arrears are unverified; finance is excluded.</caption>
                    <thead class="bg-zinc-50 dark:bg-zinc-800">
                        <tr>
                            <th scope="col" class="p-4">Source row</th>
                            <th scope="col" class="p-4">Legacy ID / name</th>
                            <th scope="col" class="p-4">Phone / meter</th>
                            <th scope="col" class="p-4">Preview category</th>
                            <th scope="col" class="p-4">All diagnostics / evidence</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($rows as $row)
                            @php($source = $row->source_values ?? [])
                            <tr wire:key="import-row-{{ $batch->id }}-{{ $row->id }}" class="align-top">
                                <th scope="row" class="p-4 font-medium">{{ $row->source_row }}</th>
                                <td class="max-w-xs break-words p-4"><p class="font-mono">{{ $source['CustomerID'] ?? '—' }}</p><p class="mt-1">{{ $source['Name'] ?? '—' }}</p></td>
                                <td class="max-w-xs break-words p-4"><p>Phone: {{ $source['Phone'] ?? '—' }}</p><p class="mt-1">Meter: {{ $source['MeterNo'] ?? '—' }}</p></td>
                                <td class="p-4"><flux:badge :color="$categoryColors[$row->category]">{{ $categoryLabels[$row->category] }}</flux:badge></td>
                                <td class="min-w-80 space-y-3 p-4">
                                    <ul class="space-y-2">
                                        @forelse ($row->issues ?? [] as $issue)
                                            <li class="break-words"><span class="font-medium">{{ $issue['severity'] ?? 'notice' }} · {{ $issue['code'] ?? '' }}{{ filled($issue['field'] ?? null) ? ' · '.$issue['field'] : '' }}</span><p>{{ $issue['message'] ?? '' }}</p></li>
                                        @empty
                                            <li>No row diagnostics. This is still a preview, not an executed import.</li>
                                        @endforelse
                                    </ul>
                                    <details class="rounded-lg border p-3">
                                        <summary class="cursor-pointer font-medium">Source vs normalized · all fields</summary>
                                        <div class="mt-3 space-y-3">
                                            <p>Source OpeningReading and OpeningArrears are unverified. They are not approved meter baselines or opening balances.</p>
                                            <div><h3 class="font-medium">Source values (unverified)</h3><pre class="mt-1 max-w-xl whitespace-pre-wrap break-words text-xs">{{ json_encode($source, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre></div>
                                            <div><h3 class="font-medium">Normalized preview values (not applied)</h3><pre class="mt-1 max-w-xl whitespace-pre-wrap break-words text-xs">{{ json_encode($row->normalized_values ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre></div>
                                            <p class="break-all text-xs">Row fingerprint: {{ $row->fingerprint }}</p>
                                        </div>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-6 text-center text-zinc-500">No preview rows match this category.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t p-5">{{ $rows->links() }}</div>
        </section>
        </div>

        <div id="customer-import-panel-plan" aria-labelledby="customer-import-tab-plan" x-cloak x-show="activeTab === 'plan'" role="tabpanel" class="space-y-6">
        <section aria-labelledby="identity-planning" class="space-y-5 rounded-xl border p-5">
            <div>
                <flux:heading id="identity-planning" size="lg">Identity assessment and planning</flux:heading>
                <flux:text class="mt-1">Prepare an identity-only plan for this batch. Preparing a plan creates no customers and changes no service or financial records.</flux:text>
            </div>
            <form wire:submit="prepareIdentityPlan" class="space-y-4">
                <flux:select wire:model="proposedCustomerStatus" label="Proposed customer status" class="max-w-sm" required wire:loading.attr="disabled">
                    <flux:select.option value="">Choose ACTIVE or INACTIVE</flux:select.option>
                    <flux:select.option value="ACTIVE">ACTIVE</flux:select.option>
                    <flux:select.option value="INACTIVE">INACTIVE</flux:select.option>
                </flux:select>
                <p class="text-sm text-zinc-500">Choose explicitly before preparing each plan. Source Status is service evidence and never determines customer status. This selection does not change any customer.</p>
                @error('identity_plan')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">Prepare identity plan</flux:button>
                <p wire:loading wire:target="prepareIdentityPlan,selectIdentityPlan" role="status" aria-live="polite" class="text-sm">Preparing or loading an identity assessment only. No identities will be created.</p>
            </form>
            <div class="space-y-3 border-t pt-5">
                <flux:heading id="recent-identity-plans" size="lg">Recent identity plans</flux:heading>
                <flux:text>The latest 10 plans for this batch only. Reviewing a plan does not approve it or change its saved proposed status.</flux:text>
                <ul aria-labelledby="recent-identity-plans" class="divide-y">
                    @forelse ($recentPlans as $recentPlan)
                        <li wire:key="recent-identity-plan-{{ $recentPlan->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <div class="min-w-0 space-y-1">
                                <p class="break-all font-mono">{{ $recentPlan->id }}</p>
                                <p class="text-sm text-zinc-500">{{ $recentPlan->status }} · Proposed status: {{ $recentPlan->proposed_customer_status }} · Administrator #{{ $recentPlan->created_by }} · {{ $recentPlan->created_at?->format('j M Y H:i:s T') ?? '—' }}</p>
                            </div>
                            <flux:button type="button" size="sm" wire:click="selectIdentityPlan('{{ $recentPlan->id }}')" wire:loading.attr="disabled" aria-pressed="{{ $identityPlanId === (string) $recentPlan->id ? 'true' : 'false' }}">Review identity plan</flux:button>
                        </li>
                    @empty
                        <li class="py-3 text-sm text-zinc-500">No saved identity plans for this batch.</li>
                    @endforelse
                </ul>
            </div>
        </section>

        @if ($identityPlan)
            <section aria-labelledby="selected-identity-plan" class="space-y-5 rounded-xl border p-5">
                <div>
                    <flux:heading id="selected-identity-plan" size="lg">Saved identity plan</flux:heading>
                    <flux:text class="mt-1">Ready means eligible for review, not approved. Preparing or reviewing a plan creates no customers. Database checks reflect when the plan was prepared; they do not reserve identities.</flux:text>
                </div>
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="font-medium">Plan status</dt><dd>{{ $identityPlan->status }}</dd></div>
                    <div><dt class="font-medium">Plan created by / timestamp</dt><dd>Administrator #{{ $identityPlan->created_by }} · {{ $identityPlan->created_at?->format('j M Y H:i:s T') ?? '—' }}</dd></div>
                    <div><dt class="font-medium">Saved proposed customer status</dt><dd>{{ $identityPlan->proposed_customer_status }}</dd></div>
                    <div><dt class="font-medium">Database checks</dt><dd>{{ $identityPlan->database_checked ? 'Snapshot captured — not a reservation' : 'Not captured' }}</dd></div>
                    <div><dt class="font-medium">Migration hold</dt><dd>Required for imported customers; cannot be released here.</dd></div>
                </dl>
                <details class="rounded-lg border p-3">
                    <summary class="cursor-pointer font-medium">Technical details</summary>
                    <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2">
                        <div><dt class="font-medium">Plan UUID</dt><dd class="break-all font-mono">{{ $identityPlan->id }}</dd></div>
                        <div><dt class="font-medium">Plan hash (SHA-256)</dt><dd class="break-all font-mono">{{ $identityPlan->plan_hash }}</dd></div>
                        <div><dt class="font-medium">Identity policy version</dt><dd>{{ $identityPlan->policy_version }} · Current policy: {{ $identityPolicyVersion }}</dd></div>
                        <div><dt class="font-medium">Source system</dt><dd>{{ $identityPlan->source_system }}</dd></div>
                        <div><dt class="font-medium">Plan source checksum (SHA-256)</dt><dd class="break-all font-mono">{{ $identityPlan->source_checksum }}</dd></div>
                        <div><dt class="font-medium">Source manifest hash (SHA-256)</dt><dd class="break-all font-mono">{{ $identityPlan->source_manifest_hash }}</dd></div>
                    </dl>
                </details>
                <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    <div class="rounded-lg border p-3"><dt class="text-sm">Total assessed identities</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['total'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Ready — eligible for review, not approved</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['ready'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Review required</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['review_required'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Blocked</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['blocked'] ?? 0) }}</dd></div>
                    <div class="rounded-lg border p-3"><dt class="text-sm">Source-ready identity evidence</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($identityPlan->summary['source_ready'] ?? 0) }}</dd></div>
                </dl>
            </section>

            @if ($identityLocalWorkspace)
                <section aria-labelledby="identity-import-scope" class="space-y-4 rounded-xl border p-5">
                    <flux:heading id="identity-import-scope" size="lg">Import scope</flux:heading>
                    @if ($identityLocalReview)
                        @if ($identityLocalReview['purpose'] === 'PILOT')
                            @if ($identityLocalReview['permit'])
                                <p>This pilot authorizes only the five identities in its saved approval.</p>
                            @else
                                <p>Select exactly five ready identities using the row checkboxes. Selection is for review only; it does not approve or import customers.</p>
                            @endif
                            <p role="status" aria-live="polite" class="text-sm">Selected for pilot: {{ number_format($identityLocalReview['selectedCount']) }} of 5</p>
                        @else
                            <p>This remaining plan includes all {{ number_format((int) ($identityPlan->summary['total'] ?? 0)) }} saved identities automatically: {{ number_format((int) ($identityPlan->summary['ready'] ?? 0)) }} ready to create and {{ number_format((int) ($identityPlan->summary['review_required'] ?? 0)) }} requiring review of their existing bindings. No checkbox selection is needed.</p>
                            <p class="text-sm">The five pilot identities must be verified as authoritative identical retries at execution; they must not be duplicated. The passed pilot does not approve this plan. A new plan hash, selection hash, reason and acknowledgment are required.</p>
                        @endif
                        <p class="text-sm">Source identities: {{ number_format($identityLocalReview['sourceTotal']) }} · Outside this scope: {{ number_format($identityLocalReview['outsideScope']) }} — not authorized by this scope.</p>
                        @if ($identityLocalReview['permit'])
                            <p class="text-sm">The approved selection is fixed. Browser selections cannot expand it.</p>
                        @else
                            <p class="text-sm">Review the saved plan and selection hashes before approving. Both confirmation fields start empty. Changing the selection clears all confirmations.</p>
                        @endif
                        @error('pilotItemIds')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
                        @if ($identityLocalReview['selectionHash'])
                            <details class="rounded-lg border p-3">
                                <summary class="cursor-pointer font-medium">Technical details</summary>
                                <dl class="mt-3 space-y-3 text-sm">
                                    <div><dt class="font-medium">Selection hash (SHA-256)</dt><dd class="break-all font-mono">{{ $identityLocalReview['selectionHash'] }}</dd></div>
                                    @if ($identityLocalReview['permit'])
                                        <div><dt class="font-medium">Saved baseline hash</dt><dd class="break-all font-mono">{{ $identityLocalReview['permit']->baseline_hash }}</dd></div>
                                    @endif
                                    @if ($identityLocalReview['reconciliation'])
                                        <div><dt class="font-medium">Saved safety check hash</dt><dd class="break-all font-mono">{{ $identityLocalReview['reconciliation']->report_hash }}</dd></div>
                                    @endif
                                </dl>
                            </details>
                        @else
                            <p class="text-sm">A selection hash is available only for exactly five ready identities from this plan, or a separately prepared remaining plan.</p>
                        @endif
                    @else
                        <p role="alert" class="text-sm">Import scope review is unavailable. Reload the saved plan or contact support.</p>
                    @endif
                </section>
            @endif

            <section aria-labelledby="identity-plan-items" class="overflow-hidden rounded-xl border">
                <div class="space-y-3 border-b p-5">
                    <flux:heading id="identity-plan-items" size="lg">Identity readiness</flux:heading>
                    <flux:text>These candidates come from the saved plan. Service assessments are unchanged and separate from identity readiness.</flux:text>
                    <p role="status" aria-live="polite" class="text-sm text-zinc-500">Showing {{ $identityItems->firstItem() ?? 0 }}–{{ $identityItems->lastItem() ?? 0 }} of {{ number_format($identityItems->total()) }} assessed identities · 25 per page</p>
                    <p wire:loading wire:target="gotoPage,nextPage,previousPage" role="status" aria-live="polite" class="text-sm">Loading saved identity assessments…</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <caption class="sr-only">Saved identity plan: readiness is not approval. Imported customers remain on migration hold with billing locked; service evidence is unchanged.</caption>
                        <thead class="bg-zinc-50 dark:bg-zinc-800">
                            <tr>
                                <th scope="col" class="p-4">Source row</th>
                                @if ($identityLocalWorkspace)<th scope="col" class="p-4">Pilot selection</th>@endif
                                <th scope="col" class="p-4">Legacy ID / identity</th>
                                <th scope="col" class="p-4">Identity readiness</th>
                                <th scope="col" class="p-4">Service assessment</th>
                                <th scope="col" class="p-4">Proposed status / hold</th>
                                <th scope="col" class="p-4">Billing after import</th>
                                <th scope="col" class="p-4">Identity diagnostics</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @forelse ($identityItems as $item)
                                @php($identityPayload = $item->identity_payload ?? [])
                                <tr wire:key="identity-item-{{ $identityPlan->id }}-{{ $item->id }}" class="align-top">
                                    <th scope="row" class="p-4 font-medium">{{ $item->source_row }}</th>
                                    @if ($identityLocalWorkspace)
                                        <td class="min-w-48 p-4">
                                            @if ($identityLocalReview && $identityLocalReview['purpose'] === 'PILOT' && $identityLocalReview['permit'] === null && $item->identity_readiness === 'READY')
                                                <flux:checkbox wire:model.live="pilotItemIds" value="{{ $item->id }}" label="Select row {{ $item->source_row }} for pilot" wire:loading.attr="disabled" />
                                            @elseif ($identityLocalReview && $identityLocalReview['permit'] && in_array((int) $item->id, $identityLocalReview['itemIds'], true))
                                                Included in approved scope
                                            @elseif ($identityLocalReview && $identityLocalReview['purpose'] === 'REMAINDER')
                                                Included in remaining plan
                                            @else
                                                Not selected for pilot
                                            @endif
                                        </td>
                                    @endif
                                    <td class="max-w-xs break-words p-4"><p class="font-mono">{{ $identityPayload['CustomerID'] ?? $item->legacy_customer_id ?? '—' }}</p><p class="mt-1">{{ $identityPayload['Name'] ?? '—' }}</p><p class="mt-1">Phone: {{ $identityPayload['Phone'] ?? '—' }}</p></td>
                                    <td class="p-4"><flux:badge :color="$identityColors[$item->identity_readiness] ?? 'zinc'">{{ $item->identity_readiness }} · {{ $identityLabels[$item->identity_readiness] ?? 'Unrecognized assessment — review required' }}</flux:badge></td>
                                    <td class="p-4">{{ $item->service_category }} · {{ $categoryLabels[$item->service_category] ?? 'Saved service assessment' }}</td>
                                    <td class="min-w-48 space-y-2 p-4"><p>{{ $identityPayload['customer_status'] ?? '—' }}</p><p>Migration hold: {{ ($identityPayload['migration_hold'] ?? null) === true ? 'Required' : 'Not confirmed' }}</p><p>Cannot be released here.</p></td>
                                    <td class="min-w-40 p-4">Locked while on hold</td>
                                    <td class="min-w-80 p-4">
                                        <ul class="space-y-2">
                                            @forelse ($item->issues ?? [] as $identityIssue)
                                                <li class="break-words"><span class="font-medium">{{ $identityIssue['severity'] ?? 'notice' }} · {{ $identityIssue['code'] ?? '' }}{{ filled($identityIssue['field'] ?? null) ? ' · '.$identityIssue['field'] : '' }}</span><p>{{ $identityIssue['message'] ?? '' }}</p></li>
                                            @empty
                                                <li>No identity diagnostics. Readiness is not approval.</li>
                                            @endforelse
                                        </ul>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $identityLocalWorkspace ? 8 : 7 }}" class="p-6 text-center text-zinc-500">No identity assessments on this plan page.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t p-5">{{ $identityItems->links() }}</div>
            </section>
            </div>

            <div id="customer-import-panel-approval" aria-labelledby="customer-import-tab-approval" x-cloak x-show="activeTab === 'approval'" role="tabpanel" class="space-y-6">
            <section aria-labelledby="identity-execution-review" wire:key="identity-execution-{{ $identityPlan->id }}" class="space-y-5 rounded-xl border p-5">
                <div class="space-y-2">
                    <flux:heading id="identity-execution-review" size="lg">Identity import review</flux:heading>
                    @if ($identityLocalWorkspace)
                        <flux:text>{{ ($identityLocalReview['purpose'] ?? $executionPurpose) === 'PILOT' ? 'The pilot covers only five selected identities. Other source identities are not authorized. Nothing runs automatically.' : 'This remaining plan needs its own approval. Each explicit request processes up to 25 saved plan items. Nothing runs automatically.' }}</flux:text>
                    @else
                        <flux:text>Review saved counts and outcomes for this plan. Each import request processes up to 25 identities; nothing runs automatically.</flux:text>
                    @endif
                </div>
                @if ($identityExecutionReviewUnavailable)
                    <p role="alert" class="text-sm">Import results are unavailable. The saved plan and preview remain available. Reload or contact support.</p>
                @else
                    <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($executionCountLabels as $countKey => $countLabel)
                            <div class="rounded-lg border p-3"><dt class="text-sm">{{ $identityLocalWorkspace && $countKey === 'total' ? 'Items in this scope' : ($identityLocalWorkspace && $countKey === 'pending' ? 'Pending in this scope' : $countLabel) }}</dt><dd class="mt-1 text-xl font-semibold">{{ number_format((int) ($identityExecutionSummary[$countKey] ?? 0)) }}</dd></div>
                        @endforeach
                    </dl>
                    @if ($identityLocalWorkspace && $identityLocalReview)
                        <div class="space-y-3 border-t pt-5">
                            <flux:heading size="lg">Saved safety check</flux:heading>
                            @if ($identityLocalReview['paused'])
                                <p role="alert">Import paused. A saved safety check found a conflict or unexpected change for this source. Continuing and preparing the remaining plan are disabled.</p>
                            @endif
                            @if ($identityLocalReview['reconciliation'])
                                @php($savedCheck = $identityLocalReview['reconciliation'])
                                <p class="text-sm">{{ ['PASSED' => 'Passed — selected identities matched the saved baseline.', 'INCOMPLETE' => 'Incomplete — selected identities are still pending.', 'FAILED' => 'Failed — import is paused.'][$savedCheck->status] ?? 'Safety check requires review.' }}</p>
                                <p class="text-sm text-zinc-500">Recorded {{ $savedCheck->recorded_at?->format('j M Y H:i:s T') ?? '—' }}. This is a saved result, not a fresh check.</p>
                                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                                    <div><dt class="font-medium">Selected customers on hold</dt><dd>{{ number_format((int) ($savedCheck->report['counts']['held'] ?? 0)) }}</dd></div>
                                    <div><dt class="font-medium">Source identities still pending at this check</dt><dd>{{ number_format((int) ($savedCheck->report['counts']['source_pending'] ?? 0)) }}</dd></div>
                                    <div><dt class="font-medium">Customer identity differences</dt><dd>{{ number_format((int) ($savedCheck->report['counts']['customer_mismatches'] ?? 0)) }}</dd></div>
                                    <div><dt class="font-medium">Unexpected service or financial changes</dt><dd>{{ number_format((int) ($savedCheck->report['counts']['unexpected_domain_tables'] ?? 0)) }}</dd></div>
                                    <div><dt class="font-medium">Unexpected changes to existing customers</dt><dd>{{ number_format((int) ($savedCheck->report['counts']['unexpected_existing_customers'] ?? 0)) }}</dd></div>
                                </dl>
                            @elseif ($identityLocalReview['permit'])
                                <p class="text-sm">A baseline was saved with this scoped approval. No import safety check has been recorded yet.</p>
                            @else
                                <p class="text-sm">No baseline or import safety check has been saved for this scope. Approval is required before import.</p>
                            @endif
                            @if ($identityApproval && ! $identityLocalReview['permit'])
                                <p class="text-sm">This approval has no local import scope. Prepare a new saved plan before requesting local approval.</p>
                            @endif
                            @if ($identityLocalReview['canPrepareRemainder'])
                                <flux:button type="button" wire:click="prepareRemainingIdentityPlan" wire:loading.attr="disabled">Prepare remaining plan</flux:button>
                                <p class="text-sm text-zinc-500">This creates a new plan for the same source and customer status. It does not approve or import the remaining customers.</p>
                                <p wire:loading wire:target="prepareRemainingIdentityPlan" role="status" aria-live="polite" class="text-sm">Preparing a new plan only. No customers will be imported.</p>
                            @endif
                        </div>
                    @endif
                    @if ($identityApproval)
                        <dl class="grid gap-4 text-sm sm:grid-cols-2">
                            <div><dt class="font-medium">Approving administrator</dt><dd>Administrator #{{ $identityApproval->approved_by }}</dd></div>
                            <div><dt class="font-medium">Approved / expires</dt><dd>{{ $identityApproval->approved_at?->format('j M Y H:i:s T') ?? '—' }} / {{ $identityApproval->expires_at?->format('j M Y H:i:s T') ?? '—' }}</dd></div>
                        </dl>
                        <details class="rounded-lg border p-3">
                            <summary class="cursor-pointer font-medium">Technical details</summary>
                            <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2">
                                <div><dt class="font-medium">Current matching approval UUID</dt><dd class="break-all font-mono">{{ $identityApproval->id }}</dd></div>
                                <div><dt class="font-medium">Approval plan hash</dt><dd class="break-all font-mono">{{ $identityApproval->plan_hash }}</dd></div>
                                <div><dt class="font-medium">Execution policy version</dt><dd>{{ $identityApproval->execution_policy_version }}</dd></div>
                            </dl>
                        </details>
                    @else
                        <p class="text-sm">This plan has no current approval. Expired approvals cannot be used to import more identities.</p>
                    @endif
                    @if ($identityExecutionAvailable)
                        @if (! $identityLocalWorkspace || ($identityLocalReview['canApprove'] ?? false))
                            <form wire:submit="approveIdentityPlan" class="space-y-4 border-t pt-5">
                                <flux:input wire:model="expectedHash" label="Type the exact saved plan hash (SHA-256)" maxlength="64" autocomplete="off" spellcheck="false" required wire:loading.attr="disabled" />
                                @if ($identityLocalWorkspace)
                                    <flux:input wire:model="expectedSelectionHash" label="Type the exact selection hash (SHA-256)" maxlength="64" autocomplete="off" spellcheck="false" required wire:loading.attr="disabled" />
                                @endif
                                <flux:textarea wire:model="approvalReason" label="Identity approval reason (maximum 1,000 characters)" rows="3" maxlength="1000" required wire:loading.attr="disabled" />
                                <flux:checkbox wire:model="identityAcknowledged" label="I acknowledge that this imports customer identities only, retains migration holds and keeps billing locked. I have reviewed the saved warnings; service and financial records are excluded." wire:loading.attr="disabled" />
                                <p class="text-sm text-zinc-500">Enter the saved plan hash after reviewing the plan and warnings. Approval does not start the import. Access, evidence, warnings, policy and approval expiry are checked again before import.</p>
                                <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ $identityLocalWorkspace ? ($identityLocalReview['purpose'] === 'PILOT' ? 'Approve five-customer pilot' : 'Approve remaining plan') : 'Approve identity plan' }}</flux:button>
                            </form>
                        @endif
                        @if ($identityApproval && (! $identityLocalWorkspace || ($identityLocalReview['permit'] ?? null)))
                            <div class="space-y-2 border-t pt-5">
                                <flux:button type="button" wire:click="executeIdentityChunk" wire:loading.attr="disabled" :disabled="$identityLocalWorkspace ? ! $identityLocalReview['canExecute'] : (int) ($identityExecutionSummary['pending'] ?? 0) === 0">{{ $identityLocalWorkspace && $identityLocalReview['purpose'] === 'PILOT' ? 'Import selected five' : 'Import next group · up to 25' }}</flux:button>
                                @if ($identityLocalWorkspace && $identityLocalReview['purpose'] === 'PILOT')
                                    <p class="text-sm text-zinc-500">This request is limited to the five identities in the saved approval. It cannot import other source identities.</p>
                                @else
                                    <p class="text-sm text-zinc-500">Each request imports up to 25 identities under the current approval. Review the results before continuing.</p>
                                @endif
                            </div>
                        @endif
                        @if ($identityLocalWorkspace && ($identityLocalReview['permit'] ?? null))
                            <flux:button type="button" wire:click="reconcileIdentityImport" wire:loading.attr="disabled">Refresh safety check</flux:button>
                            <p class="text-sm text-zinc-500">Checks the saved baseline now and records a new result. It does not import customers.</p>
                        @endif
                        <p wire:loading wire:target="approveIdentityPlan,executeIdentityChunk,reconcileIdentityImport" role="status" aria-live="polite" class="text-sm">Processing this identity request. Holds remain in place; service and financial records are excluded.</p>
                    @endif

                    <div class="space-y-3 border-t pt-5">
                        <flux:heading id="identity-execution-outcomes" size="lg">Saved identity outcomes</flux:heading>
                        <p role="status" aria-live="polite" class="text-sm text-zinc-500">Showing {{ $identityOutcomes->firstItem() ?? 0 }}–{{ $identityOutcomes->lastItem() ?? 0 }} of {{ number_format($identityOutcomes->total()) }} outcomes · 25 per page, separate from preview and identity assessment pages</p>
                        <div class="overflow-x-auto">
                            <table aria-labelledby="identity-execution-outcomes" class="min-w-full text-left text-sm">
                                <caption class="sr-only">Saved identity-only import results for this plan. Private error details are not displayed.</caption>
                                <thead class="bg-zinc-50 dark:bg-zinc-800">
                                    <tr>
                                        <th scope="col" class="p-4">Plan item</th>
                                        <th scope="col" class="p-4">Outcome</th>
                                        <th scope="col" class="p-4">Details</th>
                                        <th scope="col" class="p-4">Approval / customer reference</th>
                                        <th scope="col" class="p-4">Recorded at</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @forelse ($identityOutcomes as $outcome)
                                        <tr wire:key="identity-outcome-{{ $identityPlan->id }}-{{ $outcome->id }}" class="align-top">
                                            <th scope="row" class="p-4">Plan item #{{ $outcome->run_item_id }}</th>
                                            <td class="p-4">{{ $executionOutcomeLabels[$outcome->outcome] ?? 'Unrecognized outcome — review required' }}</td>
                                            <td class="p-4">{{ $executionCodeLabels[$outcome->code] ?? 'Additional outcome details require review. Raw diagnostics are not displayed.' }}</td>
                                            <td class="space-y-1 p-4"><p class="break-all font-mono">{{ $outcome->approval_id }}</p><p>{{ $outcome->customer_id === null ? 'No customer reference' : 'Customer #'.$outcome->customer_id }}</p></td>
                                            <td class="p-4">{{ $outcome->created_at?->format('j M Y H:i:s T') ?? '—' }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="p-6 text-center text-zinc-500">No saved outcomes on this plan page. Pending does not mean approved.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div>{{ $identityOutcomes->links() }}</div>
                    </div>
                @endif
            </section>
            </div>
        @else
            </div>
        @endif
    @endif
</div>
