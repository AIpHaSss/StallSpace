@php
    $vendorGuest = request()->routeIs('vendor.*', 'welcome');
    $guestPortalLabel = match (true) {
        request()->routeIs('admin.*') => 'Market Administrator Portal',
        request()->routeIs('market-staff.*') => 'Market Staff Portal',
        default => null,
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'StallSpace') · Calapan City Market</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&family=Caveat:wght@500&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="guest {{ $vendorGuest ? 'vendor-guest' : '' }}">
    <main class="scene">
        <div class="scene-art-wrap">@include('partials.scene')</div>
        <div class="scene-card-wrap {{ $vendorGuest ? 'vendor-guest-card-wrap' : '' }} {{ $guestPortalLabel ? 'guest-role-stack' : '' }}">
            @if ($guestPortalLabel)
                <span class="portal-role-pill guest-portal-label">{{ $guestPortalLabel }}</span>
            @endif
            @if ($vendorGuest)
                <a class="guest-brand" href="{{ route('welcome') }}" aria-label="StallSpace Vendor Portal home">
                    @include('partials.logo', ['size' => 44])
                    <span>
                        <small>Calapan City Public Market</small>
                        <strong>StallSpace Vendor Portal</strong>
                    </span>
                </a>
            @endif
            @yield('content')
        </div>
    </main>
</body>
</html>
