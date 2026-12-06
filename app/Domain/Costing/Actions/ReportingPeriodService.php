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
                'closing_note' => trim($note), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'VAL', 'reporting_period_closed', 'reporting_period', $periodId, [
                'note' => trim($note), 'reconciliation' => $reconciliation,
            ]);

            return $reconciliation;
        }, 3);
    }
}
