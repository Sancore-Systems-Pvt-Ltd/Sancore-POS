@extends('layouts.app')
@section('title', 'Connected devices | SanCore POS')
@section('content')
<div id="pos-devices" class="app-page space-y-5">
    <header><p class="app-eyebrow">Settings</p><h1 class="app-page-title">Connected devices</h1>
        <p class="app-page-description">Settings apply to all registers using this browser profile on this site.</p></header>
    <section class="space-y-3 rounded-xl border border-slate-300 p-5">
        <h2 class="text-lg font-bold">Barcode scanner</h2>
        <p>Set the scanner to USB keyboard mode with an Enter suffix. At checkout, press F2 before scanning.</p>
        <p id="scan-status" role="status"></p>
        <form id="test-scan"><label>Test a barcode without adding an item<input class="app-input" autocomplete="off" required id="sample-code"></label></form>
        <output id="scan-result"></output>
    </section>
    <section class="space-y-3 rounded-xl border border-slate-300 p-5">
        <h2 class="text-lg font-bold">Cash drawer</h2>
        <p>Plug the RJ11 cable into the receipt printer’s drawer kick (DK) socket. Confirm the voltage and pin with both manuals. Requires an ESC/POS printer with a dedicated USB serial port (8N1). Drawer position is unavailable.</p>
        <p id="drawer-status" role="status"></p>
        @can('organization.update')
        <label>Drawer kick output
            <select id="kick-pin" class="app-input">
                <option value="2">Pin 2 (output 1)</option>
                <option value="5">Pin 5 (output 2)</option>
            </select>
        </label>
        <label>Open after
            <select id="kick-trigger" class="app-input">
                <option value="all">Every tendered sale, including card</option>
                <option value="cash">Cash and mixed payments with cash</option>
            </select>
        </label>
        <label>Printer baud rate <select id="baud" class="app-input">@foreach([9600,19200,38400,57600,115200] as $speed)<option>{{ $speed }}</option>@endforeach</select></label>
        <div class="flex flex-wrap gap-3">
            <button class="app-button-primary" id="pair">Select printer and enable auto-open</button>
            <button class="app-button-secondary" id="pulse">Test open</button>
            <button class="app-button-secondary" id="disable">Disable auto-open</button>
        </div>
        <p>Reselect the printer to save changes before testing. Disable drawer opening on receipt print in the printer driver to avoid duplicate kicks.</p>
        @endcan
        <output id="drawer-result" role="status"></output>
    </section>
</div>
@endsection
