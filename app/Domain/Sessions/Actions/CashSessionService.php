<?php

namespace App\Domain\Sessions\Actions;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\ApprovalService;
use App\Domain\Identity\Services\AuthorizationService;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;

final class CashSessionService
{
    /** Non-sale drawer movement categories (FR-SES-03). */
    public const CATEGORIES = [
        'in' => [
            'float_top_up' => 'Float top-up',
            'change_fund' => 'Change fund received',
            'other_in' => 'Other cash in',
        ],
        'out' => [
            'delivery_float' => 'Delivery float',
            'petty_expense' => 'Petty expense',
            'safe_drop' => 'Safe drop',
            'bank_deposit' => 'Bank deposit',
            'other_out' => 'Other cash out',
        ],
    ];

    public const CATEGORY_LABELS = [
        'pos_sale' => 'Counter sale cash',
        'customer_payment' => 'Customer collection',
        'customer_refund' => 'Customer refund',
        'payment_reversal' => 'Collection reversal',
    ];

    public function __construct(
        private readonly OperationsAudit $audit,
        private readonly AuthorizationService $authorization,
        private readonly ApprovalService $approvals,
    ) {}

    public function open(User $actor, int $registerId, int $openingCashMinor): int
    {
        return DB::transaction(function () use ($actor, $registerId, $openingCashMinor): int {
            $register = DB::table('registers')->where('id', $registerId)->where('active', true)->lockForUpdate()->first();
            if ($register === null || $openingCashMinor < 0 || ! $this->assignedToRegister($actor, $registerId)) {
                throw new BusinessRuleException('The cashier is not assigned to this active register.', 'invalid_cash_session_assignment');
            }
            if (DB::table('cash_sessions')->where('active_register_key', 'register:'.$registerId)->exists()) {
                throw new BusinessRuleException('This register already has an open cash session.', 'cash_session_already_open');
            }
            $id = DB::table('cash_sessions')->insertGetId([
                'register_id' => $registerId, 'cashier_id' => $actor->id, 'status' => 'open',
                'opening_cash_minor' => $openingCashMinor, 'active_register_key' => 'register:'.$registerId,
                'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'SES', 'cash_session_opened', 'cash_session', $id, [
                'register_id' => $registerId, 'opening_cash_minor' => $openingCashMinor,
            ]);

            return $id;
        }, 3);
    }

