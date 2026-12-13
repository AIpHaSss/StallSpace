@php
    $portalSidebar = [
        'class' => 'staff-sidebar',
        'id' => 'staff-sidebar',
        'aria_label' => 'Market Staff navigation',
        'brand_route' => 'market-staff.dashboard',
        'brand_subtitle' => 'Calapan City Public Market',
        'brand_name' => 'StallSpace',
        'portal_title' => 'Market Staff',
        'width_toggle' => true,
        'width_preference_key' => 'stallspace.market-staff-sidebar.'.($marketStaff->getKey() ?? 'anonymous').'.width',
        'logout_route' => 'market-staff.logout',
        'profile' => [
            'initials' => mb_strtoupper(mb_substr($marketStaff->first_name, 0, 1).mb_substr($marketStaff->last_name, 0, 1)),
            'name' => $marketStaff->full_name,
            'role' => 'Market Staff',
            'route' => 'market-staff.profile.edit',
            'active' => 'market-staff.profile.*',
        ],
        'navigation' => [
            ['route' => 'market-staff.dashboard', 'label' => 'Dashboard', 'icon' => 'grid', 'active' => 'market-staff.dashboard'],
            ['route' => 'market-staff.vendors.index', 'label' => 'My Vendors', 'icon' => 'users', 'active' => 'market-staff.vendors.*'],
            ['route' => 'market-staff.stalls.index', 'label' => 'My Stalls', 'icon' => 'store', 'active' => 'market-staff.stalls.*'],
            ['route' => 'market-staff.reservations.index', 'label' => 'Reservations', 'icon' => 'calendar', 'active' => 'market-staff.reservations.*'],
            ['route' => 'market-staff.stall-verifications.index', 'label' => 'Stall Verifications', 'icon' => 'clipboard', 'active' => 'market-staff.stall-verifications.*'],
            ['route' => 'market-staff.delinquency-cases.index', 'label' => 'Delinquency Cases', 'icon' => 'chart', 'active' => 'market-staff.delinquency-cases.*'],
            ['route' => 'market-staff.payments.index', 'label' => 'Payments', 'icon' => 'chart', 'active' => 'market-staff.payments.*'],
            ['route' => 'market-staff.requests.index', 'label' => 'My Requests', 'icon' => 'clipboard', 'active' => 'market-staff.requests.*'],
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Staff Portal') · StallSpace</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/css/portal-welcome.css', 'resources/css/portal-sidebar.css', 'resources/css/notifications.css', 'resources/css/pagination.css', 'resources/js/app.js'])
</head>
<body class="market-staff-app">
    <a class="staff-skip-link" href="#staff-main">Skip to content</a>

    <button
        class="staff-sidebar-backdrop"
        type="button"
        aria-label="Close navigation"
        data-staff-nav-close
        hidden
    ></button>

    @include('partials.portal-sidebar', ['portalSidebar' => $portalSidebar])

    <main class="staff-main" id="staff-main">
        <header class="staff-topbar">
            <div class="staff-topbar-start">
                <button
                    class="staff-menu-toggle"
                    type="button"
                    aria-label="Open navigation"
                    aria-controls="staff-sidebar"
                    aria-expanded="false"
                    data-staff-nav-toggle
                >
                    <span></span><span></span><span></span>
                </button>
                <div>
                    <strong>@yield('section', 'My workspace')</strong>
                </div>
            </div>
            @include('partials.notification-bell')
        </header>

        <div class="staff-page-heading">
            <div>
                <h1>@yield('heading')</h1>
                <p>@yield('subheading')</p>
            </div>
        </div>

        <div class="staff-page-content">
            @if (session('success'))
                <div class="staff-alert staff-alert-success" role="status">
                    {{ session('success') }}
                </div>
            @endif

            @if (session('error'))
                <div class="staff-alert staff-alert-error" role="alert">
                    {{ session('error') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="staff-alert staff-alert-error" role="alert">
                    <strong>Please review the following:</strong>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @yield('content')
        </div>
    </main>

    <script>
        (() => {
            const toggle = document.querySelector('[data-staff-nav-toggle]');
            const sidebar = document.getElementById('staff-sidebar');
            const backdrop = document.querySelector('[data-staff-nav-close]');

            if (!toggle || !sidebar || !backdrop) {
                return;
            }

            const closeNavigation = () => {
                document.body.classList.remove('staff-nav-open');
                toggle.setAttribute('aria-expanded', 'false');
                toggle.setAttribute('aria-label', 'Open navigation');
                backdrop.hidden = true;
            };

            toggle.addEventListener('click', () => {
                const isOpen = document.body.classList.toggle('staff-nav-open');
                toggle.setAttribute('aria-expanded', String(isOpen));
                toggle.setAttribute('aria-label', isOpen ? 'Close navigation' : 'Open navigation');
                backdrop.hidden = !isOpen;
            });

            backdrop.addEventListener('click', closeNavigation);
            sidebar.querySelectorAll('a').forEach((link) => {
                link.addEventListener('click', closeNavigation);
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    closeNavigation();
                }
            });
        })();
    </script>
</body>
</html>
