@php
    $portalSidebar = [
        'class' => 'super-admin-sidebar',
        'id' => 'super-admin-sidebar',
        'aria_label' => 'Super Admin navigation',
        'brand_route' => 'super-admin.dashboard',
        'brand_subtitle' => 'Calapan City Public Market',
        'brand_name' => $systemName ?? 'StallSpace',
        'portal_title' => 'Super Admin',
        'width_toggle' => true,
        'width_preference_key' => 'stallspace.super-admin-sidebar.'.($superAdmin->getKey() ?? 'anonymous').'.width',
        'logout_route' => 'super-admin.logout',
        'profile' => [
            'initials' => strtoupper(substr($superAdmin->first_name, 0, 1).substr($superAdmin->last_name, 0, 1)),
            'name' => $superAdmin->first_name.' '.$superAdmin->last_name,
            'role' => 'Super Administrator',
            'detail' => 'Login ID: '.$superAdmin->loginId(),
        ],
        'navigation' => [
            ['route' => 'super-admin.dashboard', 'label' => 'Dashboard', 'icon' => 'grid', 'active' => 'super-admin.dashboard'],
            ['route' => 'super-admin.administrators.index', 'label' => 'Administrator Management', 'icon' => 'users', 'active' => 'super-admin.administrators.*'],
            ['route' => 'super-admin.system-health', 'label' => 'System Health', 'icon' => 'chart', 'active' => 'super-admin.system-health'],
            ['route' => 'super-admin.security-center', 'label' => 'Security Center', 'icon' => 'lock', 'active' => 'super-admin.security-center'],
            ['route' => 'super-admin.activity-logs.index', 'label' => 'Activity Logs', 'icon' => 'clipboard', 'active' => 'super-admin.activity-logs.*'],
            ['route' => 'super-admin.rental-email-deliveries.index', 'label' => 'Rental Email Deliveries', 'icon' => 'clipboard', 'active' => 'super-admin.rental-email-deliveries.*'],
            ['route' => 'super-admin.backups.index', 'label' => 'Backup Management', 'icon' => 'clock', 'active' => 'super-admin.backups.*'],
            ['route' => 'super-admin.settings.index', 'label' => 'System Settings', 'icon' => 'info', 'active' => 'super-admin.settings.*'],
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') · StallSpace Super Admin</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @vite(['resources/css/design-tokens.css', 'resources/css/portal-welcome.css', 'resources/css/portal-sidebar.css', 'resources/css/notifications.css', 'resources/css/pagination.css', 'resources/js/app.js'])
    <style>
        :root { --ink: var(--color-text-primary); --muted: var(--color-text-secondary); --forest: var(--color-primary); --green: var(--color-secondary); --line: var(--color-border); --paper: var(--color-surface); --canvas: var(--color-background); }
        * { box-sizing: border-box; }
        body { display: flex; min-height: 100vh; margin: 0; color: var(--ink); background: var(--canvas); font: 14px/1.5 "DM Sans", system-ui, sans-serif; }
        .main { min-width: 0; flex: 1; padding: 23px 34px 40px; }
        .topbar { display: flex; align-items: center; justify-content: space-between; gap: 18px; padding-bottom: 18px; border-bottom: 1px solid var(--line); }
        .crumb { color: var(--muted); font-size: 12px; }
        .page-head { margin: 28px 0 21px; }
        .page-head h1 { margin: 0; font-size: 25px; letter-spacing: -.035em; }
        .page-head p { margin: 5px 0 0; color: var(--muted); font-size: 13px; }
        .panel { padding: 23px; border: 1px solid var(--line); border-radius: 14px; background: var(--paper); box-shadow: 0 3px 12px rgba(24,56,41,.035); }
        .panel h2 { margin: 0 0 6px; font-size: 15px; }
        .panel p { margin: 0; color: var(--muted); font-size: 13px; }
        .status { display: inline-flex; align-items: center; gap: 7px; padding: 5px 9px; border-radius: 999px; color: var(--color-success-text); background: var(--color-success-background); font-size: 11px; font-weight: 700; }
        .status::before { width: 6px; height: 6px; border-radius: 50%; background: currentColor; content: ""; }
        .placeholder-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-top: 16px; }
        .placeholder-card { padding: 17px; border: 1px solid var(--line); border-radius: 12px; background: var(--color-surface); }
        .placeholder-card strong { display: block; margin-bottom: 4px; font-size: 12px; }
        .placeholder-card span { color: var(--muted); font-size: 11px; }
        .status.good { color: var(--color-success-text); background: var(--color-success-background); }
        .status.bad { color: var(--color-danger-text); background: var(--color-danger-background); }
        .stat-grid, .overview-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 13px; }
        .stat-grid { margin-top: 15px; }
        .stat-card, .overview-card { min-width: 0; padding: 17px; border: 1px solid var(--line); border-radius: 12px; background: var(--color-surface); box-shadow: 0 3px 12px rgba(24,56,41,.025); }
        .stat-label, .overview-label { display: block; color: var(--muted); font-size: 11px; font-weight: 600; }
        .stat-value { display: block; margin: 10px 0 3px; font-size: 24px; line-height: 1.2; letter-spacing: -.04em; }
        .stat-value.unavailable { font-size: 16px; letter-spacing: 0; }
        .stat-note, .overview-detail { display: block; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .section-block { margin-top: 27px; }
        .section-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 14px; margin-bottom: 12px; }
        .section-heading h2 { margin: 0; font-size: 16px; letter-spacing: -.02em; }
        .section-heading p { margin: 4px 0 0; color: var(--muted); font-size: 11px; }
        .section-meta { color: var(--muted); font-size: 10px; font-weight: 600; }
        .overview-card strong { display: block; margin: 9px 0 3px; font-size: 15px; }
        .text-good { color: var(--color-success-text); }
        .text-bad { color: var(--color-danger-text); }
        .activity-table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 12px; background: var(--color-surface); }
        .activity-table { width: 100%; border-collapse: collapse; text-align: left; }
        .activity-table th, .activity-table td { padding: 12px 14px; border-bottom: 1px solid var(--color-border); vertical-align: top; }
        .activity-table th { color: var(--muted); background: var(--color-background); font-size: 10px; font-weight: 700; white-space: nowrap; }
        .activity-table td { color: var(--ink); font-size: 11px; }
        .activity-table tbody tr:last-child td { border-bottom: 0; }
        .activity-table td strong, .table-subtext { display: block; }
        .activity-table td strong { font-size: 11px; font-weight: 700; }
        .table-subtext { margin-top: 2px; color: var(--muted); font-size: 10px; }
        .description-cell { min-width: 200px; }
        .date-cell { min-width: 108px; white-space: nowrap; }
        .empty-state { padding: 25px !important; color: var(--muted) !important; text-align: center; }
        .security-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
        .security-card { display: flex; gap: 11px; min-width: 0; padding: 16px; border: 1px solid var(--line); border-radius: 12px; background: var(--color-surface); }
        .security-indicator { flex: none; width: 8px; height: 8px; margin-top: 5px; border-radius: 50%; }
        .security-indicator.good { background: var(--color-success-text); }
        .security-indicator.neutral { background: var(--color-neutral-text); }
        .security-card strong { display: block; font-size: 11px; }
        .security-card p { margin: 4px 0 0; color: var(--muted); font-size: 10px; line-height: 1.5; }
        .flash { margin: 0 0 14px; padding: 12px 15px; border: 1px solid; border-radius: 10px; font-size: 12px; }
        .flash.success { border-color: var(--color-border); color: var(--color-success-text); background: var(--color-success-background); }
        .flash.error { border-color: var(--color-border); color: var(--color-danger-text); background: var(--color-danger-background); }
        .admin-toolbar { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
        .filter-form { display: flex; flex: 1; align-items: flex-end; gap: 9px; }
        .filter-field { display: grid; flex: 1; gap: 5px; max-width: 350px; }
        .filter-field label, .form-field label { color: var(--color-text-secondary); font-size: 11px; font-weight: 700; }
        .filter-field input, .filter-field select, .form-field input { width: 100%; min-height: 40px; padding: 9px 11px; border: 1px solid var(--color-border); border-radius: 8px; color: var(--color-text-primary); background: var(--color-surface); font: inherit; font-size: 12px; }
        .filter-field input:focus, .filter-field select:focus, .form-field input:focus { outline: 3px solid var(--color-focus-ring); border-color: var(--color-focus-border); }
        .button { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 39px; padding: 9px 13px; border: 1px solid transparent; border-radius: 8px; color: var(--color-button-primary-text); background: var(--color-button-primary-background); font: inherit; font-size: 11px; font-weight: 700; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .button:hover { background: var(--color-button-primary-hover); }
        .button.secondary { border-color: var(--color-button-secondary-border); color: var(--color-button-secondary-text); background: var(--color-button-secondary-background); }
        .button.secondary:hover { background: var(--color-button-secondary-hover); }
        .button.danger { color: var(--color-button-danger-text); background: var(--color-button-danger-background); }
        .button.danger:hover { background: var(--color-button-danger-hover); }
        .button:disabled { opacity: .65; cursor: wait; }
        .data-table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 12px; background: var(--color-surface); }
        .data-table { width: 100%; border-collapse: collapse; text-align: left; }
        .data-table th, .data-table td { padding: 12px 13px; border-bottom: 1px solid var(--color-border); vertical-align: middle; }
        .data-table th { color: var(--muted); background: var(--color-background); font-size: 10px; font-weight: 700; white-space: nowrap; }
        .data-table td { font-size: 11px; }
        .data-table tbody tr:last-child td { border-bottom: 0; }
        .row-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
        .row-actions form { display: inline; margin: 0; }
        .button.small { min-height: 30px; padding: 6px 9px; font-size: 10px; }
        .account-status { display: inline-flex; padding: 4px 8px; border-radius: 999px; font-size: 10px; font-weight: 700; white-space: nowrap; }
        .account-status.active { color: var(--color-success-text); background: var(--color-success-background); }
        .account-status.inactive { color: var(--color-danger-text); background: var(--color-danger-background); }
        .account-status.pending { color: var(--color-warning-text); background: var(--color-warning-background); }
        .empty-panel { padding: 36px 20px; color: var(--muted); text-align: center; }
        .form-card { max-width: 760px; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 15px; }
        .form-field { display: grid; align-content: start; gap: 6px; min-width: 0; }
        .form-field.full { grid-column: 1 / -1; }
        .form-field input { min-height: 43px; }
        .form-help { color: var(--muted); font-size: 10px; }
        .field-error { margin: 0; color: var(--color-danger-text); font-size: 10px; }
        .form-actions { display: flex; flex-wrap: wrap; gap: 9px; margin-top: 20px; }
        .account-details { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0; margin: 0; }
        .detail-item { padding: 14px 0; border-bottom: 1px solid var(--color-border); }
        .detail-item dt { color: var(--muted); font-size: 10px; font-weight: 600; }
        .detail-item dd { margin: 5px 0 0; font-size: 13px; font-weight: 700; overflow-wrap: anywhere; }
        .activity-list { display: grid; gap: 0; }
        .activity-item { display: grid; grid-template-columns: minmax(115px, .7fr) minmax(0, 2fr) auto; gap: 15px; padding: 13px 0; border-bottom: 1px solid var(--color-border); }
        .activity-item:last-child { border-bottom: 0; }
        .activity-item strong { display: block; font-size: 11px; }
        .activity-item p, .activity-item small { display: block; margin: 3px 0 0; color: var(--muted); font-size: 10px; }
        .activity-item time { color: var(--muted); font-size: 10px; white-space: nowrap; }
        .health-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 14px; margin-bottom: 15px; }
        .health-toolbar p { margin: 0; color: var(--muted); font-size: 11px; }
        .health-toolbar strong { color: var(--ink); }
        .health-summary { display: flex; align-items: center; justify-content: space-between; gap: 20px; border-left: 4px solid var(--green); }
        .health-summary h2 { margin: 9px 0; }
        .health-summary p { max-width: 700px; }
        .health-eyebrow { color: var(--muted); font-size: 10px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; }
        .health-check-time { max-width: 240px; color: var(--muted); font-size: 10px; text-align: right; }
        .health-check-time strong { display: block; margin-top: 5px; color: var(--ink); }
        .health-status { display: inline-flex; align-items: center; gap: 6px; padding: 5px 9px; border-radius: 999px; font-size: 10px; font-weight: 700; white-space: nowrap; }
        .health-status::before { width: 6px; height: 6px; border-radius: 50%; background: currentColor; content: ""; }
        .health-status.operational { color: var(--color-success-text); background: var(--color-success-background); }
        .health-status.warning { color: var(--color-warning-text); background: var(--color-warning-background); }
        .health-status.critical { color: var(--color-danger-text); background: var(--color-danger-background); }
        .health-status.unavailable, .health-status.unknown { color: var(--color-neutral-text); background: var(--color-neutral-background); }
        .health-section { margin-top: 25px; }
        .health-card-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
        .health-card-grid.two-columns { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .health-card { min-width: 0; padding: 16px; border: 1px solid var(--line); border-radius: 11px; background: var(--color-surface); }
        .health-card > span:first-child { display: block; color: var(--muted); font-size: 10px; font-weight: 600; }
        .health-card > strong { display: block; margin-top: 7px; color: var(--ink); font-size: 13px; overflow-wrap: anywhere; }
        .health-note { margin: 10px 0 0; color: var(--muted); font-size: 10px; }
        .health-subsection { margin-top: 16px; }
        .health-subsection h3, .health-detail-heading h3 { margin: 0; font-size: 12px; }
        .disk-list { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 9px; margin-top: 9px; }
        .disk-item { display: grid; gap: 3px; padding: 11px; border: 1px solid var(--line); border-radius: 9px; background: var(--color-surface); }
        .disk-item strong { font-size: 11px; }
        .disk-item span { color: var(--muted); font-size: 9px; }
        .health-detail-card dl { display: grid; gap: 8px; margin: 14px 0 0; }
        .health-detail-card dl div { display: flex; justify-content: space-between; gap: 10px; }
        .health-detail-card dt { color: var(--muted); font-size: 10px; }
        .health-detail-card dd { margin: 0; color: var(--ink); font-size: 10px; font-weight: 700; text-align: right; overflow-wrap: anywhere; }
        .health-detail-heading { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .health-table-wrap { overflow-x: auto; margin-top: 12px; border: 1px solid var(--line); border-radius: 11px; background: var(--color-surface); }
        .health-table { width: 100%; border-collapse: collapse; text-align: left; }
        .health-table th, .health-table td { padding: 11px 13px; border-bottom: 1px solid var(--color-border); font-size: 10px; vertical-align: top; }
        .health-table th { color: var(--muted); background: var(--color-background); font-weight: 700; white-space: nowrap; }
        .health-table tbody tr:last-child td { border-bottom: 0; }
        .health-empty { margin-top: 12px; border: 1px dashed var(--line); border-radius: 10px; background: rgba(255,255,255,.55); font-size: 11px; }
        @media (max-width: 820px) { .main { padding: 22px; } }
        @media (max-width: 1050px) { .stat-grid, .overview-grid, .health-card-grid, .disk-list { grid-template-columns: repeat(2, minmax(0, 1fr)); } .security-grid { grid-template-columns: 1fr; } }
        @media (max-width: 620px) { body { display: block; } .main { padding: 17px 15px 28px; } .topbar { flex-wrap: wrap; padding-bottom: 13px; } .page-head { margin: 21px 0 15px; } .page-head h1 { font-size: 22px; } .panel { padding: 18px; } .placeholder-grid, .stat-grid, .overview-grid, .form-grid, .account-details, .health-card-grid, .health-card-grid.two-columns, .disk-list { grid-template-columns: 1fr; } .form-field.full { grid-column: auto; } .section-block, .health-section { margin-top: 22px; } .section-heading, .admin-toolbar { align-items: flex-start; flex-direction: column; } .filter-form { width: 100%; flex-wrap: wrap; } .filter-field { min-width: 100%; max-width: none; } .activity-item { grid-template-columns: 1fr; gap: 5px; } .health-toolbar, .health-summary { align-items: flex-start; flex-direction: column; } .health-check-time { text-align: left; } }
    </style>
</head>
<body>
    @include('partials.portal-sidebar', ['portalSidebar' => $portalSidebar])

    <main class="main">
        <header class="topbar">
            <div class="crumb">@yield('section', 'System overview')</div>
            <div class="portal-notification-topbar-actions">
                @include('partials.notification-bell')
            </div>
        </header>

        <div class="page-head">
            <h1>@yield('heading', 'Dashboard')</h1>
            <p>@yield('subheading', 'System-wide administration for StallSpace.') </p>
        </div>

        @yield('content')
    </main>
<script>
    document.querySelectorAll('form[data-loading]').forEach((form) => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('button[type="submit"]');

            if (button) {
                button.disabled = true;
                button.textContent = button.dataset.loadingLabel || 'Saving...';
            }
        });
    });
</script>
</body>
</html>
