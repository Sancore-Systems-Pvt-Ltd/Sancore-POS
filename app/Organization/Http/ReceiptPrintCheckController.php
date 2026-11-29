<?php

namespace App\Organization\Http;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Organization\ReceiptPrintConfiguration;
use App\Organization\SetupAudit;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ReceiptPrintCheckController
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function show(Request $request, int $register): View
    {
        $receipt = $this->receipt($request, $register);

        return view('organization.test-receipt', $receipt);
    }

    public function store(Request $request, int $register): RedirectResponse
    {
        $data = $request->validate([
            'printed' => ['accepted'],
            'configuration_hash' => ['required', 'string', 'size:64'],
        ]);

        DB::transaction(function () use ($request, $register, $data) {
            $receipt = $this->receipt($request, $register, lock: true);

            if (! hash_equals($receipt['configurationHash'], $data['configuration_hash'])) {
                throw new BusinessRuleException('Receipt settings changed. Open a new test receipt and print it again.');
            }

            DB::table('receipt_print_checks')->upsert([[
                'register_id' => $register,
                'verified_by' => $request->user()->id,
                'configuration_hash' => $receipt['configurationHash'],
                'verified_at' => now(),
            ]], ['register_id']);
            SetupAudit::record($request->user()->id, 'print_verified', 'register', $register);
        }, 3);

        return redirect()->route('organization.show', [], 303)
            ->withFragment('setup-readiness')
            ->with('status', 'Test receipt printing confirmed.');
    }

    private function receipt(Request $request, int $registerId, bool $lock = false): array
    {
        $settingsQuery = DB::table('business_settings')->where('id', 1);
        $registerQuery = DB::table('registers')->where('id', $registerId);
        $settings = ($lock ? $settingsQuery->sharedLock() : $settingsQuery)->first();
        $register = ($lock ? $registerQuery->lockForUpdate() : $registerQuery)->first();
        abort_if($register === null, 404);

        $locationQuery = DB::table('locations')->where('id', $register->location_id);
        $location = ($lock ? $locationQuery->sharedLock() : $locationQuery)->first();
        abort_unless($this->authorization->allows(
            $request->user(),
            PermissionCode::ReceiptsPrint,
            (int) $register->location_id,
            (int) $register->id,
        ), 403);

        if (! $settings->business_name || ! $register->active || ! $location?->active) {
            throw new BusinessRuleException('Save business settings and choose an active register at an active location.');
        }

        return [
            'settings' => $settings,
            'register' => $register,
            'location' => $location,
            'configurationHash' => ReceiptPrintConfiguration::hash($settings, $location, $register),
        ];
    }
}
