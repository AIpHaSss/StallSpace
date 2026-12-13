@extends('super-admin.layouts.app')

@section('title', 'System Settings')
@section('section', 'System oversight')
@section('heading', 'System Settings')
@section('subheading', 'Manage application-wide settings without changing deployment secrets or market data.')

@section('content')
    <style>
        .settings-section { margin-top: 20px; }
        .settings-section:first-of-type { margin-top: 0; }
        .settings-form { margin-top: 18px; }
        .settings-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .settings-grid .form-field.full { grid-column: 1 / -1; }
        .settings-grid .form-field select { width: 100%; min-height: 43px; padding: 9px 11px; border: 1px solid #d5dfd9; border-radius: 8px; color: var(--ink); background: #fff; font: inherit; font-size: 12px; }
        .settings-info-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-top: 16px; }
        .settings-info { min-width: 0; padding: 13px; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
        .settings-info span { display: block; color: var(--muted); font-size: 10px; font-weight: 600; }
        .settings-info strong { display: block; margin-top: 5px; font-size: 12px; overflow-wrap: anywhere; }
        .settings-description { margin-top: 5px !important; color: var(--muted); font-size: 11px !important; }
        .settings-description code { padding: 1px 4px; border-radius: 4px; background: #f0f3f1; font-size: 10px; }
        .settings-status { display: inline-flex; align-items: center; padding: 5px 9px; border-radius: 999px; font-size: 10px; font-weight: 700; }
        .settings-status.enabled { color: #913636; background: #fdeaea; }
        .settings-status.disabled { color: #236043; background: #e3f2e8; }
        .settings-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 18px; }
        .settings-actions form { margin: 0; }
        @media (max-width: 760px) { .settings-info-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 620px) { .settings-grid, .settings-info-grid { grid-template-columns: 1fr; } .settings-grid .form-field.full { grid-column: auto; } }
    </style>

    @if (session('success'))
        <div class="flash success" role="status">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="flash error" role="alert">{{ session('error') }}</div>
    @endif

    @if (! $settingsAvailable)
        <div class="flash error" role="alert">
            Settings are currently read-only because the settings table has not been created.
            After reviewing the additive migration, run
            <code>php artisan migrate --path=database/migrations/2026_12_08_125410_create_system_settings_table.php</code>.
        </div>
    @endif

    <section class="panel settings-section" aria-labelledby="general-settings-heading">
        <h2 id="general-settings-heading">General Settings</h2>
        <p>Update the system identity and public-facing office contact information.</p>

        <form class="settings-form" method="POST" action="{{ route('super-admin.settings.general') }}">
            @csrf
            @method('PATCH')
            <div class="settings-grid">
                <div class="form-field">
                    <label for="system-name">System name</label>
                    <input id="system-name" name="system_name" type="text" maxlength="100" required value="{{ old('system_name', $settings['system_name']) }}">
                    @error('system_name') <span class="field-error">{{ $message }}</span> @enderror
                </div>
                <div class="form-field">
                    <label for="organization-name">Organization or office name</label>
                    <input id="organization-name" name="organization_name" type="text" maxlength="150" value="{{ old('organization_name', $settings['organization_name']) }}">
                    @error('organization_name') <span class="field-error">{{ $message }}</span> @enderror
                </div>
                <div class="form-field">
                    <label for="contact-email">Contact email</label>
                    <input id="contact-email" name="contact_email" type="email" maxlength="254" value="{{ old('contact_email', $settings['contact_email']) }}">
                    @error('contact_email') <span class="field-error">{{ $message }}</span> @enderror
                </div>
                <div class="form-field">
                    <label for="contact-number">Contact number</label>
                    <input id="contact-number" name="contact_number" type="tel" maxlength="30" value="{{ old('contact_number', $settings['contact_number']) }}">
                    @error('contact_number') <span class="field-error">{{ $message }}</span> @enderror
                </div>
                <div class="form-field full">
                    <label for="office-address">Office address</label>
                    <input id="office-address" name="office_address" type="text" maxlength="500" value="{{ old('office_address', $settings['office_address']) }}">
                    @error('office_address') <span class="field-error">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="settings-actions">
                <button class="button" type="submit" @disabled(! $settingsAvailable)>Save General Settings</button>
            </div>
        </form>
    </section>

    <section class="panel settings-section" aria-labelledby="application-settings-heading">
        <h2 id="application-settings-heading">Application Settings</h2>
        <p>Application-level maintenance mode temporarily returns a maintenance page for non-Super-Admin web routes.</p>
        <p class="settings-description">
            Super Admin login and all Super Admin routes remain available to turn maintenance off.
            This does not invoke Laravel's global <code>artisan down</code> command.
        </p>

        <div class="settings-info-grid">
            <div class="settings-info">
                <span>Current status</span>
                <strong>
                    <span class="settings-status {{ $maintenanceEnabled ? 'enabled' : 'disabled' }}">
                        {{ $maintenanceEnabled ? 'Enabled' : 'Disabled' }}
                    </span>
                </strong>
            </div>
        </div>

        <form class="settings-form" method="POST" action="{{ route('super-admin.settings.application') }}" onsubmit="return this.elements.maintenance_mode.value !== '1' || confirm('Enable application maintenance mode? Non-Super-Admin web routes will return a maintenance page. You can turn it off from this Super Admin page.');">
            @csrf
            @method('PATCH')
            <div class="settings-grid">
                <div class="form-field">
                    <label for="maintenance-mode">Maintenance mode</label>
                    <select id="maintenance-mode" name="maintenance_mode">
                        <option value="0" @selected(old('maintenance_mode', $settings['maintenance_mode']) === '0')>Disabled</option>
                        <option value="1" @selected(old('maintenance_mode', $settings['maintenance_mode']) === '1')>Enabled</option>
                    </select>
                    @error('maintenance_mode') <span class="field-error">{{ $message }}</span> @enderror
                </div>
            </div>
            <input type="hidden" name="confirmed" value="1">
            @error('confirmed') <p class="field-error">{{ $message }}</p> @enderror
            <div class="settings-actions">
                <button class="button" type="submit" @disabled(! $settingsAvailable)>Save Application Settings</button>
            </div>
        </form>
    </section>

    <section class="panel settings-section" aria-labelledby="security-settings-heading">
        <h2 id="security-settings-heading">Security Settings</h2>
        <p>Password length applies to newly created or reset Super Admin and Market Administrator passwords.</p>
        <p class="settings-description">The minimum cannot be set below the existing 12-character baseline. Existing passwords are not changed.</p>

        <form class="settings-form" method="POST" action="{{ route('super-admin.settings.security') }}">
            @csrf
            @method('PATCH')
            <div class="settings-grid">
                <div class="form-field">
                    <label for="minimum-password-length">Minimum password length</label>
                    <input id="minimum-password-length" name="minimum_password_length" type="number" min="12" max="{{ $maximumPasswordLength }}" step="1" required value="{{ old('minimum_password_length', $minimumPasswordLength) }}">
                    @error('minimum_password_length') <span class="field-error">{{ $message }}</span> @enderror
                    <span class="form-help">Allowed range: 12–{{ $maximumPasswordLength }} characters for the configured password hashing driver.</span>
                </div>
                <div class="form-field">
                    <label>Session inactivity timeout</label>
                    <div class="settings-info">
                        <span>Current deployment setting</span>
                        <strong>{{ number_format($sessionLifetime) }} minutes</strong>
                    </div>
                    <span class="form-help">Read-only here; managed by the deployment's <code>SESSION_LIFETIME</code> configuration to avoid unexpectedly expiring active sessions.</span>
                </div>
            </div>
            <div class="settings-actions">
                <button class="button" type="submit" @disabled(! $settingsAvailable)>Save Security Settings</button>
            </div>
        </form>
    </section>

    <section class="panel settings-section" aria-labelledby="backup-information-heading">
        <h2 id="backup-information-heading">Backup Information</h2>
        <p>Read-only information from the existing private Backup Management storage.</p>
        <div class="settings-info-grid">
            <div class="settings-info">
                <span>Storage status</span>
                <strong>{{ $backupOverview['storage_status'] }}</strong>
            </div>
            <div class="settings-info">
                <span>Available backups</span>
                <strong>{{ number_format($backupOverview['count']) }}</strong>
            </div>
            <div class="settings-info">
                <span>Total stored size</span>
                <strong>{{ number_format($backupOverview['total_size'] / 1048576, 2) }} MB</strong>
            </div>
            <div class="settings-info">
                <span>Latest successful backup</span>
                <strong>{{ $backupOverview['latest']?->format('M j, Y g:i:s A') ?? 'Not created' }}</strong>
            </div>
            <div class="settings-info">
                <span>Storage exposure</span>
                <strong>Private; not served publicly</strong>
            </div>
            <div class="settings-info">
                <span>Retention</span>
                <strong>Manual; no automatic deletion</strong>
            </div>
        </div>
    </section>

    <section class="panel settings-section" aria-labelledby="system-information-heading">
        <h2 id="system-information-heading">System Information</h2>
        <p>Runtime information from the current application process. Secrets and environment-variable contents are not displayed.</p>
        <div class="settings-info-grid">
            <div class="settings-info">
                <span>Application name</span>
                <strong>{{ $systemInformation['application_name'] }}</strong>
            </div>
            <div class="settings-info">
                <span>Laravel version</span>
                <strong>{{ $systemInformation['laravel_version'] }}</strong>
            </div>
            <div class="settings-info">
                <span>PHP version</span>
                <strong>{{ $systemInformation['php_version'] }}</strong>
            </div>
            <div class="settings-info">
                <span>Database driver</span>
                <strong>{{ $systemInformation['database_driver'] }}</strong>
            </div>
            <div class="settings-info">
                <span>Application environment</span>
                <strong>{{ $systemInformation['environment'] }}</strong>
            </div>
            <div class="settings-info">
                <span>Application timezone</span>
                <strong>{{ $systemInformation['timezone'] }}</strong>
            </div>
        </div>
    </section>
@endsection
