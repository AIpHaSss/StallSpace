<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\AuditLogger;
use App\Support\DatabaseBackupManager;
use App\Support\SystemSettings;
use App\Support\SystemSettingsUnavailableException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SystemSettingsController extends Controller
{
    private const AUDIT_LABELS = [
        'system_name' => ['General Settings', 'System name'],
        'organization_name' => ['General Settings', 'Organization or office name'],
        'contact_email' => ['General Settings', 'Contact email'],
        'contact_number' => ['General Settings', 'Contact number'],
        'office_address' => ['General Settings', 'Office address'],
        'maintenance_mode' => ['Application Settings', 'Maintenance mode'],
        'minimum_password_length' => ['Security Settings', 'Minimum password length'],
    ];

    public function index(
        SystemSettings $settings,
        DatabaseBackupManager $backups
    ): View {
        $databaseConnection = (string) config('database.default', '');

        return view('super-admin.settings.index', [
            'settings' => $settings->values(),
            'settingsAvailable' => $settings->available(),
            'maintenanceEnabled' => $settings->maintenanceEnabled(),
            'minimumPasswordLength' => $settings->minimumPasswordLength(),
            'maximumPasswordLength' => $settings->maximumPasswordLength(),
            'sessionLifetime' => (int) config('session.lifetime', 120),
            'backupOverview' => $backups->overview(),
            'systemInformation' => [
                'application_name' => (string) config('app.name', 'Unknown'),
                'laravel_version' => app()->version(),
                'php_version' => PHP_VERSION,
                'database_driver' => (string) config(
                    "database.connections.{$databaseConnection}.driver",
                    'Unavailable'
                ),
                'environment' => app()->environment(),
                'timezone' => (string) config('app.timezone', 'UTC'),
            ],
        ]);
    }

    public function updateGeneral(
        Request $request,
        SystemSettings $settings
    ): RedirectResponse {
        $data = $request->validate([
            'system_name' => ['required', 'string', 'max:100'],
            'organization_name' => ['nullable', 'string', 'max:150'],
            'contact_email' => ['nullable', 'email', 'max:254'],
            'contact_number' => ['nullable', 'string', 'max:30', 'regex:/\A[0-9+().\-\s]+\z/'],
            'office_address' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->saveSettings($request, $settings, [
            'system_name' => $data['system_name'],
            'organization_name' => $data['organization_name'] ?? '',
            'contact_email' => $data['contact_email'] ?? '',
            'contact_number' => $data['contact_number'] ?? '',
            'office_address' => $data['office_address'] ?? '',
        ], 'General settings saved successfully.');
    }

    public function updateApplication(
        Request $request,
        SystemSettings $settings
    ): RedirectResponse {
        $data = $request->validate([
            'maintenance_mode' => ['required', 'boolean'],
            'confirmed' => ['required', 'accepted'],
        ]);

        return $this->saveSettings($request, $settings, [
            'maintenance_mode' => (bool) $data['maintenance_mode'],
        ], 'Application settings saved successfully.');
    }

    public function updateSecurity(
        Request $request,
        SystemSettings $settings
    ): RedirectResponse {
        $data = $request->validate([
            'minimum_password_length' => [
                'required',
                'integer',
                'min:12',
                'max:'.$settings->maximumPasswordLength(),
            ],
        ]);

        return $this->saveSettings($request, $settings, [
            'minimum_password_length' => $data['minimum_password_length'],
        ], 'Security settings saved successfully.');
    }

    private function saveSettings(
        Request $request,
        SystemSettings $settings,
        array $values,
        string $successMessage
    ): RedirectResponse {
        try {
            $changes = $settings->save($values);
        } catch (SystemSettingsUnavailableException $exception) {
            return redirect()->route('super-admin.settings.index')
                ->with('error', $exception->getMessage());
        }

        foreach ($changes as $key => $change) {
            [$category, $label] = self::AUDIT_LABELS[$key];
            $description = sprintf(
                '%s: %s changed from "%s" to "%s".',
                $category,
                $label,
                $this->safeAuditValue($change['previous']),
                $this->safeAuditValue($change['new'])
            );

            AuditLogger::record(
                $request,
                'updated',
                'System Settings',
                $description,
                'setting:'.$key
            );
        }

        return redirect()->route('super-admin.settings.index')
            ->with('success', $successMessage);
    }

    private function safeAuditValue(string $value): string
    {
        $value = preg_replace(
            '/\b(password(?:_hash)?|passphrase|access[_-]?token|token|secret|session[_-]?id|authorization|app[_-]?key)\b\s*[:=]\s*[^;\s,]+/i',
            '$1=[redacted]',
            $value
        ) ?? '';
        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [redacted]', $value) ?? '';
        $value = preg_replace('/\s+/', ' ', $value) ?? '';

        return Str::limit(trim($value), 200, '...');
    }
}
