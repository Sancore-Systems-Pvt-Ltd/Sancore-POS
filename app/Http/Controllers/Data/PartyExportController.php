<?php

namespace App\Http\Controllers\Data;

use App\Http\Controllers\Controller;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PartyExportController extends Controller
{
    public function __invoke(Request $request, OperationsAudit $audit): StreamedResponse
    {
        $party = $request->validate(['party' => ['required', 'in:customer,supplier']])['party'];
        $audit->record($request->user()->id, 'DAT', 'party_exported', 'export', 0, ['party' => $party]);

        return response()->streamDownload(function () use ($party): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['id', 'account_number', 'display_name', 'active']);
            $table = $party === 'customer' ? 'customers' : 'suppliers';
            $name = $party === 'customer' ? 'account_number' : 'code';
            DB::table($table.' as account')->leftJoin('parties as party', 'party.id', '=', 'account.party_id')
                ->orderBy('account.id')->select(['account.id', 'account.'.$name.' as account_number', 'party.display_name', 'account.active'])
                ->chunk(500, function ($rows) use ($output): void {
                    foreach ($rows as $row) {
                        $displayName = $row->display_name ?? '';
                        $safeName = preg_match('/^[=+\-@\t\r]/', $displayName) ? "'".$displayName : $displayName;
                        fputcsv($output, [$row->id, $row->account_number, $safeName, (int) $row->active]);
                    }
                });
            fclose($output);
        }, $party.'-records.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
