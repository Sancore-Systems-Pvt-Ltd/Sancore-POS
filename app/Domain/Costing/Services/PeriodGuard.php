<?php

namespace App\Domain\Costing\Services;

use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class PeriodGuard
{
    public function assertOpen(string $date): void
    {
        if (DB::table('reporting_periods')->where('status', 'closed')
            ->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date)->exists()) {
            throw new BusinessRuleException('Stock and cost cannot be posted into a closed reporting period.', 'closed_period_posting');
        }
    }
}
