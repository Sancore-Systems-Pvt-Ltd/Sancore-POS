<section id="tenders" class="{{ $panelClass }}">
    <div class="mb-5"><p class="app-eyebrow">Checkout</p><h2 class="app-section-title">Payment methods</h2><p class="app-help">Configure tender labels, settlement accounts and evidence requirements.</p></div>
    @foreach ($tenders->concat([null]) as $tender)
        @php
            $form = 'tender-' . ($tender?->id ?? 'new');
            $editing = old('setup_form') === $form;
            $type = $editing ? old('type') : $tender?->type;
            $active = $editing ? old('active') : ($tender?->active ?? true);
        @endphp
        <form method="POST" class="mb-4 grid items-end gap-3 sm:grid-cols-4 xl:grid-cols-8"
              action="{{ $tender ? route('organization.tenders.update', $tender->id) : route('organization.tenders.store') }}">
            @csrf
            @if ($tender)
                @method('PATCH')
            @endif
            <input type="hidden" name="setup_form" value="{{ $form }}">
            <x-setup-field label="Code" description="Enter a unique code using letters and digits." :help-id="$form . '-code-help'">
                <input name="code" aria-describedby="{{ $form }}-code-help" value="{{ $editing ? old('code') : $tender?->code }}"
                       maxlength="24" required class="{{ $fieldClass }}">
            </x-setup-field>
            <x-setup-field label="Name" description="Enter the label staff use to identify this payment method." :help-id="$form . '-name-help'">
                <input name="name" aria-describedby="{{ $form }}-name-help" value="{{ $editing ? old('name') : $tender?->name }}"
                       maxlength="80" required class="{{ $fieldClass }}">
            </x-setup-field>
            <x-setup-field label="Type" description="Choose how the customer pays." :help-id="$form . '-type-help'">
                <select name="type" aria-describedby="{{ $form }}-type-help" required class="{{ $fieldClass }}">
                    <option value="">Select type</option>
                    @foreach (config('organization.tender_types') as $value => $label)
                        <option value="{{ $value }}" @selected($type === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </x-setup-field>
            <x-setup-field label="Receiving account" description="Select the cash, card, or bank account changed by this tender." :help-id="$form . '-account-help'">
                <select name="payment_account_id" aria-describedby="{{ $form }}-account-help" required class="{{ $fieldClass }}">
                    <option value="">Select account</option>
                    @foreach($paymentAccounts as $account)
                        <option value="{{ $account->id }}" @selected((int) ($editing ? old('payment_account_id') : $tender?->payment_account_id) === $account->id)>{{ $account->name }}</option>
                    @endforeach
                </select>
            </x-setup-field>
            <x-setup-field label="Evidence" description="Require an external reference for manual payments." :help-id="$form . '-reference-help'">
                <select name="reference_required" aria-describedby="{{ $form }}-reference-help" class="{{ $fieldClass }}">
                    <option value="1" @selected((bool) ($editing ? old('reference_required') : $tender?->reference_required))>Required</option>
                    <option value="0" @selected(!(bool) ($editing ? old('reference_required') : ($tender?->reference_required ?? false)))>Optional</option>
                </select>
            </x-setup-field>
            <x-setup-field label="Register use" description="Control whether cashiers may select this tender." :help-id="$form . '-register-help'">
                <select name="register_enabled" aria-describedby="{{ $form }}-register-help" class="{{ $fieldClass }}">
                    <option value="1" @selected((bool) ($editing ? old('register_enabled') : ($tender?->register_enabled ?? true)))>Allowed</option>
                    <option value="0" @selected(!(bool) ($editing ? old('register_enabled') : ($tender?->register_enabled ?? true)))>Back office only</option>
                </select>
            </x-setup-field>
            <x-setup-field label="Status" description="Use Active for a payment method you plan to use." :help-id="$form . '-active-help'">
                <select name="active" aria-describedby="{{ $form }}-active-help" class="{{ $fieldClass }}">
                    <option value="1" @selected($active)>Active</option>
                    <option value="0" @selected(! $active)>Inactive</option>
                </select>
            </x-setup-field>
            <button class="{{ $buttonClass }}">{{ $tender ? 'Save method' : 'Add method' }}</button>
        </form>
    @endforeach
</section>
