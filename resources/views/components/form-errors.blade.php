@props(['field' => null])
@if($field !== null)
    @error($field)<p {{ $attributes->class('mt-1 text-sm font-semibold text-red-700 dark:text-red-300') }} role="alert">{{ $message }}</p>@enderror
@elseif($errors->has('business'))
    <div {{ $attributes->class('rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900 dark:border-red-900 dark:bg-red-950/50 dark:text-red-200') }} role="alert">
        <strong>Action not completed.</strong> {{ $errors->first('business') }}
    </div>
@endif
