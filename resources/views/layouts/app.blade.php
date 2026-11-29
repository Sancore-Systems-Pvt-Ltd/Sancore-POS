
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <meta name="csrf-token"
          content="{{ csrf_token() }}">

    <title>@yield('title', 'SanCore POS')</title>
    @stack('head')

    @viteReactRefresh
    @vite([
        'resources/css/app.css',
        'resources/js/app.tsx'
    ])
</head>

<body class="min-h-screen bg-gray-100">

    <main>
        @if (session('status'))
            <p role="status" class="mx-auto max-w-5xl px-8 pt-4 text-green-800">{{ session('status') }}</p>
        @endif
        @if (isset($errors) && $errors->any())
            <ul role="alert" class="mx-auto max-w-5xl px-8 pt-4 text-red-800">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        @yield('content')
    </main>

</body>
</html>
