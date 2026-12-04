<?php

namespace App\Organization\Http;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Services\PricingAudit;
use App\Models\User;
use App\Organization\ReceiptPrintConfiguration;
use App\Organization\SetupAudit;
use App\Organization\SetupPosting;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class SetupController
{
    public function show(Request $request, AuthorizationService $authorization): View
    {
        $globalAccess = $authorization->hasRole($request->user(), RoleCode::Administrator);
        $locationQuery = DB::table('locations')->orderBy('code');
        $registerQuery = DB::table('registers')->orderBy('location_id')->orderBy('code');
        if (! $globalAccess) {
            $locationQuery->join('location_staff', 'location_staff.location_id', '=', 'locations.id')
                ->where('location_staff.user_id', $request->user()->id)
                ->select('locations.*');
            $registerQuery->join('register_staff', 'register_staff.register_id', '=', 'registers.id')
                ->where('register_staff.user_id', $request->user()->id)
                ->select('registers.*');
        }
        $locations = $locationQuery->get()->keyBy('id');
        $registers = $registerQuery->get();
        $registerStaff = DB::table('register_staff')->whereIn('register_id', $registers->pluck('id'))->get();
        $cashierIds = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('roles.code', RoleCode::Cashier->value)
            ->pluck('role_assignments.user_id')->all();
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
            'staff' => ($globalAccess
                ? User::query()
                : User::query()->whereIn(
                    'id',
                    DB::table('location_staff')->whereIn('location_id', $locations->keys())->select('user_id'),
                ))->orderBy('name')->get(['id', 'name', 'email'])->keyBy('id'),
            'locationStaff' => DB::table('location_staff')->whereIn('location_id', $locations->keys())->get(),
            'registerStaff' => $registerStaff,
            'hasActiveRegister' => $activeRegisters->isNotEmpty(),
            'hasActiveRegisterAssignment' => $activeRegisters->contains(
                fn ($register) => $registerStaff->contains('register_id', $register->id),
            ),
            'tenders' => $tenders,
            'paymentAccounts' => DB::table('payment_accounts')->where('active', true)->orderBy('name')->get(),
            'activeRegisters' => $activeRegisters,
            'verifiedRegisters' => $verifiedRegisters->keyBy('id'),
            'cashierIds' => $cashierIds,
            'managerIds' => DB::table('role_assignments')
                ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                ->where('roles.code', RoleCode::StoreManager->value)
                ->pluck('role_assignments.user_id')->all(),
            'auditEvents' => DB::table('setup_audit_events')->latest('id')->limit(20)->get(),
            'hasAssignedCashier' => $registerStaff->whereIn('register_id', $activeRegisters->pluck('id'))
                ->whereIn('user_id', $cashierIds)->isNotEmpty(),
            'hasOpeningStock' => DB::table('opening_stock')->exists(),
            'hasReconciledSale' => SetupPosting::reconciledSales()->exists(),
        ]);
    }

    public function saveSettings(SetupRequest $request, PricingAudit $pricingAudit): RedirectResponse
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
            $previousLogo = DB::transaction(function () use ($data, $request, $pricingAudit) {
                $settings = DB::table('business_settings')->where('id', 1);
                $current = (clone $settings)->lockForUpdate()->first();

                if (($current->currency !== $data['currency']
                    || $current->inventory_start_date !== $data['inventory_start_date'])
                    && DB::table('opening_stock')->exists()) {
                    throw new BusinessRuleException('Posted stock protects the currency and inventory start date. A controlled migration is required to change them.');
                }

                if ($current->currency !== $data['currency']) {
                    $defaultListId = DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id');
                    DB::table('price_lists')->where('id', $defaultListId)->update([
                        'currency' => $data['currency'], 'updated_at' => now(),
                    ]);
                }

                $settings->update($data + ['updated_at' => now()]);
                SetupAudit::record($request->user()->id, 'updated', 'business_settings', 1, [
                    'fields' => array_keys($data),
                    'previous_currency' => $current->currency,
                    'currency' => $data['currency'],
                    'previous_inventory_start_date' => $current->inventory_start_date,
                    'inventory_start_date' => $data['inventory_start_date'],
                ]);
                $pricingDefaults = ['tax_basis', 'max_discount_percent', 'rounding_increment_minor'];
                $changedDefaults = array_values(array_filter(
                    $pricingDefaults,
                    fn (string $field): bool => (string) $current->{$field} !== (string) $data[$field],
                ));
                if ($changedDefaults !== []) {
                    $pricingAudit->record($request->user()->id, 'pricing_defaults_updated', 'business_settings', 1, [
                        'before' => Arr::only((array) $current, $changedDefaults),
                        'after' => Arr::only($data, $changedDefaults),
                    ]);
                }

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

    public function updateLocation(
        SetupRequest $request,
        int $location,
        AuthorizationService $authorization,
    ): RedirectResponse {
        abort_unless($authorization->allows($request->user(), 'organization.locations.update', $location), 403);
        $this->updateRecord('locations', 'location', $location, $request->validated(), $request->user()->id);

        return $this->saved('Location updated.');
    }

    public function storeRegister(SetupRequest $request, AuthorizationService $authorization): RedirectResponse
    {
        abort_unless(
            $authorization->allows(
                $request->user(),
                'organization.registers.create',
                (int) $request->validated('location_id'),
            ),
            403,
        );
        $this->createRecord('registers', 'register', $request->validated(), $request->user()->id);

        return $this->saved('Register created.');
    }

    public function updateRegister(
        SetupRequest $request,
        int $register,
        AuthorizationService $authorization,
    ): RedirectResponse {
        $data = $request->validated();
        $current = DB::table('registers')->find($register);
        abort_if($current === null, 404);
        abort_unless(
            $authorization->allows(
                $request->user(),
                'organization.registers.update',
                (int) $current->location_id,
                $register,
            ) && $authorization->allows(
                $request->user(),
                'organization.registers.update',
                (int) $data['location_id'],
            ),
            403,
        );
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
