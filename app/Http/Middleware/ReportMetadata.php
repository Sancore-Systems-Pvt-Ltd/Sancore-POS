<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ReportMetadata
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->is('reports/*') || ! $response instanceof JsonResponse || $response->status() !== 200) {
            return $response;
        }
        $data = $response->getData(true);
        $data['currency'] ??= DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR';
        $data['generated_at'] ??= now()->toIso8601String();
        $data['filters'] = $request->query();
        $data['cutoff'] = $data['as_of'] ?? $data['to'] ?? now()->toDateString();
        $response->setData($data);

        return $response;
    }
}