    /**
     * Records an authorized non-sale cash in or cash out.
     *
     * Managers holding cash_movements.manage may record movements below the approval threshold
     * directly. The session cashier, or any movement at or above the threshold, needs a matching
     * approved exception, which is consumed so it cannot authorize a second movement.
     */
    public function recordMovement(User $actor, int $sessionId, string $direction, string $category, int $amountMinor, string $reason, ?string $reference = null, ?int $approvalId = null): int
    {
        return DB::transaction(function () use ($actor, $sessionId, $direction, $category, $amountMinor, $reason, $reference, $approvalId): int {
            $session = DB::table('cash_sessions')->where('id', $sessionId)->where('status', 'open')->lockForUpdate()->first();
            if ($session === null || ! in_array($direction, ['in', 'out'], true) || $amountMinor < 1 || trim($reason) === '') {
                throw new BusinessRuleException('The cash movement is invalid or the session is closed.', 'invalid_cash_movement');
            }
            if (! array_key_exists($category, self::CATEGORIES[$direction])) {
                throw new BusinessRuleException('Choose a cash movement category for this direction.', 'invalid_cash_movement_category');
            }
            $canManage = $this->authorization->allows($actor, PermissionCode::CashMovementsManage);
            if ((int) $session->cashier_id !== $actor->id && ! $canManage) {
                throw new BusinessRuleException('Only the session cashier or a manager can record drawer movements.', 'cash_movement_not_allowed');
            }
            if ($direction === 'out' && $amountMinor > $this->expected($sessionId)) {
                throw new BusinessRuleException('Cash out cannot exceed the expected drawer cash.', 'cash_movement_exceeds_drawer');
            }
            $threshold = (int) (DB::table('business_settings')->where('id', 1)->value('approval_threshold_minor') ?? PHP_INT_MAX);
            if (! $canManage || $amountMinor >= $threshold) {
                if ($approvalId === null) {
                    throw new BusinessRuleException('This cash movement requires an approved exception.', 'cash_movement_approval_required');
                }
                $register = DB::table('registers')->where('id', $session->register_id)->first();
                $this->approvals->consume($actor, $approvalId, PermissionCode::CashMovementsManage, (int) $register->location_id, (int) $register->id, $amountMinor);
            }
            $id = DB::table('cash_movements')->insertGetId([
                'cash_session_id' => $sessionId, 'direction' => $direction, 'category' => $category,
                'amount_minor' => $amountMinor, 'source_type' => 'manual_cash_movement',
                'source_id' => random_int(1, PHP_INT_MAX), 'reference' => $reference ? trim($reference) : null,
                'reason' => trim($reason), 'approval_id' => $approvalId, 'operator_id' => $actor->id,
                'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('cash_movements')->where('id', $id)->update(['source_id' => $id]);
            $this->audit->record($actor->id, 'SES', 'cash_movement_recorded', 'cash_movement', $id, [
                'session_id' => $sessionId, 'direction' => $direction, 'category' => $category,
                'amount_minor' => $amountMinor, 'approval_id' => $approvalId,
            ]);

            return $id;
        }, 3);
    }

    /** Opening cash plus confirmed cash in less confirmed cash out (RS 10.3). Card, bank and credit never enter the drawer. */
    public function expected(int $sessionId): int
    {
        $session = DB::table('cash_sessions')->where('id', $sessionId)->first();
        if ($session === null) {
            throw new BusinessRuleException('Cash session not found.', 'cash_session_not_found');
        }
        $in = (int) DB::table('cash_movements')->where('cash_session_id', $sessionId)->where('direction', 'in')->sum('amount_minor');
        $out = (int) DB::table('cash_movements')->where('cash_session_id', $sessionId)->where('direction', 'out')->sum('amount_minor');

        return (int) $session->opening_cash_minor + $in - $out;
    }

    public function count(User $actor, int $sessionId, int $actualMinor, ?string $varianceReason = null): array
    {
        return DB::transaction(function () use ($actor, $sessionId, $actualMinor, $varianceReason): array {
            $session = DB::table('cash_sessions')->where('id', $sessionId)->where('status', 'open')->lockForUpdate()->first();
            if ($session === null || $actualMinor < 0 || (int) $session->cashier_id !== $actor->id) {
                throw new BusinessRuleException('Only the assigned cashier can count an open session.', 'cash_count_not_allowed');
            }
            $expected = $this->expected($sessionId);
            $variance = $actualMinor - $expected;
            $reason = trim((string) $varianceReason);
            if ($variance !== 0 && $reason === '') {
                throw new BusinessRuleException('Explain the drawer shortage or excess before closing.', 'cash_variance_reason_required');
            }
            $reviewRequired = abs($variance) >= $this->varianceThreshold();
            DB::table('cash_session_counts')->insert([
                'cash_session_id' => $sessionId, 'count_role' => 'cashier', 'expected_minor' => $expected,
                'actual_minor' => $actualMinor, 'variance_minor' => $variance, 'reason' => $reason ?: null,
                'counted_by' => $actor->id, 'created_at' => now(),
            ]);
            DB::table('cash_sessions')->where('id', $sessionId)->update([
                'expected_cash_minor' => $expected, 'actual_cash_minor' => $actualMinor,
                'variance_minor' => $variance, 'counted_at' => now(), 'counted_by' => $actor->id,
                'variance_reason' => $reason ?: null, 'variance_review_required' => $reviewRequired, 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'SES', 'cash_session_counted', 'cash_session', $sessionId, [
                'expected_minor' => $expected, 'actual_minor' => $actualMinor, 'variance_minor' => $variance,
            ]);

            return [
                'expected_minor' => $expected, 'actual_minor' => $actualMinor, 'variance_minor' => $variance,
                'review_required' => $reviewRequired,
            ];
        }, 3);
    }

    /**
     * Closes the drawer against further postings and freezes the closing report. A variance at or
     * above the threshold leaves the session flagged for manager review during reconciliation.
     */
    public function close(User $actor, int $sessionId): void
    {
        DB::transaction(function () use ($actor, $sessionId): void {
            $session = DB::table('cash_sessions')->where('id', $sessionId)->where('status', 'open')->lockForUpdate()->first();
            if ($session === null || $session->counted_at === null) {
                throw new BusinessRuleException('Count the open session before closing it.', 'cash_session_not_counted');
            }
            if ((int) $session->cashier_id !== $actor->id && ! $this->authorization->allows($actor, PermissionCode::SessionsReconcile)) {
                throw new BusinessRuleException('Only the session cashier or a manager can close this drawer.', 'cash_session_close_not_allowed');
            }
            if ($this->expected($sessionId) !== (int) $session->expected_cash_minor) {
                throw new BusinessRuleException('Cash moved after the count. Count the drawer again before closing.', 'cash_session_recount_required');
            }
            DB::table('cash_sessions')->where('id', $sessionId)->update([
                'status' => 'closed', 'active_register_key' => null, 'closed_at' => now(),
                'closed_by' => $actor->id, 'updated_at' => now(),
            ]);
            DB::table('cash_sessions')->where('id', $sessionId)->update([
                'closing_summary' => json_encode($this->summary($sessionId), JSON_THROW_ON_ERROR),
            ]);
            $this->audit->record($actor->id, 'SES', 'cash_session_closed', 'cash_session', $sessionId, [
                'variance_minor' => (int) $session->variance_minor,
                'review_required' => (bool) $session->variance_review_required,
            ]);
        }, 3);
    }

    /**
     * Manager reconciliation and custody handover. The cashier's signed count is never rewritten:
     * the reviewer's own count, identity and the custody recipient are stored separately.
     */
    public function reconcile(User $actor, int $sessionId, string $note, ?int $reviewedCashMinor = null, ?int $handoverTo = null, ?string $handoverReference = null, bool $varianceAccepted = false): void
    {
        DB::transaction(function () use ($actor, $sessionId, $note, $reviewedCashMinor, $handoverTo, $handoverReference, $varianceAccepted): void {
            $session = DB::table('cash_sessions')->where('id', $sessionId)->where('status', 'closed')->lockForUpdate()->first();
            if ($session === null || (int) $session->cashier_id === $actor->id
                || ! $this->authorization->allows($actor, PermissionCode::SessionsReconcile)) {
                throw new BusinessRuleException('A different manager must reconcile the closed session.', 'cash_reconciliation_not_allowed');
            }
            if (trim($note) === '') {
                throw new BusinessRuleException('Record the reconciliation note.', 'cash_reconciliation_note_required');
            }
            if ($session->variance_review_required && ! $varianceAccepted) {
                throw new BusinessRuleException('Review and accept the drawer variance before reconciling.', 'cash_variance_review_required');
            }
            if ($handoverTo !== null && ! DB::table('users')->where('id', $handoverTo)->where('active', true)->exists()) {
                throw new BusinessRuleException('Choose an active staff member to receive custody.', 'invalid_custody_recipient');
            }
            if ($reviewedCashMinor !== null) {
                DB::table('cash_session_counts')->insert([
                    'cash_session_id' => $sessionId, 'count_role' => 'reviewer',
                    'expected_minor' => (int) $session->expected_cash_minor, 'actual_minor' => $reviewedCashMinor,
                    'variance_minor' => $reviewedCashMinor - (int) $session->expected_cash_minor,
                    'reason' => trim($note), 'counted_by' => $actor->id, 'created_at' => now(),
                ]);
            }
            DB::table('cash_sessions')->where('id', $sessionId)->update([
                'status' => 'reconciled', 'reconciled_at' => now(), 'reconciled_by' => $actor->id,
                'reconciliation_note' => trim($note), 'reviewed_cash_minor' => $reviewedCashMinor,
                'handover_to' => $handoverTo, 'handover_reference' => $handoverReference ? trim($handoverReference) : null,
                'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'SES', 'cash_session_reconciled', 'cash_session', $sessionId, [
                'note' => trim($note), 'reviewed_cash_minor' => $reviewedCashMinor, 'handover_to' => $handoverTo,
                'variance_accepted' => $varianceAccepted,
            ]);
        }, 3);
    }

    /** Session totals by source, the drawer equation, and non-cash tenders excluded from the drawer. */
    public function summary(int $sessionId): array
    {
        $session = DB::table('cash_sessions')->where('id', $sessionId)->first();
        if ($session === null) {
            throw new BusinessRuleException('Cash session not found.', 'cash_session_not_found');
        }
        $byCategory = DB::table('cash_movements')->where('cash_session_id', $sessionId)
            ->selectRaw('direction, category, COUNT(*) as entries, SUM(amount_minor) as amount_minor')
            ->groupBy('direction', 'category')->orderBy('direction')->orderBy('category')->get()
            ->map(fn ($row): array => [
                'direction' => $row->direction, 'category' => $row->category,
                'label' => self::CATEGORY_LABELS[$row->category] ?? self::CATEGORIES[$row->direction][$row->category] ?? $row->category,
                'entries' => (int) $row->entries, 'amount_minor' => (int) $row->amount_minor,
            ])->all();
        $until = $session->closed_at ?? now();
        $excluded = DB::table('sales_invoice_tenders as receipt')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'receipt.sales_invoice_id')
            ->join('tenders as tender', 'tender.id', '=', 'receipt.tender_id')
            ->where('invoice.register_id', $session->register_id)->where('receipt.recorded_by', $session->cashier_id)
            ->where('tender.type', '!=', 'cash')->whereBetween('receipt.recorded_at', [$session->opened_at, $until])
            ->selectRaw('tender.name, COUNT(*) as entries, SUM(receipt.received_minor) as amount_minor')
            ->groupBy('tender.name')->get()
            ->map(fn ($row): array => ['tender' => $row->name, 'entries' => (int) $row->entries, 'amount_minor' => (int) $row->amount_minor])->all();
        $creditSales = (int) DB::table('sales_invoices')->where('register_id', $session->register_id)
            ->where('posted_by', $session->cashier_id)->whereBetween('posted_at', [$session->opened_at, $until])
            ->whereNotNull('customer_id')->sum('total_minor')
            - (int) DB::table('sales_invoice_tenders as receipt')->join('sales_invoices as invoice', 'invoice.id', '=', 'receipt.sales_invoice_id')
                ->where('invoice.register_id', $session->register_id)->where('invoice.posted_by', $session->cashier_id)
                ->whereBetween('invoice.posted_at', [$session->opened_at, $until])->whereNotNull('invoice.customer_id')
                ->sum('receipt.received_minor');
        $in = array_sum(array_map(fn (array $row): int => $row['direction'] === 'in' ? $row['amount_minor'] : 0, $byCategory));
        $out = array_sum(array_map(fn (array $row): int => $row['direction'] === 'out' ? $row['amount_minor'] : 0, $byCategory));

        return [
            'session_id' => (int) $session->id,
            'register_id' => (int) $session->register_id,
            'opening_cash_minor' => (int) $session->opening_cash_minor,
            'cash_in_minor' => $in,
            'cash_out_minor' => $out,
            'expected_cash_minor' => (int) $session->opening_cash_minor + $in - $out,
            'actual_cash_minor' => $session->actual_cash_minor === null ? null : (int) $session->actual_cash_minor,
            'variance_minor' => $session->variance_minor === null ? null : (int) $session->variance_minor,
            'by_category' => $byCategory,
            'excluded_non_cash' => $excluded,
            'unpaid_credit_minor' => max(0, $creditSales),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function varianceThreshold(): int
    {
        $settings = DB::table('business_settings')->where('id', 1)->first(['cash_variance_threshold_minor', 'approval_threshold_minor']);

        return (int) ($settings?->cash_variance_threshold_minor ?? $settings?->approval_threshold_minor ?? PHP_INT_MAX);
    }

    /** The actor's own open session on a register, used for cash corrections made after an earlier session closed. */
    public function openSessionFor(User $actor, ?int $registerId = null): ?object
    {
        return DB::table('cash_sessions')->where('cashier_id', $actor->id)->where('status', 'open')
            ->when($registerId !== null, fn ($query) => $query->where('register_id', $registerId))
            ->orderByDesc('id')->first();
    }

    private function assignedToRegister(User $actor, int $registerId): bool
    {
        return DB::table('register_staff')->where('user_id', $actor->id)->where('register_id', $registerId)->exists()
            || $this->authorization->allows($actor, PermissionCode::SessionsReconcile);
    }
}
