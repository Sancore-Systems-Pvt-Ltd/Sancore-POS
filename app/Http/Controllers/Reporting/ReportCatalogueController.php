<?php

namespace App\Http\Controllers\Reporting;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class ReportCatalogueController extends Controller
{
    public function __invoke(Request $request): View
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $asOf = $request->query('as_of', $to);
        $reports = [];
        foreach (ReportRegistry::all() as $slug => $definition) {
            $query = match ($definition['mode']) {
                'range' => compact('from', 'to'),
                'as_of' => ['as_of' => $asOf],
                'live' => [],
            };
            $reports[] = [
                'title' => $definition['title'],
                'slug' => $slug,
                'permission' => $definition['permission'],
                'mode' => $definition['mode'],
                'query' => $query,
            ];
        }

        return view('reporting.index', compact('reports', 'from', 'to', 'asOf'));
    }
}
