<?php

namespace App\Domain\Sessions\Actions;

use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;

final class CashSessionService
{
    public function __construct(private readonly OperationsAudit $audit) {}

    public function open(User $actor, int $registerId, int $openingCashMinor): int
    {
        return DB::transaction(function () use ($actor, $registerId, $openingCashMinor): int {
            $register = DB::table('registers')->where('id', $registerId)->where('active', true)->lockForUpdate()->first();
            if ($register === null || $openingCashMinor < 0 || ! $this->assignedToRegister($actor->id, $registerId)) {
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

    public function recordMovement(User $actor, int $sessionId, string $direction, string $category, int $amountMinor, string $reason, ?string $reference = null, ?int $approvalId = null): int
    {
        return DB::transaction(function () use ($actor, $sessionId, $direction, $category, $amountMinor, $reason, $reference, $approvalId): int {
            $session = DB::table('cash_sessions')->where('id', $sessionId)->where('status', 'open')->lockForUpdate()->first();
            if ($session === null || ! in_array($direction, ['in', 'out'], true) || $amountMinor < 1 || trim($reason) === '') {
                throw new BusinessRuleException('The cash movement is invalid or the session is closed.', 'invalid_cash_movement');
            }
            $threshold = (int) (DB::table('business_settings')->where('id', 1)->value('approval_threshold_minor') ?? PHP_INT_MAX);
            if ($amountMinor >= $threshold && ! $this->approved($approvalId)) {
                throw new BusinessRuleException('This cash movement requires an approved exception.', 'cash_movement_approval_required');
            }
            $id = DB::table('cash_movements')->insertGetId([
                'cash_session_id' => $sessionId, 'direction' => $direction, 'category' => $category,
                'amount_minor' => $amountMinor, 'source_type' => 'manual_cash_movement',
                'source_id' => random_int(1, PHP_INT_MAX), 'reference' => $reference,
                'reason' => trim($reason), 'approval_id' => $approvalId, 'operator_id' => $actor->id,
                'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('cash_movements')->where('id', $id)->update(['source_id' => $id]);
            $this->audit->record($actor->id, 'SES', 'cash_movement_recorded', 'cash_movement', $id, [
                'session_id' => $sessionId, 'direction' => $direction, 'amount_minor' => $amountMinor,
            ]);

            return $id;
        }, 3);
    }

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
            if ($variance !== 0 && trim((string) $varianceReason) === '') {
                throw new BusinessRuleException('Explain the drawer variance before closing.', 'cash_variance_reason_required');
            }
            DB::table('cash_sessions')->where('id', $sessionId)->update([
                'expected_cash_minor' => $expected, 'actual_cash_minor' => $actualMinor,
                'variance_minor' => $variance, 'counted_at' => now(), 'counted_by' => $actor->id,
                'variance_reason' => trim((string) $varianceReason) ?: null, 'updated_at' => now(),
            ]);

            return ['expected_minor' => $expected, 'actual_minor' => $actualMinor, 'variance_minor' => $variance];
        }, 3);
    }

    public function close(User $actor, int $sessionId): void
    {
        DB::transaction(function () use ($actor, $sessionId): void {
            $session = DB::table('cash_sessions')->where('id', $sessionId)->where('status', 'open')->lockForUpdate()->first();
            if ($session === null || $session->counted_at === null) {
                throw new BusinessRuleException('Count the open session before closing it.', 'cash_session_not_counted');
            }
            $threshold = (int) (DB::table('business_settings')->where('id', 1)->value('approval_threshold_minor') ?? PHP_INT_MAX);
            if (abs((int) $session->variance_minor) >= $threshold && ! $this->isManager($actor->id)) {
                throw new BusinessRuleException('A manager must close a session with this variance.', 'cash_variance_review_required');
            }
            DB::table('cash_sessions')->where('id', $sessionId)->update([
                'status' => 'closed', 'active_register_key' => null, 'closed_at' => now(),
                'closed_by' => $actor->id, 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'SES', 'cash_session_closed', 'cash_session', $sessionId, [
                'variance_minor' => (int) $session->variance_minor,
            ]);
        }, 3);
    }

    public function reconcile(User $actor, int $sessionId, string $note): void
    {
        DB::transaction(function () use ($actor, $sessionId, $note): void {
            $session = DB::table('cash_sessions')->where('id', $sessionId)->where('status', 'closed')->lockForUpdate()->first();
            if ($session === null || ! $this->isManager($actor->id) || (int) $session->cashier_id === $actor->id) {
                throw new BusinessRuleException('A different manager must reconcile the closed session.', 'cash_reconciliation_not_allowed');
            }
            DB::table('cash_sessions')->where('id', $sessionId)->update([
                'status' => 'reconciled', 'reconciled_at' => now(), 'reconciled_by' => $actor->id,
                'reconciliation_note' => trim($note), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'SES', 'cash_session_reconciled', 'cash_session', $sessionId, ['note' => trim($note)]);
        }, 3);
    }

    private function assignedToRegister(int $userId, int $registerId): bool
    {
        return DB::table('register_staff')->where('user_id', $userId)->where('register_id', $registerId)->exists()
            || $this->isManager($userId);
    }

    private function isManager(int $userId): bool
    {
        return DB::table('role_assignments as assignment')->join('roles as role', 'role.id', '=', 'assignment.role_id')
            ->where('assignment.user_id', $userId)->whereIn('role.code', ['administrator', 'store_manager'])->exists();
    }

    private function approved(?int $approvalId): bool
    {
        return $approvalId !== null && DB::table('approvals')->where('id', $approvalId)->where('status', 'approved')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }
}
