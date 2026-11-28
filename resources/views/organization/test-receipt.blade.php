@extends('layouts.app')

@section('title', 'Test receipt')

@section('content')
    <div class="mx-auto max-w-xl space-y-5 px-6 py-8 print:max-w-none print:p-0">
        <div class="print:hidden">
            <a href="{{ route('organization.show') }}#setup-readiness" class="underline">Back to setup readiness</a>
            <h1 class="mt-4 text-2xl font-bold">Test receipt printing</h1>
            <p class="mt-2">Print the preview using the browser’s Print command, then check the output before confirming.</p>
        </div>

        <article class="mx-auto max-w-[72mm] space-y-3 rounded border bg-white px-4 py-5 font-mono text-sm break-words print:rounded-none print:border-0 print:p-0">
            <p class="text-center font-bold">TEST RECEIPT</p>
            <p class="text-center">Setup verification only</p>
            <p class="font-bold">{{ $settings->business_name }}</p>
            <p>{{ $location->name }} / {{ $register->name }} ({{ $register->code }})</p>
            @if ($register->receipt_header)
                <p class="whitespace-pre-wrap">{{ $register->receipt_header }}</p>
            @endif
            <p class="border-y border-dashed py-2">Printer alignment check</p>
            @if ($register->receipt_footer)
                <p class="whitespace-pre-wrap">{{ $register->receipt_footer }}</p>
            @endif
            @if ($settings->document_footer)
                <p class="whitespace-pre-wrap">{{ $settings->document_footer }}</p>
            @endif
        </article>

        <form method="POST" action="{{ route('organization.test-receipt.store', $register->id) }}"
              class="space-y-4 print:hidden">
            @csrf
            <input type="hidden" name="configuration_hash" value="{{ $configurationHash }}">
            <label class="flex items-start gap-2">
                <input class="mt-1" type="checkbox" name="printed" value="1" required>
                <span>I printed the test receipt and checked that the business details, header, and footer are legible.</span>
            </label>
            <button class="rounded bg-gray-900 px-4 py-2 text-white">Confirm print test</button>
        </form>
    </div>
@endsection
