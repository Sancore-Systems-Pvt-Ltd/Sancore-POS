<?php

namespace App\Http\Controllers\Parties;

use App\Domain\Parties\Queries\CustomerDirectory;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Customer lookup by name or mobile, with past receipts and purchase history. */
final class CustomerHistoryController extends Controller
{
    public function index(Request $request, CustomerDirectory $directory): View
    {
        $search = trim((string) ($request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:120']])['q'] ?? ''));

        return view('customers.index', ['customers' => $directory->paginate($search), 'search' => $search]);
    }

    public function show(int $customer, CustomerDirectory $directory): View
    {
        $profile = $directory->find($customer);
        abort_if($profile === null, 404);

        return view('customers.show', ['customer' => $profile, 'invoices' => $directory->history($customer)]);
    }
}
