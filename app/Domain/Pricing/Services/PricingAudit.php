<?php

namespace App\Domain\Pricing\Services;

use App\Shared\Support\AuditRedactor;
use Illuminate\Support\Facades\DB;

final class PricingAudit
{
    public function record(?int $actorId, string $action, string $subjectType, int $subjectId, array $details = []): void
    {
        DB::table('pricing_audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'details' => AuditRedactor::encode($details),
            'created_at' => now(),
        ]);
    }
}
