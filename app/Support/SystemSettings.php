<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SystemSettings
{
    private const SYSTEM_NAME_CACHE_KEY = 'stallspace.system-settings.system-name';

    private const MAINTENANCE_CACHE_KEY = 'stallspace.system-settings.maintenance-mode';

    private const MINIMUM_PASSWORD_LENGTH = 12;

    public function available(): bool
    {
        return Schema::hasTable('system_settings');
    }

    public function values(): array
    {
        $defaults = $this->defaults();

        if (! $this->available()) {
            return $defaults;
        }

        $stored = DB::table('system_settings')
            ->pluck('setting_value', 'setting_key')
            ->all();

        return array_replace(
            $defaults,
            array_intersect_key($stored, $defaults)
        );
    }

    public function systemName(): string
    {
        return Cache::remember(
            self::SYSTEM_NAME_CACHE_KEY,
            now()->addMinutes(1),
            fn (): string => trim($this->values()['system_name'])
                ?: (string) config('app.name', 'StallSpace')
        );
    }

    public function maintenanceEnabled(): bool
    {
        return Cache::remember(
            self::MAINTENANCE_CACHE_KEY,
            now()->addSeconds(15),
            fn (): bool => $this->available()
                && $this->values()['maintenance_mode'] === '1'
        );
    }

    public function minimumPasswordLength(): int
    {
        $configuredLength = (int) $this->values()['minimum_password_length'];

        return max(
            self::MINIMUM_PASSWORD_LENGTH,
            min($this->maximumPasswordLength(), $configuredLength)
        );
    }

    public function maximumPasswordLength(): int
    {
        return config('hashing.driver', 'bcrypt') === 'bcrypt' ? 72 : 128;
    }

    public function save(array $values): array
    {
        if (! $this->available()) {
            throw new SystemSettingsUnavailableException(
                'System settings storage is unavailable. Apply the system settings migration before saving.'
            );
        }

        $defaults = $this->defaults();
        $unknownKeys = array_diff(array_keys($values), array_keys($defaults));

        if ($unknownKeys !== []) {
            throw new InvalidArgumentException('Unsupported system setting key.');
        }

        $normalized = [];

        foreach ($values as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('System setting values must be scalar.');
            }

            if ($key === 'maintenance_mode') {
                $normalized[$key] = filter_var(
                    $value,
                    FILTER_VALIDATE_BOOLEAN,
                    FILTER_NULL_ON_FAILURE
                );

                if ($normalized[$key] === null) {
                    throw new InvalidArgumentException('Maintenance mode must be a boolean value.');
                }

                $normalized[$key] = $normalized[$key] ? '1' : '0';
            } elseif ($key === 'minimum_password_length') {
                $length = filter_var($value, FILTER_VALIDATE_INT);

                if (
                    $length === false
                    || $length < self::MINIMUM_PASSWORD_LENGTH
                    || $length > $this->maximumPasswordLength()
                ) {
                    throw new InvalidArgumentException('The password length is outside the supported range.');
                }

                $normalized[$key] = (string) $length;
            } else {
                $normalized[$key] = trim((string) ($value ?? ''));
            }
        }

        $changes = DB::transaction(function () use ($normalized): array {
            $previous = $this->values();
            $timestamp = now();
            $rows = [];

            foreach ($normalized as $key => $value) {
                $rows[] = [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }

            if ($rows !== []) {
                DB::table('system_settings')->upsert(
                    $rows,
                    ['setting_key'],
                    ['setting_value', 'updated_at']
                );
            }

            $changes = [];

            foreach ($normalized as $key => $value) {
                if ((string) $previous[$key] !== $value) {
                    $changes[$key] = [
                        'previous' => (string) $previous[$key],
                        'new' => $value,
                    ];
                }
            }

            return $changes;
        });

        Cache::forget(self::SYSTEM_NAME_CACHE_KEY);
        Cache::forget(self::MAINTENANCE_CACHE_KEY);

        return $changes;
    }

    private function defaults(): array
    {
        return [
            'system_name' => (string) config('app.name', 'StallSpace'),
            'organization_name' => '',
            'contact_email' => '',
            'contact_number' => '',
            'office_address' => '',
            'maintenance_mode' => '0',
            'minimum_password_length' => (string) self::MINIMUM_PASSWORD_LENGTH,
        ];
    }
}
