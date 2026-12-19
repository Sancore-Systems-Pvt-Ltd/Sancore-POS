@extends('layouts.app')

@section('title', 'Business setup')

@section('content')
@php
    $currencies = config('organization.currencies');
    if ($settings->currency && ! isset($currencies[$settings->currency])) {
        $currencies[$settings->currency] = 'Previously saved currency';
    }
    foreach ($currencies as $code => $name) {
        $currencies[$code] = $code . ' — ' . $name;
    }
    $timezones = DateTimeZone::listIdentifiers();
    $timezones = array_combine($timezones, str_replace('_', ' ', $timezones));
    $fields = [
        'business_name' => ['Business name', 'text', true, 'Enter the name to show on business documents.'],
        'email' => ['Business email', 'email', false, 'Enter the public email customers can use to contact the business.'],
        'phone' => ['Phone', 'tel', false, 'Enter the business contact number, including the area or country code.'],
        'address' => ['Address', 'textarea', false, 'Enter the business address to use on documents.'],
        'tax_reference' => ['Tax registration reference', 'text', false, 'Enter the business tax registration number, if applicable.'],
        'reporting_year_start' => ['Reporting year start', 'date', true, 'Choose the first day of the business reporting year.'],
        'document_footer' => ['Document footer', 'textarea', false, 'Enter standard text to print at the bottom of business documents.'],
        'currency' => ['Base currency', $currencies, true, 'Choose the currency the business uses for prices and reporting.'],
        'timezone' => ['Business time zone', $timezones, true, 'Choose the region and city that match your local business time.'],
        'date_format' => ['Date format', ['Y-m-d' => 'YYYY-MM-DD', 'd/m/Y' => 'DD/MM/YYYY', 'm/d/Y' => 'MM/DD/YYYY'], true, 'Choose how dates appear on business screens and documents.'],
        'quantity_precision' => ['Quantity decimal places', 'number', true, 'Choose how many decimal places quantities use, from 0 to 6.'],
        'inventory_start_date' => ['Inventory start date', 'date', true, 'Choose the date inventory tracking begins.'],
        'payment_terms_days' => ['Payment terms in days', 'number', true, 'Enter the default number of days before payment is due. Use 0 for immediate payment.'],
        'tax_basis' => ['Tax basis', ['exclusive' => 'Tax exclusive', 'inclusive' => 'Tax inclusive'], true, 'Choose whether prices exclude or already include tax.'],
        'max_discount_percent' => ['Maximum discount percentage', 'number', true, 'Enter the maximum default discount as a percentage from 0 to 100.'],
        'rounding_increment_minor' => ['Rounding increment in minor currency units', 'number', true, 'Enter the rounding step in the smallest currency unit. Use 1 to round to one minor unit.'],
        'return_window_days' => ['Return window in days', 'number', true, 'Enter the number of days after a purchase that returns are allowed.'],
        'approval_threshold_minor' => ['Approval threshold in minor currency units', 'number', true, 'Enter the approval threshold in the smallest unit of your base currency.'],
        'cash_variance_threshold_minor' => ['Cash drawer variance review threshold in minor units', 'number', false, 'A drawer shortage or excess at or above this amount needs manager review at reconciliation. Leave blank to use the approval threshold.'],
    ];
    $fieldClass = 'app-input';
    $panelClass = 'app-panel scroll-mt-24 p-5 sm:p-6';
    $buttonClass = 'app-button-primary';
@endphp

