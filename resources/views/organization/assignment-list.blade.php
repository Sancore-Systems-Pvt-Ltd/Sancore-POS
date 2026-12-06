<div>
    <h3 class="font-bold text-slate-900">{{ $label }} assignments</h3>
    @if ($targets->isEmpty())
        <p class="mt-2 text-sm text-gray-700">Add a register to assign staff to it.</p>
    @else
        <form method="POST" action="{{ route('organization.staff-assignments') }}" class="mt-3 grid gap-3">
            @csrf
            <x-setup-field label="Staff member" description="Choose an existing user account."
                           :help-id="$targetField . '-user-help'">
                <select name="user_id" aria-describedby="{{ $targetField }}-user-help" required class="{{ $fieldClass }}">
                    <option value="">Choose a staff member</option>
                    @foreach ($staff as $user)
                        <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->email }})</option>
                    @endforeach
                </select>
            </x-setup-field>
            <x-setup-field :label="$label" description="Choose where to assign this staff member."
                           :help-id="$targetField . '-target-help'">
                <select name="{{ $targetField }}" aria-describedby="{{ $targetField }}-target-help" required class="{{ $fieldClass }}">
                    <option value="">Choose a {{ strtolower($label) }}</option>
                    @foreach ($targets as $target)
                        <option value="{{ $target->id }}">
                            @if ($targetField === 'register_id')
                                {{ $locations->firstWhere('id', $target->location_id)?->name }} /
                            @endif
                            {{ $target->name }} ({{ $target->code }})
                        </option>
                    @endforeach
                </select>
            </x-setup-field>
            <button class="{{ $buttonClass }} justify-self-start">Assign {{ strtolower($label) }}</button>
        </form>
        <ul class="mt-4 divide-y divide-slate-100 rounded-xl border border-slate-200 px-3">
            @foreach ($assignments as $assignment)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span class="text-sm">{{ $staff->get($assignment->user_id)?->name }} — {{ $targets->get($assignment->{$targetField})?->name }}</span>
                    <form method="POST" action="{{ route('organization.staff-assignments') }}">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="user_id" value="{{ $assignment->user_id }}">
                        <input type="hidden" name="{{ $targetField }}" value="{{ $assignment->{$targetField} }}">
                        <button class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                                aria-label="Remove {{ $staff->get($assignment->user_id)?->name }} from {{ $targets->get($assignment->{$targetField})?->name }}">Remove</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
</div>
