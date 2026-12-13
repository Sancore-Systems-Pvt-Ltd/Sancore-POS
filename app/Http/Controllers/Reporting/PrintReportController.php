<?php

namespace App\Http\Controllers\Reporting;

use App\Http\Controllers\Controller;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PrintReportController extends Controller
{
    public function __invoke(Request $request, string $report, OperationsAudit $audit): Response
    {
        $definition = ReportRegistry::resolve($report, $request->user());
        $payload = ReportRegistry::execute($report, $request);
        $audit->record($request->user()->id, 'REP', 'report_printed', 'report', 0, ['report' => $report]);
        $escape = fn ($value): string => htmlspecialchars((string) (is_array($value) ? json_encode($value) : $value), ENT_QUOTES, 'UTF-8');
        $rows = ReportRegistry::extractRows($payload);
        $columns = $rows === [] ? [] : array_keys($rows[0]);
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>'.$escape($definition['title']).'</title>'
            .'<style>body{font:12px Arial;margin:24px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:5px;text-align:left}h1{font-size:20px}@media print{button{display:none}}</style>'
            .'</head><body><button onclick="window.print()">Print or save as PDF</button><h1>'.$escape($definition['title']).'</h1>'
            .'<p>Basis '.$escape($payload['basis'] ?? $report).'</p>'
            .'<p>Cutoff '.$escape($payload['as_of'] ?? $payload['to'] ?? now()->toDateString()).'</p>'
            .'<p>Filters '.$escape($request->query()).'</p>'
            .'<p>Currency '.$escape($payload['currency'] ?? ReportRegistry::currency()).'</p>'
            .'<p>Generated '.$escape($payload['generated_at'] ?? now()->toIso8601String()).'</p><table><thead><tr>';
        foreach ($columns as $column) {
            $html .= '<th>'.$escape($column).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $column) {
                $value = $row[$column] ?? '';
                $html .= $column === 'document_url' && is_string($value) && $value !== ''
                    ? '<td><a href="'.$escape($value).'">Open document</a></td>'
                    : '<td>'.$escape($value).'</td>';
            }
            $html .= '</tr>';
        }

        return response($html.'</tbody></table></body></html>')->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
