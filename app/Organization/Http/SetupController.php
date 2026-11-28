<?php

namespace App\Organization\Http;

use App\Models\User;
use App\Organization\ReceiptPrintConfiguration;
use App\Organization\SetupAudit;
use App\Organization\SetupPosting;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class SetupController
{
    public function show(): View
    {
        $locations = DB::table('locations')->orderBy('code')->get()->keyBy('id');
        $registers = DB::table('registers')->orderBy('location_id')->orderBy('code')->get();
        $registerStaff = DB::table('register_staff')->get();
        $cashierIds = DB::table('cashier_roles')->pluck('user_id')->all();
        $settings = DB::table('business_settings')->where('id', 1)->first();
        $tenders = DB::table('tenders')->orderBy('code')->get();
        $activeRegisters = $registers->filter(
            fn ($register) => $register->active && $locations->get($register->location_id)?->active,
        );
        $receiptChecks = DB::table('receipt_print_checks')->get()->keyBy('register_id');
        $verifiedRegisters = $activeRegisters->filter(function ($register) use ($settings, $locations, $receiptChecks) {
            return $receiptChecks->get($register->id)?->configuration_hash
                === ReceiptPrintConfiguration::hash($settings, $locations->get($register->location_id), $register);
        });

        return view('organization.setup', [
            'settings' => $settings,
            'locations' => $locations->values(),
            'registers' => $registers,
            'staff' => User::query()->orderBy('name')->get(['id', 'name', 'email'])->keyBy('id'),
            'locationStaff' => DB::table('location_staff')->get(),
            'registerStaff' => $registerStaff,
            'hasActiveRegister' => $activeRegisters->isNotEmpty(),
            'hasActiveRegisterAssignment' => $activeRegisters->contains(
                fn ($register) => $registerStaff->contains('register_id', $register->id),
            ),
            'tenders' => $tenders,
            'activeRegisters' => $activeRegisters,
            'verifiedRegisters' => $verifiedRegisters->keyBy('id'),
            'cashierIds' => $cashierIds,
            'managerIds' => DB::table('store_manager_roles')->pluck('user_id')->all(),
            'auditEvents' => DB::table('setup_audit_events')->latest('id')->limit(20)->get(),
            'hasAssignedCashier' => $registerStaff->whereIn('register_id', $activeRegisters->pluck('id'))
                ->whereIn('user_id', $cashierIds)->isNotEmpty(),
            'hasOpeningStock' => DB::table('opening_stock')->exists(),
            'hasReconciledSale' => SetupPosting::reconciledSales()->exists(),
        ]);
    }

    public function saveSettings(SetupRequest $request): RedirectResponse
    {
        $data = Arr::except($request->validated(), 'logo');
        $newLogo = null;

        if ($request->hasFile('logo')) {
            $newLogo = $request->file('logo')->store('business-logos', 'local');

            if ($newLogo === false) {
                throw new RuntimeException('Unable to store the business logo.');
            }

            $data['logo_path'] = $newLogo;
        }

        try {
            $previousLogo = DB::transaction(function () use ($data, $request) {
                $settings = DB::table('business_settings')->where('id', 1);
                $current = (clone $settings)->lockForUpdate()->first();

                if (($current->currency !== $data['currency']
                    || $current->inventory_start_date !== $data['inventory_start_date'])
                    && DB::table('opening_stock')->exists()) {
                    throw new BusinessRuleException('Posted stock protects the currency and inventory start date. A controlled migration is required to change them.');
                }

                $settings->update($data + ['updated_at' => now()]);
                SetupAudit::record($request->user()->id, 'updated', 'business_settings', 1, [
                    'fields' => array_keys($data),
                    'previous_currency' => $current->currency,
                    'currency' => $data['currency'],
                    'previous_inventory_start_date' => $current->inventory_start_date,
                    'inventory_start_date' => $data['inventory_start_date'],
                ]);

                return $current->logo_path;
            }, 3);
        } catch (Throwable $exception) {
            if ($newLogo !== null) {
                Storage::disk('local')->delete($newLogo);
            }

            throw $exception;
        }

        if ($newLogo !== null && $previousLogo !== null) {
            Storage::disk('local')->delete($previousLogo);
        }

        return $this->saved('Business settings saved.');
    }

    public function storeLocation(SetupRequest $request): RedirectResponse
    {
        $this->createRecord('locations', 'location', $request->validated(), $request->user()->id);

        return $this->saved('Location created.');
    }

    public function updateLocation(SetupRequest $request, int $location): RedirectResponse
    {
        $this->updateRecord('locations', 'location', $location, $request->validated(), $request->user()->id);

        return $this->saved('Location updated.');
    }

    public function storeRegister(SetupRequest $request): RedirectResponse
    {
        $this->createRecord('registers', 'register', $request->validated(), $request->user()->id);

        return $this->saved('Register created.');
    }

    public function updateRegister(SetupRequest $request, int $register): RedirectResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($register, $data, $request) {
            $record = DB::table('registers')->where('id', $register);
            $current = $record->lockForUpdate()->first();
            abort_if($current === null, 404);

            if ((int) $current->location_id !== (int) $data['location_id']
                && DB::table('register_staff')->where('register_id', $register)->exists()) {
                throw new BusinessRuleException('Remove staff assignments before moving this register to a different location.');
            }

            if (isset($data['first_document_number'])
                && (int) $current->first_document_number !== (int) $data['first_document_number']
                && DB::table('document_sequences')->where('register_id', $register)->exists()) {
                throw new BusinessRuleException('The starting number is locked after this register issues a document.');
            }

            $record->update($data + ['updated_at' => now()]);
            SetupAudit::record($request->user()->id, 'updated', 'register', $register, ['fields' => array_keys($data)]);
        }, 3);

        return $this->saved('Register updated.');
    }

    public function storeTender(TenderRequest $request): RedirectResponse
    {
        $this->createRecord('tenders', 'tender', $request->validated(), $request->user()->id);

        return $this->saved('Tender created.')->withFragment('tenders');
    }

    public function updateTender(TenderRequest $request, int $tender): RedirectResponse
    {
        $this->updateRecord('tenders', 'tender', $tender, $request->validated(), $request->user()->id);

        return $this->saved('Tender updated.')->withFragment('tenders');
    }

    private function createRecord(string $table, string $subject, array $data, int $actor): void
    {
        DB::transaction(function () use ($table, $subject, $data, $actor) {
            $id = DB::table($table)->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            SetupAudit::record($actor, 'created', $subject, $id, ['fields' => array_keys($data)]);
        }, 3);
    }

    private function updateRecord(string $table, string $subject, int $id, array $data, int $actor): void
    {
        DB::transaction(function () use ($table, $subject, $id, $data, $actor) {
            $record = DB::table($table)->where('id', $id);
            abort_unless($record->lockForUpdate()->first(['id']), 404);
            $record->update($data + ['updated_at' => now()]);
            SetupAudit::record($actor, 'updated', $subject, $id, ['fields' => array_keys($data)]);
        }, 3);
    }

    private function saved(string $message): RedirectResponse
    {
        return redirect()->route('organization.show')->with('status', $message);
    }
}
