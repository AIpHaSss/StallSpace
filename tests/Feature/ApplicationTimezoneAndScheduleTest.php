<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ApplicationTimezoneAndScheduleTest extends TestCase
{
    public function test_app_timezone_uses_the_app_timezone_environment_variable(): void
    {
        $configuration = $this->loadAppConfigurationWithTimezone('Asia/Manila');

        $this->assertSame('Asia/Manila', $configuration['timezone']);
    }

    public function test_app_timezone_defaults_to_asia_manila_when_environment_variable_is_unset(): void
    {
        $configuration = $this->loadAppConfigurationWithTimezone(null);

        $this->assertSame('Asia/Manila', $configuration['timezone']);
    }

    public function test_php_default_timezone_matches_the_laravel_application_timezone(): void
    {
        $this->assertSame(config('app.timezone'), date_default_timezone_get());
    }

    public function test_all_scheduled_tasks_use_the_application_timezone_without_changing_their_schedule(): void
    {
        $expected = [
            'vendors:deactivate-expired' => [
                'expression' => '0 0 * * *',
                'without_overlapping' => false,
                'expires_at' => 1440,
                'on_one_server' => false,
            ],
            'rental:send-payment-notifications' => [
                'expression' => '0 8 * * *',
                'without_overlapping' => true,
                'expires_at' => 60,
                'on_one_server' => false,
            ],
            'rental-summary:retry-notifications' => [
                'expression' => '0 * * * *',
                'without_overlapping' => true,
                'expires_at' => 30,
                'on_one_server' => false,
            ],
            'rental:process-notification-outbox --limit=20' => [
                'expression' => '* * * * *',
                'without_overlapping' => true,
                'expires_at' => 15,
                'on_one_server' => true,
            ],
        ];

        $events = collect(app(Schedule::class)->events());

        foreach ($expected as $command => $settings) {
            $event = $events->first(
                fn ($scheduledEvent): bool => str_contains((string) $scheduledEvent->command, $command)
            );

            $this->assertNotNull($event, "Missing scheduled command [{$command}].");
            $this->assertSame(config('app.timezone'), $event->timezone, $command);
            $this->assertSame($settings['expression'], $event->expression, $command);
            $this->assertSame($settings['without_overlapping'], $event->withoutOverlapping, $command);
            $this->assertSame($settings['expires_at'], $event->expiresAt, $command);
            $this->assertSame($settings['on_one_server'], $event->onOneServer, $command);
        }
    }

    private function loadAppConfigurationWithTimezone(?string $timezone): array
    {
        $key = 'APP_TIMEZONE';
        $hadEnv = array_key_exists($key, $_ENV);
        $previousEnv = $_ENV[$key] ?? null;
        $hadServer = array_key_exists($key, $_SERVER);
        $previousServer = $_SERVER[$key] ?? null;
        $previousProcessValue = getenv($key);

        unset($_ENV[$key], $_SERVER[$key]);

        if ($timezone !== null) {
            $_ENV[$key] = $timezone;
            $_SERVER[$key] = $timezone;
            putenv("{$key}={$timezone}");
        } else {
            putenv($key);
        }

        try {
            return require base_path('config/app.php');
        } finally {
            if ($hadEnv) {
                $_ENV[$key] = $previousEnv;
            } else {
                unset($_ENV[$key]);
            }

            if ($hadServer) {
                $_SERVER[$key] = $previousServer;
            } else {
                unset($_SERVER[$key]);
            }

            if ($previousProcessValue === false) {
                putenv($key);
            } else {
                putenv("{$key}={$previousProcessValue}");
            }
        }
    }
}
