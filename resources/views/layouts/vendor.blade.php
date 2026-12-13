@php
    $portalSidebar = [
        'class' => 'vendor-sidebar',
        'id' => 'vendorSidebar',
        'aria_label' => 'Vendor navigation',
        'aria_hidden' => 'false',
        'brand_route' => 'vendor.dashboard',
        'brand_subtitle' => 'Calapan City Public Market',
        'brand_name' => 'StallSpace',
        'portal_title' => 'Vendor',
        'width_toggle' => true,
        'width_preference_key' => 'stallspace.vendor-sidebar.'.($vendor->getKey() ?? 'anonymous').'.width',
        'width_toggle_min_width' => 1001,
        'logout_route' => 'vendor.logout',
        'profile' => [
            'initials' => $vendor->initials,
            'name' => $vendor->full_name,
            'role' => 'Vendor',
            'detail' => $vendor->code,
        ],
        'navigation' => [
            ['route' => 'vendor.dashboard', 'label' => 'Dashboard', 'icon' => 'grid', 'active' => 'vendor.dashboard'],
            ['route' => 'vendor.documents.index', 'label' => 'Documents', 'icon' => 'clipboard', 'active' => 'vendor.documents.*'],
            ['route' => 'vendor.reservations.index', 'label' => 'Reservation Requests', 'icon' => 'calendar', 'active' => 'vendor.reservations.*'],
            ['route' => 'vendor.payments.index', 'label' => 'Rentals & Payments', 'icon' => 'clipboard', 'active' => 'vendor.payments.*'],
            ['route' => 'vendor.account', 'label' => 'My Account', 'icon' => 'users', 'active' => 'vendor.account'],
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'My Stalls') · StallSpace</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700;900&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/css/portal-welcome.css', 'resources/css/portal-sidebar.css', 'resources/css/notifications.css', 'resources/css/pagination.css', 'resources/js/app.js'])
</head>
<body class="app app-vendor">
    @include('partials.portal-sidebar', ['portalSidebar' => $portalSidebar])

    <button
        class="vendor-sidebar-backdrop"
        type="button"
        aria-label="Close navigation menu"
        tabindex="-1"
        hidden
    ></button>

    <main class="main vendor-main vendor-layout-main">
        <header class="vendor-topbar">
            <button
                class="vendor-menu-toggle"
                type="button"
                aria-controls="vendorSidebar"
                aria-expanded="false"
                aria-label="Open navigation menu"
            >
                <span class="vendor-menu-icon" aria-hidden="true"><i></i><i></i><i></i></span>
                <span>Menu</span>
            </button>
            <div class="vendor-header-identity">
                <span class="vendor-header-name">{{ $vendor->full_name }}</span>
                <span class="pill {{ ['Active' => 'pill-green', 'Pending' => 'pill-yellow', 'Inactive' => 'pill-gray'][$vendor->status] ?? 'pill-gray' }}">
                    {{ $vendor->status }} vendor account
                </span>
            </div>
            <div class="vendor-header-actions">
                @include('partials.notification-bell')
            </div>
        </header>

        <h1 class="page-title">@yield('heading')</h1>
        <div class="content-panel">@yield('content')</div>
    </main>

    <script>
        (() => {
            const sidebar = document.getElementById('vendorSidebar');
            const menuButton = document.querySelector('.vendor-menu-toggle');
            const backdrop = document.querySelector('.vendor-sidebar-backdrop');
            const desktop = window.matchMedia('(min-width: 1001px)');
            const firstLink = sidebar.querySelector('a.portal-nav-link');

            const closeMenu = (returnFocus = false) => {
                document.body.classList.remove('vendor-nav-open');
                menuButton.setAttribute('aria-expanded', 'false');
                menuButton.setAttribute('aria-label', 'Open navigation menu');
                sidebar.setAttribute('aria-hidden', desktop.matches ? 'false' : 'true');
                sidebar.inert = !desktop.matches;
                backdrop.hidden = true;
                if (returnFocus && !desktop.matches) menuButton.focus();
            };

            const openMenu = () => {
                document.body.classList.add('vendor-nav-open');
                menuButton.setAttribute('aria-expanded', 'true');
                menuButton.setAttribute('aria-label', 'Close navigation menu');
                sidebar.setAttribute('aria-hidden', 'false');
                sidebar.inert = false;
                backdrop.hidden = false;
                firstLink.focus();
            };

            menuButton.addEventListener('click', () => {
                if (menuButton.getAttribute('aria-expanded') === 'true') {
                    closeMenu(true);
                } else {
                    openMenu();
                }
            });

            backdrop.addEventListener('click', () => closeMenu(true));
            sidebar.querySelectorAll('a.portal-nav-link, a.portal-profile').forEach((link) => {
                link.addEventListener('click', () => closeMenu(false));
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && menuButton.getAttribute('aria-expanded') === 'true') {
                    closeMenu(true);
                }
            });

            const updateForViewport = () => closeMenu(false);
            if (desktop.addEventListener) {
                desktop.addEventListener('change', updateForViewport);
            } else {
                desktop.addListener(updateForViewport);
            }
            closeMenu(false);
        })();
    </script>
</body>
</html>
