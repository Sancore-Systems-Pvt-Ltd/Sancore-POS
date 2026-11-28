<section id="tenders" class="{{ $panelClass }}">
    <h2 class="mb-2 text-xl font-semibold">Payment methods</h2>
    <p class="mb-4 text-sm text-gray-700">Configure the tender labels you plan to use at checkout.</p>
    @foreach ($tenders->concat([null]) as $tender)
        @php
            $form = 'tender-' . ($tender?->id ?? 'new');
            $editing = old('setup_form') === $form;
            $type = $editing ? old('type') : $tender?->type;
            $active = $editing ? old('active') : ($tender?->active ?? true);
        @endphp
        <form method="POST" class="mb-4 grid items-end gap-3 sm:grid-cols-5"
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
