
@php
    $admin = \App\Models\Administrator::find(session('admin_id'));

    $portalSidebar = [
        'class' => 'admin-sidebar',
        'id' => 'admin-sidebar',
        'aria_label' => 'Market Administrator navigation',
        'brand_route' => 'admin.dashboard',
        'brand_subtitle' => 'Calapan City Public Market',
        'brand_name' => 'StallSpace',
        'portal_title' => 'Market Administrator',
        'width_toggle' => true,
        'width_preference_key' => 'stallspace.admin-sidebar.'.($admin?->getKey() ?? 'anonymous').'.width',
        'logout_route' => 'admin.logout',
        'profile' => [
            'initials' => strtoupper(substr($admin?->first_name ?? 'M', 0, 1).substr($admin?->last_name ?? 'A', 0, 1)),
            'name' => $admin?->full_name ?? 'Market Admin',
            'role' => 'Market Administrator',
            'detail' => 'Calapan City, Oriental Mindoro',
        ],
        'navigation' => [
            ['route' => 'admin.dashboard', 'label' => 'Dashboard', 'icon' => 'grid', 'active' => 'admin.dashboard'],
        ],
        'groups' => [
            [
                'id' => 'market-operations',
                'label' => 'Market Operations',
                'icon' => 'store',
                'items' => [
                    ['route' => 'admin.stalls.index', 'label' => 'Stall Directory', 'icon' => 'store', 'active' => 'admin.stalls.*'],
                    ['route' => 'admin.reservations.index', 'label' => 'Reservations', 'icon' => 'calendar', 'active' => 'admin.reservations.*'],
                    ['route' => 'admin.reservation-requests.index', 'label' => 'Reservation Requests', 'icon' => 'clipboard', 'active' => 'admin.reservation-requests.*'],
                    ['route' => 'admin.vendors.index', 'label' => 'Vendors', 'icon' => 'users', 'active' => 'admin.vendors.*'],
                    ['route' => 'admin.vendor-requests.index', 'label' => 'Vendor Requests', 'icon' => 'clipboard', 'active' => 'admin.vendor-requests.*'],
                    ['route' => 'admin.vendor-self-registrations.index', 'label' => 'Self-Registration Requests', 'icon' => 'clipboard', 'active' => 'admin.vendor-self-registrations.*'],
                    ['route' => 'admin.market-staff.index', 'label' => 'Market Staff', 'icon' => 'users', 'active' => 'admin.market-staff.*'],
                    ['route' => 'admin.responsibility-health.index', 'label' => 'Responsibility Health', 'icon' => 'info', 'active' => 'admin.responsibility-health.*'],
                ],
            ],
            [
                'id' => 'rental-financial-management',
                'label' => 'Rental & Financial Management',
                'icon' => 'chart',
                'items' => [
                    ['route' => 'admin.ongoing-rentals.index', 'label' => 'Ongoing Rentals', 'icon' => 'calendar', 'active' => 'admin.ongoing-rentals.*'],
                    ['route' => 'admin.delinquency-cases.index', 'label' => 'Delinquency Cases', 'icon' => 'clipboard', 'active' => 'admin.delinquency-cases.*'],
                    ['route' => 'admin.rental-email-deliveries.index', 'label' => 'Rental Email Deliveries', 'icon' => 'clipboard', 'active' => 'admin.rental-email-deliveries.*'],
                ],
            ],
            [
                'id' => 'reports-monitoring',
                'label' => 'Reports & Monitoring',
                'icon' => 'clipboard',
                'items' => [
                    ['route' => 'admin.reports.index', 'label' => 'Reports', 'icon' => 'chart', 'active' => 'admin.reports.*'],
                    ['route' => 'admin.audit-reports.index', 'label' => 'Audit Reports', 'icon' => 'clipboard', 'active' => 'admin.audit-reports.*'],
                ],
            ],
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Admin') · StallSpace</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/css/portal-welcome.css', 'resources/css/portal-sidebar.css', 'resources/css/notifications.css', 'resources/css/pagination.css', 'resources/js/app.js'])
</head>
<body class="app">
    @include('partials.portal-sidebar', ['portalSidebar' => $portalSidebar])
    <button
        class="admin-sidebar-backdrop"
        type="button"
        aria-label="Close navigation"
        data-admin-nav-close
        hidden
    ></button>

    <div class="main">
        <div class="topbar">
            <div class="admin-topbar-start">
                <button
                    class="admin-menu-toggle"
                    type="button"
                    aria-label="Open navigation"
                    aria-controls="admin-sidebar"
                    aria-expanded="false"
                    data-admin-nav-toggle
                >
                    <span class="admin-menu-icon" aria-hidden="true"><i></i><i></i><i></i></span>
                    <span>Menu</span>
                </button>
                <div class="crumb">@yield('section')</div>
            </div>
            <div class="topbar-right">
                @include('partials.notification-bell')
                @include('partials.logo', ['size' => 40])
            </div>
        </div>

        <div class="page-head">
            <div>
                @yield('back')
                <h1>@yield('heading')</h1>
                <p>@yield('subheading')</p>
            </div>

            <div>@yield('actions')</div>
        </div>

        @if (session('success'))
            <div class="alert alert-success">
                {{ session('success') }}
            </div>
        @endif
        @if (session('warning'))
            <div class="alert alert-warning">
                {{ session('warning') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="alert alert-error">
                Please fix the highlighted problem(s) and try again.
            </div>
        @endif

        @yield('content')
    </div>
<script>
    (() => {
        const toggle = document.querySelector('[data-admin-nav-toggle]');
        const sidebar = document.getElementById('admin-sidebar');
        const backdrop = document.querySelector('[data-admin-nav-close]');

        if (!toggle || !sidebar || !backdrop) {
            return;
        }

        const mobile = window.matchMedia('(max-width: 820px)');
        const closeNavigation = (returnFocus = false) => {
            document.body.classList.remove('admin-nav-open');
            toggle.setAttribute('aria-expanded', 'false');
            toggle.setAttribute('aria-label', 'Open navigation');
            backdrop.hidden = true;
            sidebar.setAttribute('aria-hidden', mobile.matches ? 'true' : 'false');
            sidebar.inert = mobile.matches;

            if (returnFocus && mobile.matches) {
                toggle.focus();
            }
        };

        toggle.addEventListener('click', () => {
            const isOpen = document.body.classList.toggle('admin-nav-open');
            toggle.setAttribute('aria-expanded', String(isOpen));
            toggle.setAttribute('aria-label', isOpen ? 'Close navigation' : 'Open navigation');
            backdrop.hidden = !isOpen;
            sidebar.setAttribute('aria-hidden', String(!isOpen));
            sidebar.inert = !isOpen;

            if (isOpen) {
                sidebar.querySelector('a.portal-nav-link')?.focus();
            }
        });

        backdrop.addEventListener('click', () => closeNavigation(true));
        sidebar.querySelectorAll('a.portal-nav-link, a.portal-profile').forEach((link) => {
            link.addEventListener('click', () => closeNavigation(false));
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
                closeNavigation(true);
            }
        });

        const updateForViewport = () => closeNavigation(false);
        if (mobile.addEventListener) {
            mobile.addEventListener('change', updateForViewport);
        } else {
            mobile.addListener(updateForViewport);
        }
        closeNavigation(false);
    })();
</script>
</body>
</html>
