<?php

namespace App\Domain\Costing\Actions;

use App\Domain\Costing\Services\InventoryValuation;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;

/**
 * Reporting periods for stock and cost. Once closed, PeriodGuard blocks every stock and cost
 * posting dated inside the period. Closing records the reconciled valuation in the audit trail.
 */
final class ReportingPeriodService
{
    public function __construct(
        private readonly InventoryValuation $valuation,
        private readonly OperationsAudit $audit,
    ) {}

    public function create(User $actor, array $data): int
    {
        $starts = (string) $data['starts_on'];
        $ends = (string) $data['ends_on'];
        if ($ends < $starts) {
            throw new BusinessRuleException('The period must end on or after its start date.', 'invalid_period_dates');
        }

        return DB::transaction(function () use ($actor, $data, $starts, $ends): int {
            if (DB::table('reporting_periods')->lockForUpdate()
                ->whereDate('starts_on', '<=', $ends)->whereDate('ends_on', '>=', $starts)->exists()) {
                throw new BusinessRuleException('This period overlaps an existing reporting period.', 'period_overlap');
            }
            $id = DB::table('reporting_periods')->insertGetId([
                'name' => trim((string) ($data['name'] ?? '')) ?: $starts.' to '.$ends,
                'starts_on' => $starts, 'ends_on' => $ends, 'status' => 'open',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'VAL', 'reporting_period_created', 'reporting_period', $id, [
                'starts_on' => $starts, 'ends_on' => $ends,
            ]);

            return $id;
        }, 3);
    }

    /** @return array<string, int> the reconciliation recorded at close */
    public function close(User $actor, int $periodId, string $note): array
    {
        if (trim($note) === '') {
            throw new BusinessRuleException('Record a closing note for the period.', 'period_note_required');
        }

        return DB::transaction(function () use ($actor, $periodId, $note): array {
            $period = DB::table('reporting_periods')->where('id', $periodId)->lockForUpdate()->first();
            abort_if($period === null, 404);
            if ($period->status === 'closed') {
                throw new BusinessRuleException('This period is already closed.', 'period_already_closed');
            }
            if ((string) $period->ends_on >= now()->toDateString()) {
                throw new BusinessRuleException('A period can be closed only after its last day has passed.', 'period_not_ended');
            }
            if (DB::table('reporting_periods')->where('status', 'open')->whereDate('ends_on', '<', $period->starts_on)->exists()) {
                throw new BusinessRuleException('Close earlier reporting periods first.', 'earlier_period_open');
            }
            $locations = DB::table('locations')->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $reconciliation = $this->valuation->reconcile($locations, (string) $period->starts_on, (string) $period->ends_on);
            DB::table('reporting_periods')->where('id', $periodId)->update([
                'status' => 'closed', 'closed_by' => $actor->id, 'closed_at' => now(),
                'closing_note' => trim($note), 'revaluation_required' => false, 'updated_at' => now(),
            ]);
            $details = ['note' => trim($note), 'reconciliation' => $reconciliation];
            if ((int) $period->reopen_count > 0) {
                $previous = $this->previousClosingValue($periodId);
                $details['reclosed_after_reopen'] = true;
                $details['before'] = ['closing_value_minor' => $previous];
                $details['after'] = ['closing_value_minor' => $reconciliation['closing']];
            }
            $this->audit->record($actor->id, 'VAL', 'reporting_period_closed', 'reporting_period', $periodId, $details);

            return $reconciliation;
        }, 3);
    }

    /**
     * FR-ADM-05 / FR-VAL-04: only an authorised administrator may reopen a closed period, with a reason.
     * Later closed periods must be reopened first so closings stay in sequence. Valuation is rebuilt from
     * dated events, so figures recalculate automatically; the period stays flagged until it is closed again.
     */
    public function reopen(User $actor, int $periodId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new BusinessRuleException('Record why the period is being reopened.', 'period_reason_required');
        }

        DB::transaction(function () use ($actor, $periodId, $reason): void {
            $period = DB::table('reporting_periods')->where('id', $periodId)->lockForUpdate()->first();
            abort_if($period === null, 404);
            if ($period->status !== 'closed') {
                throw new BusinessRuleException('Only a closed period can be reopened.', 'period_not_closed');
            }
            if (DB::table('reporting_periods')->where('status', 'closed')->whereDate('starts_on', '>', $period->ends_on)->exists()) {
                throw new BusinessRuleException('Reopen later closed periods first.', 'later_period_closed');
            }
            DB::table('reporting_periods')->where('id', $periodId)->update([
                'status' => 'open', 'reopened_by' => $actor->id, 'reopened_at' => now(), 'reopen_reason' => trim($reason),
                'reopen_count' => (int) $period->reopen_count + 1, 'revaluation_required' => true, 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'VAL', 'reporting_period_reopened', 'reporting_period', $periodId, [
                'reason' => trim($reason), 'starts_on' => $period->starts_on, 'ends_on' => $period->ends_on,
                'before' => ['status' => 'closed', 'closed_at' => $period->closed_at, 'closed_by' => $period->closed_by],
                'after' => ['status' => 'open'],
            ]);
        }, 3);
    }

    private function previousClosingValue(int $periodId): ?int
    {
        $details = DB::table('operations_audit_events')->where('action', 'reporting_period_closed')
            ->where('subject_type', 'reporting_period')->where('subject_id', $periodId)->latest('id')->value('details');
        $closing = json_decode((string) $details, true)['reconciliation']['closing'] ?? null;

        return $closing === null ? null : (int) $closing;
    }
}