<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Settings</p><h1 class="app-page-title">Business setup</h1><p class="app-page-description">Configure the business once, then keep daily operational screens focused on selling, stock and cash.</p></div>
        <a href="{{ route('home') }}" class="app-button-secondary">Back to overview</a>
    </header>

    <nav aria-label="Business setup sections" class="sticky top-16 z-20 flex gap-1 overflow-x-auto rounded-2xl border border-slate-200 bg-white/95 p-2 shadow-sm backdrop-blur">
        @foreach([
            ['business', 'Business'], ['locations', 'Locations'], ['registers', 'Registers'],
            ['staff-assignments', 'Staff'], ['tenders', 'Payments'], ['setup-readiness', 'Readiness'],
        ] as [$anchor, $label])
            <a href="#{{ $anchor }}" class="whitespace-nowrap rounded-xl px-3 py-2 text-sm font-bold text-slate-600 transition hover:bg-slate-100 hover:text-slate-950">{{ $label }}</a>
        @endforeach
    </nav>

    <section id="business" class="{{ $panelClass }}">
        <div class="mb-5"><p class="app-eyebrow">Profile & defaults</p><h2 class="app-section-title">Business details</h2><p class="app-help">Used across documents, pricing, reporting and inventory.</p></div>
        <form method="POST" action="{{ route('organization.settings') }}"
              enctype="multipart/form-data" class="space-y-4">
            @csrf
            @method('PATCH')
            <input type="hidden" name="setup_form" value="settings">
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($fields as $name => [$label, $type, $required, $description])
                    @php
                        $value = old('setup_form') === 'settings' ? old($name) : $settings->{$name};
                        $helpId = 'settings-' . $name . '-help';
                    @endphp
                    <x-setup-field :label="$label" :description="$description" :help-id="$helpId">
                        @if (is_array($type))
                            <select name="{{ $name }}" aria-describedby="{{ $helpId }}" class="{{ $fieldClass }}" @required($required)>
                                <option value="">Select an option</option>
                                @foreach ($type as $option => $optionLabel)
                                    <option value="{{ $option }}" @selected($value === $option)>{{ $optionLabel }}</option>
                                @endforeach
                            </select>
                        @elseif ($type === 'textarea')
                            <textarea name="{{ $name }}" aria-describedby="{{ $helpId }}" class="{{ $fieldClass }}">{{ $value }}</textarea>
                        @else
                            <input type="{{ $type }}" name="{{ $name }}" aria-describedby="{{ $helpId }}" class="{{ $fieldClass }}"
                                   value="{{ $value }}" @required($required)
                                   @if ($type === 'number')
                                       min="{{ $name === 'rounding_increment_minor' ? 1 : 0 }}"
                                       step="{{ $name === 'max_discount_percent' ? '0.01' : '1' }}"
                                   @endif>
                        @endif
                    </x-setup-field>
                @endforeach
                <x-setup-field :label="$settings->logo_path ? 'Business logo (uploaded)' : 'Business logo'"
                               description="Upload a JPG, PNG, or WebP image up to 2 MB." help-id="settings-logo-help">
                    <input type="file" name="logo" aria-describedby="settings-logo-help"
                           accept="image/jpeg,image/png,image/webp" class="{{ $fieldClass }}">
                </x-setup-field>
            </div>
            <p class="app-help">Stock valuation uses first in, first out (FIFO).</p>
            <button class="{{ $buttonClass }}">Save settings</button>
        </form>
    </section>

    <section id="locations" class="{{ $panelClass }}">
        <div class="mb-5"><p class="app-eyebrow">Organisation</p><h2 class="app-section-title">Locations</h2><p class="app-help">Stores, warehouses and other places where stock is held.</p></div>
        @foreach ($locations->concat([null]) as $location)
            @php
                $form = 'location-' . ($location?->id ?? 'new');
                $editing = old('setup_form') === $form;
                $active = $editing ? old('active') : ($location?->active ?? true);
            @endphp
            <form method="POST" class="mb-4 grid items-end gap-3 sm:grid-cols-4"
                  action="{{ $location ? route('organization.locations.update', $location->id) : route('organization.locations.store') }}">
                @csrf
                @if ($location)
                    @method('PATCH')
                @endif
                <input type="hidden" name="setup_form" value="{{ $form }}">
                <x-setup-field label="Code" description="Enter a unique location code using letters and digits."
                               :help-id="$form . '-code-help'">
                    <input name="code" aria-describedby="{{ $form }}-code-help" value="{{ $editing ? old('code') : $location?->code }}"
                           maxlength="24" required class="{{ $fieldClass }}">
                </x-setup-field>
                <x-setup-field label="Name" description="Enter the name staff use to identify this location."
                               :help-id="$form . '-name-help'">
                    <input name="name" aria-describedby="{{ $form }}-name-help" value="{{ $editing ? old('name') : $location?->name }}"
                           maxlength="120" required class="{{ $fieldClass }}">
                </x-setup-field>
                <x-setup-field label="Status" description="An inactive location cannot issue document numbers."
                               :help-id="$form . '-active-help'">
                    <select name="active" aria-describedby="{{ $form }}-active-help" class="{{ $fieldClass }}">
                        <option value="1" @selected($active)>Active</option>
                        <option value="0" @selected(! $active)>Inactive</option>
                    </select>
                </x-setup-field>
                <button class="{{ $buttonClass }}">{{ $location ? 'Save location' : 'Add location' }}</button>
            </form>
        @endforeach
    </section>

    <section id="registers" class="{{ $panelClass }}">
        <div class="mb-5"><p class="app-eyebrow">Checkout</p><h2 class="app-section-title">Registers</h2><p class="app-help">Numbering, receipts and checkout availability for each counter.</p></div>
        @if ($locations->isEmpty())
            <p>Add a location to create a register.</p>
        @else
            @foreach ($registers->concat([null]) as $register)
                @php
                    $form = 'register-' . ($register?->id ?? 'new');
                    $editing = old('setup_form') === $form;
                    $active = $editing ? old('active') : ($register?->active ?? true);
                    $locationId = $editing ? old('location_id') : $register?->location_id;
                @endphp
                <form method="POST" class="mt-4 grid items-end gap-3 border-t pt-4 sm:grid-cols-3"
                      action="{{ $register ? route('organization.registers.update', $register->id) : route('organization.registers.store') }}">
                    @csrf
                    @if ($register)
                        @method('PATCH')
                    @endif
                    <input type="hidden" name="setup_form" value="{{ $form }}">
                    <x-setup-field label="Location" description="Choose the location where this register operates."
                                   :help-id="$form . '-location-help'">
                        <select name="location_id" aria-describedby="{{ $form }}-location-help" required class="{{ $fieldClass }}">
                            @foreach ($locations as $location)
                                <option value="{{ $location->id }}" @selected($locationId == $location->id)>
                                    {{ $location->name }}
                                </option>
                            @endforeach
                        </select>
                    </x-setup-field>
                    @foreach ([
                        'code' => ['Register code', 24, true, 'Enter a code unique within this location using letters and digits.'],
                        'name' => ['Register name', 120, true, 'Enter the name staff use to identify this register.'],
                        'receipt_header' => ['Receipt header', 500, false, 'Enter text to appear at the top of this register’s receipts.'],
                        'receipt_footer' => ['Receipt footer', 500, false, 'Enter text to appear at the bottom of this register’s receipts.'],
                    ] as $name => [$label, $length, $required, $description])
                        <x-setup-field :label="$label" :description="$description" :help-id="$form . '-' . $name . '-help'">
                            <input name="{{ $name }}" aria-describedby="{{ $form }}-{{ $name }}-help"
                                   value="{{ $editing ? old($name) : $register?->{$name} }}"
                                   maxlength="{{ $length }}" @required($required) class="{{ $fieldClass }}">
                        </x-setup-field>
                    @endforeach
                    <x-setup-field label="Document number prefix" description="Optional. Use up to 12 letters or digits. New documents use this prefix and the register’s existing counter."
                                   :help-id="$form . '-number-prefix-help'">
                        <input name="number_prefix" aria-describedby="{{ $form }}-number-prefix-help" maxlength="12"
                               value="{{ $editing ? old('number_prefix') : $register?->number_prefix }}" class="{{ $fieldClass }}">
                    </x-setup-field>
                    <x-setup-field label="Starting document number" description="Choose the first number for each document type. This setting locks after the register issues a number."
                                   :help-id="$form . '-first-number-help'">
                        <input name="first_document_number" type="number" required min="1" max="999999999" step="1"
                               aria-describedby="{{ $form }}-first-number-help"
                               value="{{ $editing ? old('first_document_number', 1) : ($register?->first_document_number ?? 1) }}" class="{{ $fieldClass }}">
                    </x-setup-field>
                    <x-setup-field label="Status" description="An inactive register cannot issue document numbers."
                                   :help-id="$form . '-active-help'">
                        <select name="active" aria-describedby="{{ $form }}-active-help" class="{{ $fieldClass }}">
                            <option value="1" @selected($active)>Active</option>
                            <option value="0" @selected(! $active)>Inactive</option>
                        </select>
                    </x-setup-field>
                    <button class="{{ $buttonClass }}">{{ $register ? 'Save register' : 'Add register' }}</button>
                </form>
            @endforeach
        @endif
    </section>

    @can('identity.scopes.assign')
    <section id="staff-assignments" class="{{ $panelClass }}">
        <div class="mb-4"><p class="app-eyebrow">Access scope</p><h2 class="app-section-title">Staff assignments</h2></div>
        @if ($staff->isEmpty() || $locations->isEmpty())
            <p>Add a location and an existing staff account to create an assignment.</p>
        @else
            <p class="mb-4 text-sm text-gray-700">Assign a staff member to a location before assigning them to one of its registers. Removing a location assignment also removes that staff member’s register assignments there.</p>
            <div class="grid gap-6 md:grid-cols-2">
                @include('organization.assignment-list', [
                    'label' => 'Location',
                    'targetField' => 'location_id',
                    'targets' => $locations->keyBy('id'),
                    'assignments' => $locationStaff,
                ])
                @include('organization.assignment-list', [
                    'label' => 'Register',
                    'targetField' => 'register_id',
                    'targets' => $registers->keyBy('id'),
                    'assignments' => $registerStaff,
                ])
            </div>
        @endif
    </section>
    @endcan

    @include('organization.tenders')

    <section id="setup-readiness" class="{{ $panelClass }}">
        <div class="mb-4"><p class="app-eyebrow">Launch checklist</p><h2 class="app-section-title">Setup readiness</h2></div>
        <ul class="list-disc space-y-1 pl-5">
            <li>Business settings — {{ $settings->business_name ? 'Saved' : 'Pending' }}</li>
            <li>Active register at an active location — {{ $hasActiveRegister ? 'Configured' : 'Pending' }}</li>
            <li>Staff assigned to an active register — {{ $hasActiveRegisterAssignment ? 'Configured' : 'Pending' }}</li>
            <li>Cashier role assigned at an active register — {{ $hasAssignedCashier ? 'Configured' : 'Pending' }}</li>
            <li>Opening stock — {{ $hasOpeningStock ? 'Posted' : 'Pending' }}</li>
            <li>Payment methods — {{ $tenders->contains('active', true) ? 'Configured' : 'Pending' }}</li>
            <li>Receipt printing — {{ $hasActiveRegister && $verifiedRegisters->count() === $activeRegisters->count() ? 'Verified' : 'Pending' }}</li>
            <li>Reconciled sample transaction — {{ $hasReconciledSale ? 'Verified' : 'Pending' }}</li>
        </ul>
        @can('identity.roles.assign')
        @if ($staff->isNotEmpty())
            <form method="POST" action="{{ route('organization.cashier-role') }}" class="mt-5 grid items-end gap-3 sm:grid-cols-4">
                @csrf
                    <x-setup-field label="Staff member" description="Choose the account whose role you want to change." help-id="cashier-user-help">
                    <select name="user_id" required aria-describedby="cashier-user-help" class="{{ $fieldClass }}">
                        <option value="">Choose a staff member</option>
                        @foreach ($staff as $user)
                            <option value="{{ $user->id }}">{{ $user->name }}{{ in_array($user->id, $managerIds) ? ' · Store manager' : '' }}{{ in_array($user->id, $cashierIds) ? ' · Cashier' : '' }}</option>
                        @endforeach
                    </select>
                </x-setup-field>
                <x-setup-field label="Role" description="Cashiers post at assigned registers. Store managers can manage setup for the business." help-id="staff-role-help">
                    <select name="role" aria-describedby="staff-role-help" class="{{ $fieldClass }}">
                        <option value="cashier">Cashier</option>
                        @can('administer-organization')
                            <option value="store_manager">Store manager</option>
                        @endcan
                    </select>
                </x-setup-field>
                <x-setup-field label="Action" description="Grant or remove the selected role." help-id="cashier-role-help">
                    <select name="enabled" aria-describedby="cashier-role-help" class="{{ $fieldClass }}">
                        <option value="1">Grant role</option>
                        <option value="0">Remove role</option>
                    </select>
                </x-setup-field>
                <button class="{{ $buttonClass }}">Save role</button>
            </form>
        @endif
        @endcan
        <p class="mt-5"><a href="{{ route('setup-sales.show') }}" class="font-medium underline">Open stock and sample sale verification</a></p>
        @if ($settings->business_name && $hasActiveRegister)
            <h3 class="mt-5 font-semibold">Test receipt printing</h3>
            <ul class="mt-2 space-y-2">
                @foreach ($activeRegisters as $register)
                    <li class="flex flex-wrap items-center gap-x-4 gap-y-1">
                        <a class="font-medium text-gray-900 underline" href="{{ route('organization.test-receipt.show', $register->id) }}">
                            Open test receipt for {{ $register->name }} ({{ $register->code }})
                        </a>
                        <span>{{ $verifiedRegisters->has($register->id) ? 'Verified' : 'Pending' }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section id="activity" class="{{ $panelClass }}">
        <div class="mb-4"><p class="app-eyebrow">Audit</p><h2 class="app-section-title">Recent setup activity</h2></div>
        @if ($auditEvents->isEmpty())
            <p>No setup activity has been recorded yet.</p>
        @else
            <ul class="divide-y divide-gray-200">
                @foreach ($auditEvents as $event)
                    <li class="py-2">
                        {{ $staff->get($event->actor_id)?->name ?? ('User ' . $event->actor_id) }}
                        · {{ str_replace('_', ' ', $event->action) }}
                        · {{ str_replace('_', ' ', $event->subject_type) }} #{{ $event->subject_id }}
                        · {{ $event->created_at }}
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
