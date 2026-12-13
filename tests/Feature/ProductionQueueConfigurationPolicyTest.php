<?php

namespace Tests\Feature;

use App\Support\ProductionQueueConfigurationPolicy;
use App\Support\MailTransportPolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Connection;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class ProductionQueueConfigurationPolicyTest extends TestCase
{
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'APP_ENV',
            'APP_DEBUG',
            'STALLSPACE_PRODUCTION_DEPLOYMENT',
            'APP_TIMEZONE',
            'QUEUE_CONNECTION',
            'DB_QUEUE',
            'DB_QUEUE_TABLE',
            'DB_QUEUE_RETRY_AFTER',
            'QUEUE_FAILED_DRIVER',
            'CACHE_STORE',
            'MAIL_TIMEOUT',
        ] as $key) {
            $this->originalEnvironment[$key] = [
                'process' => getenv($key),
                'env_exists' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $key => $original) {
            if ($original['process'] === false) {
                putenv($key);
            } else {
                putenv($key.'='.$original['process']);
            }

            if ($original['env_exists']) {
                $_ENV[$key] = $original['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($original['server_exists']) {
                $_SERVER[$key] = $original['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }

        Schema::dropIfExists('process_heartbeats');

        parent::tearDown();
    }

    public function test_validation_activates_when_app_environment_is_production(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'false');
        config([
            'app.env' => 'production',
            'app.production_deployment' => false,
            'queue.default' => 'sync',
        ]);

        $this->assertConfigurationRejected('QUEUE_CONNECTION must be "database".');
    }

    public function test_validation_activates_when_production_deployment_marker_is_true(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('APP_ENV', 'local');
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'true');
        config([
            'app.env' => 'local',
            'app.production_deployment' => false,
        ]);

        $this->assertTrue(app(ProductionQueueConfigurationPolicy::class)->isProductionDeployment());
        $this->assertConfigurationRejected('APP_ENV must be "production".');
    }

    public function test_process_production_environment_overrides_stale_resolved_configuration(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'false');
        config([
            'app.env' => 'local',
            'app.production_deployment' => false,
        ]);

        $this->assertTrue(app(ProductionQueueConfigurationPolicy::class)->isProductionDeployment());
        $this->assertConfigurationRejected('APP_ENV must be "production".');
    }

    public function test_misspelled_production_environment_still_activates_and_fails_closed(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('APP_ENV', 'Production');
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'false');
        config([
            'app.env' => 'Production',
            'app.production_deployment' => false,
        ]);

        $this->assertTrue(app(ProductionQueueConfigurationPolicy::class)->isProductionDeployment());
        $this->assertConfigurationRejected('APP_ENV must be "production".');
    }

    public function test_process_deployment_marker_overrides_stale_cached_marker(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('APP_ENV', 'local');
        config([
            'app.env' => 'local',
            'app.production_deployment' => false,
        ]);

        $this->assertTrue(app(ProductionQueueConfigurationPolicy::class)->isProductionDeployment());
        $this->assertConfigurationRejected('APP_ENV must be "production".');
    }

    public function test_missing_required_environment_variable_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('APP_DEBUG');

        $this->assertConfigurationRejected('APP_DEBUG must be explicitly configured in the process environment.');
    }

    public function test_missing_app_environment_is_rejected_despite_config_default(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('APP_ENV');

        $this->assertConfigurationRejected('APP_ENV must be explicitly configured in the process environment.');
    }

    public function test_invalid_production_marker_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'not-a-boolean');

        $this->assertConfigurationRejected('STALLSPACE_PRODUCTION_DEPLOYMENT must be true in the process environment.');
    }

    public function test_debug_mode_is_rejected_even_when_marker_activates_policy(): void
    {
        $this->configureValidProductionSettings();
        config(['app.debug' => true]);

        $this->assertConfigurationRejected('APP_DEBUG must be false in resolved Laravel configuration.');
    }

    public function test_process_debug_override_cannot_be_hidden_by_cached_config(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('APP_DEBUG', 'true');
        config(['app.debug' => false]);

        $this->assertConfigurationRejected('APP_DEBUG must be false in the process environment.');
    }

    public function test_missing_and_conflicting_timezone_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('APP_TIMEZONE');
        $this->assertConfigurationRejected('APP_TIMEZONE must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('APP_TIMEZONE', 'UTC');
        $this->assertConfigurationRejected('APP_TIMEZONE must be "Asia/Manila" in the process environment.');
    }

    public function test_missing_and_conflicting_queue_connection_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('QUEUE_CONNECTION');
        $this->assertConfigurationRejected('QUEUE_CONNECTION must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('QUEUE_CONNECTION', 'sync');
        $this->assertConfigurationRejected('QUEUE_CONNECTION must be "database" in the process environment.');
    }

    public function test_missing_and_conflicting_queue_name_and_table_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('DB_QUEUE');
        $this->assertConfigurationRejected('DB_QUEUE must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('DB_QUEUE', 'default');
        $this->unsetProcessEnvironment('DB_QUEUE_TABLE');
        $this->assertConfigurationRejected('DB_QUEUE_TABLE must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('DB_QUEUE_TABLE', 'other_jobs');
        $this->assertConfigurationRejected('DB_QUEUE_TABLE must be "jobs" in the process environment.');
    }

    public function test_missing_malformed_and_conflicting_retry_after_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('DB_QUEUE_RETRY_AFTER');
        $this->assertConfigurationRejected('DB_QUEUE_RETRY_AFTER must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('DB_QUEUE_RETRY_AFTER', '90seconds');
        $this->assertConfigurationRejected('DB_QUEUE_RETRY_AFTER must be the numeric value 90');

        $this->setProcessEnvironment('DB_QUEUE_RETRY_AFTER', '120');
        $this->assertConfigurationRejected('DB_QUEUE_RETRY_AFTER must be the numeric value 90');
    }

    public function test_whitespace_is_not_accepted_for_required_string_and_numeric_values(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('APP_TIMEZONE', ' Asia/Manila ');
        $this->assertConfigurationRejected('APP_TIMEZONE must be "Asia/Manila" in the process environment.');

        $this->setProcessEnvironment('APP_TIMEZONE', 'Asia/Manila');
        $this->setProcessEnvironment('DB_QUEUE_RETRY_AFTER', ' 90 ');
        $this->assertConfigurationRejected('DB_QUEUE_RETRY_AFTER must be the numeric value 90');
    }

    public function test_missing_and_conflicting_failed_driver_and_cache_store_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('QUEUE_FAILED_DRIVER');
        $this->assertConfigurationRejected('QUEUE_FAILED_DRIVER must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('QUEUE_FAILED_DRIVER', 'null-driver');
        $this->assertConfigurationRejected('QUEUE_FAILED_DRIVER must be "database-uuids" in the process environment.');

        $this->unsetProcessEnvironment('CACHE_STORE');
        $this->assertConfigurationRejected('CACHE_STORE must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('CACHE_STORE', 'file');
        $this->assertConfigurationRejected('CACHE_STORE must be "database" in the process environment.');
    }

    public function test_missing_empty_and_malformed_smtp_timeout_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->unsetProcessEnvironment('MAIL_TIMEOUT');
        $this->assertConfigurationRejected('MAIL_TIMEOUT must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('MAIL_TIMEOUT', '');
        $this->assertConfigurationRejected('MAIL_TIMEOUT must be explicitly configured in the process environment.');

        $this->setProcessEnvironment('MAIL_TIMEOUT', 'twenty');
        $this->assertConfigurationRejected('MAIL_TIMEOUT must be a digits-only integer');
    }

    public function test_zero_negative_decimal_and_excessive_smtp_timeout_are_rejected(): void
    {
        $this->configureValidProductionSettings();

        foreach (['0', '-1', '20.5', '21'] as $timeout) {
            $this->setProcessEnvironment('MAIL_TIMEOUT', $timeout);
            try {
                app(ProductionQueueConfigurationPolicy::class)->assertValid();
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('MAIL_TIMEOUT', $exception->getMessage());
                continue;
            }

            $this->fail('Invalid MAIL_TIMEOUT '.$timeout.' should be rejected.');
        }
    }

    public function test_valid_smtp_timeout_boundaries_pass_and_conflict_is_rejected(): void
    {
        $this->configureValidProductionSettings();

        foreach ([1, 20] as $timeout) {
            $this->setProcessEnvironment('MAIL_TIMEOUT', (string) $timeout);
            config(['mail.mailers.smtp.timeout' => (string) $timeout]);
            app(ProductionQueueConfigurationPolicy::class)->assertValid();
        }

        $this->setProcessEnvironment('MAIL_TIMEOUT', '20');
        config(['mail.mailers.smtp.timeout' => 21]);
        $this->assertConfigurationRejected('MAIL_TIMEOUT must be a digits-only integer');

        $this->setProcessEnvironment('MAIL_TIMEOUT', '20');
        config(['mail.mailers.smtp.timeout' => 10]);
        $this->assertConfigurationRejected('MAIL_TIMEOUT must agree with the resolved Laravel configuration.');
    }

    public function test_message_sending_listener_validates_default_mailer(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'smtp']
        ));
        $this->assertTrue(true);
    }

    public function test_message_sending_listener_validates_named_smtp_mailer(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.mailers.named_smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'named_smtp']
        ));
        $this->assertTrue(true);
    }

    public function test_named_smtp_mailer_with_invalid_timeout_is_rejected_by_listener(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.named_smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 21,
                'require_tls' => true,
            ],
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('resolved SMTP timeout');

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'named_smtp']
        ));
    }

    public function test_repeated_failover_and_roundrobin_sibling_mailers_succeed(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.mailers.failover_smtp' => [
                'transport' => 'failover',
                'mailers' => ['smtp', 'smtp'],
            ],
            'mail.mailers.roundrobin_smtp' => [
                'transport' => 'roundrobin',
                'mailers' => ['smtp', 'smtp'],
            ],
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'failover_smtp']
        ));
        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'roundrobin_smtp']
        ));
        $this->assertTrue(true);
    }

    public function test_nested_invalid_timeout_and_unknown_mailers_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.smtp_bad' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 21,
                'require_tls' => true,
            ],
            'mail.mailers.failover_bad_timeout' => [
                'transport' => 'failover',
                'mailers' => ['smtp_bad'],
            ],
            'mail.mailers.failover_unknown' => [
                'transport' => 'failover',
                'mailers' => ['unknown_nested'],
            ],
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        $invalidTimeoutRejected = false;
        try {
            Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
                new Email,
                ['mailer' => 'failover_bad_timeout']
            ));
        } catch (RuntimeException $exception) {
            $invalidTimeoutRejected = true;
            $this->assertStringContainsString('SMTP timeout', $exception->getMessage());
        }
        $this->assertTrue($invalidTimeoutRejected, 'Nested invalid SMTP timeout should be rejected.');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('known selected mailer');
        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'failover_unknown']
        ));
    }

    public function test_nested_unsupported_empty_and_malformed_lists_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.mailers.log_mailer' => [
                'transport' => 'log',
            ],
            'mail.mailers.failover_unsupported' => [
                'transport' => 'failover',
                'mailers' => ['log_mailer'],
            ],
            'mail.mailers.failover_empty' => [
                'transport' => 'failover',
                'mailers' => [],
            ],
            'mail.mailers.failover_malformed' => [
                'transport' => 'roundrobin',
                'mailers' => ['smtp', 123],
            ],
        ]);

        foreach (['failover_unsupported', 'failover_empty', 'failover_malformed'] as $mailer) {
            try {
                Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
                    new Email,
                    ['mailer' => $mailer]
                ));
            } catch (RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage());
                continue;
            }
            $this->fail('Invalid nested mailer '.$mailer.' should be rejected.');
        }
    }

    public function test_direct_helper_repeated_siblings_and_nested_errors(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.mailers.failover_smtp' => [
                'transport' => 'failover',
                'mailers' => ['smtp', 'smtp'],
            ],
            'mail.mailers.failover_empty' => [
                'transport' => 'failover',
                'mailers' => [],
            ],
            'mail.mailers.failover_malformed' => [
                'transport' => 'failover',
                'mailers' => ['smtp', 123],
            ],
            'mail.mailers.failover_unsupported' => [
                'transport' => 'failover',
                'mailers' => ['log_mailer'],
            ],
            'mail.mailers.log_mailer' => [
                'transport' => 'log',
            ],
        ]);

        $policy = app(MailTransportPolicy::class);
        $this->invokePrivateMailPolicy($policy, 'assertMailerSmtpTimeouts', ['failover_smtp']);

        foreach (['failover_empty', 'failover_malformed', 'failover_unsupported', 'unknown_nested'] as $mailer) {
            try {
                $this->invokePrivateMailPolicy($policy, 'assertMailerSmtpTimeouts', [$mailer]);
            } catch (RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage());
                continue;
            }
            $this->fail('Invalid nested mailer '.$mailer.' should be rejected.');
        }
    }

    public function test_direct_uses_non_delivering_helper_handles_siblings_and_cycles(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
            ],
            'mail.mailers.log_mailer' => [
                'transport' => 'log',
            ],
            'mail.mailers.failover_smtp' => [
                'transport' => 'failover',
                'mailers' => ['smtp', 'smtp'],
            ],
            'mail.mailers.failover_log' => [
                'transport' => 'failover',
                'mailers' => ['log_mailer', 'log_mailer'],
            ],
            'mail.mailers.failover_mixed' => [
                'transport' => 'failover',
                'mailers' => ['smtp', 'log_mailer'],
            ],
            'mail.mailers.failover_malformed' => [
                'transport' => 'failover',
                'mailers' => ['smtp', 123],
            ],
            'mail.mailers.failover_unknown' => [
                'transport' => 'failover',
                'mailers' => ['unknown_nested'],
            ],
            'mail.mailers.direct_cycle' => [
                'transport' => 'failover',
                'mailers' => ['direct_cycle'],
            ],
            'mail.mailers.indirect_a' => [
                'transport' => 'failover',
                'mailers' => ['indirect_b'],
            ],
            'mail.mailers.indirect_b' => [
                'transport' => 'roundrobin',
                'mailers' => ['indirect_a'],
            ],
        ]);

        $policy = app(MailTransportPolicy::class);
        $this->assertFalse(
            $this->invokePrivateMailPolicy($policy, 'usesNonDeliveringTransport', ['failover_smtp'])
        );
        $this->assertTrue(
            $this->invokePrivateMailPolicy($policy, 'usesNonDeliveringTransport', ['failover_log'])
        );
        $this->assertTrue(
            $this->invokePrivateMailPolicy($policy, 'usesNonDeliveringTransport', ['failover_mixed'])
        );
        $this->assertTrue(
            $this->invokePrivateMailPolicy($policy, 'usesNonDeliveringTransport', ['failover_malformed'])
        );
        $this->assertTrue(
            $this->invokePrivateMailPolicy($policy, 'usesNonDeliveringTransport', ['failover_unknown'])
        );

        foreach (['direct_cycle', 'indirect_a'] as $mailer) {
            try {
                $this->invokePrivateMailPolicy($policy, 'usesNonDeliveringTransport', [$mailer]);
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('cycle', strtolower($exception->getMessage()));
                continue;
            }
            $this->fail('Recursive mailer cycle '.$mailer.' should be rejected.');
        }
    }

    public function test_direct_and_indirect_mailer_cycles_are_rejected(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.direct_cycle' => [
                'transport' => 'failover',
                'mailers' => ['direct_cycle'],
            ],
            'mail.mailers.indirect_a' => [
                'transport' => 'failover',
                'mailers' => ['indirect_b'],
            ],
            'mail.mailers.indirect_b' => [
                'transport' => 'roundrobin',
                'mailers' => ['indirect_a'],
            ],
        ]);

        foreach (['direct_cycle', 'indirect_a'] as $mailer) {
            try {
                Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
                    new Email,
                    ['mailer' => $mailer]
                ));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('cycle', strtolower($exception->getMessage()));
                continue;
            }
            $this->fail('Recursive mailer cycle '.$mailer.' should be rejected.');
        }
    }

    public function test_nested_failover_and_roundrobin_mailers_are_validated(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => 20,
                'require_tls' => true,
            ],
            'mail.mailers.failover_smtp' => [
                'transport' => 'failover',
                'mailers' => ['smtp'],
            ],
            'mail.mailers.roundrobin_smtp' => [
                'transport' => 'roundrobin',
                'mailers' => ['smtp'],
            ],
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'failover_smtp']
        ));
        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'roundrobin_smtp']
        ));
        $this->assertTrue(true);
    }

    public function test_missing_and_unknown_selected_mailers_are_rejected_by_listener(): void
    {
        $this->configureValidProductionSettings();

        $missingRejected = false;
        try {
            Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
                new Email,
                []
            ));
        } catch (RuntimeException $exception) {
            $missingRejected = true;
            $this->assertStringContainsString('selected mailer identifier', $exception->getMessage());
        } catch (\Throwable $exception) {
            $this->fail('Missing selected mailer should produce a policy RuntimeException.');
        }
        $this->assertTrue($missingRejected, 'Missing selected mailer should be rejected.');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('known selected mailer');

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'unknown_smtp']
        ));
    }

    public function test_missing_mailer_identifier_is_allowed_in_local_development(): void
    {
        $this->setProcessEnvironment('APP_ENV', 'local');
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'false');
        config([
            'app.env' => 'local',
            'app.production_deployment' => false,
            'mail.default' => 'log',
        ]);

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            []
        ));
        $this->assertTrue(true);
    }

    public function test_leading_zero_timeout_is_numeric_normalized_by_listener(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('MAIL_TIMEOUT', '020');
        config([
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => 'smtp',
                'url' => null,
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'stallspace@example.test',
                'password' => 'configured-secret',
                'timeout' => '020',
                'require_tls' => true,
            ],
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        Event::dispatch(new \Illuminate\Mail\Events\MessageSending(
            new Email,
            ['mailer' => 'smtp']
        ));
        $this->assertTrue(true);
    }

    public function test_production_send_boundary_rejects_invalid_smtp_timeout(): void
    {
        $this->configureValidProductionSettings();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.scheme' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.gmail.com',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.require_tls' => true,
            'mail.mailers.smtp.username' => 'stallspace@example.test',
            'mail.mailers.smtp.password' => 'configured-secret',
            'mail.mailers.smtp.timeout' => 21,
            'mail.from.address' => 'stallspace@example.test',
            'mail.from.name' => 'StallSpace',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('resolved SMTP timeout');

        app(MailTransportPolicy::class)->assertProductionConfiguration();
    }

    public function test_non_database_queue_driver_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.connections.database.driver' => 'sync']);

        $this->assertConfigurationRejected('queue.connections.database.driver must be "database".');
    }

    public function test_queue_table_other_than_jobs_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.connections.database.table' => 'other_jobs']);

        $this->assertConfigurationRejected('DB_QUEUE_TABLE must be "jobs".');
    }

    public function test_queue_name_other_than_default_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.connections.database.queue' => 'other']);

        $this->assertConfigurationRejected('DB_QUEUE must be "default".');
    }

    public function test_failed_job_storage_must_use_database_uuids(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.failed.driver' => 'null']);

        $this->assertConfigurationRejected('QUEUE_FAILED_DRIVER must be "database-uuids".');
    }

    public function test_retry_after_below_90_seconds_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.connections.database.retry_after' => 89]);

        $exception = $this->assertConfigurationRejected(
            'DB_QUEUE_RETRY_AFTER must be the numeric value 90'
        );

        $this->assertStringContainsString(
            'DB_QUEUE_RETRY_AFTER must agree with the resolved Laravel configuration.',
            $exception->getMessage()
        );
    }

    public function test_non_integer_retry_after_environment_value_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        $this->setProcessEnvironment('DB_QUEUE_RETRY_AFTER', '90seconds');

        $this->assertConfigurationRejected('DB_QUEUE_RETRY_AFTER must be the numeric value 90');
    }

    public function test_retry_after_minimum_preserves_the_declared_timeout_margin(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.connections.database.retry_after' => 89]);

        $this->assertConfigurationRejected(
            'DB_QUEUE_RETRY_AFTER must be the numeric value 90'
        );
    }

    public function test_production_database_payload_uses_database_connection(): void
    {
        $this->configureValidProductionSettings();
        $queue = $this->usePayloadCapturingDatabaseConnection();

        Queue::connection('database')->push(new ProductionQueuePolicyProbeJob);

        $this->assertSame('database', $queue->getConnectionName());
        $this->assertCount(1, $queue->payloads);
    }

    public function test_production_default_database_rejects_explicit_sync_payload(): void
    {
        $this->configureValidProductionSettings();

        $this->assertQueuePayloadRejected(
            'sync',
            'Queue payload connection must be "database".'
        );
    }

    public function test_production_default_sync_rejects_payload(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.default' => 'sync']);

        $this->assertQueuePayloadRejected(
            'sync',
            'QUEUE_CONNECTION must be "database".'
        );
    }

    public function test_local_sync_job_payload_is_not_rejected(): void
    {
        $this->setProcessEnvironment('APP_ENV', 'local');
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'false');
        config([
            'app.env' => 'local',
            'app.production_deployment' => false,
            'queue.default' => 'sync',
            'cache.default' => 'file',
        ]);

        Queue::connection('sync')->push(new ProductionQueuePolicyProbeJob);

        $this->assertTrue(true);
    }

    public function test_invalid_production_configuration_prevents_payload_persistence(): void
    {
        $this->configureValidProductionSettings();
        config(['cache.default' => 'file']);
        $queue = $this->usePayloadCapturingDatabaseConnection();

        $this->assertQueuePayloadRejected(
            'database',
            'CACHE_STORE must be "database".'
        );
        $this->assertSame([], $queue->payloads);
    }

    public function test_valid_production_payload_contents_are_unchanged(): void
    {
        $this->configureValidProductionSettings();
        $queue = $this->usePayloadCapturingDatabaseConnection();

        Queue::connection('database')->push(new ProductionQueuePolicyProbeJob);

        $payload = json_decode($queue->payloads[0], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'uuid',
            'displayName',
            'job',
            'maxTries',
            'maxExceptions',
            'failOnTimeout',
            'countCrashesAsExceptions',
            'backoff',
            'timeout',
            'retryUntil',
            'deleteWhenMissingModels',
            'data',
            'createdAt',
            'delay',
        ], array_keys($payload));
        $this->assertSame(ProductionQueuePolicyProbeJob::class, $payload['displayName']);
        $this->assertSame('Illuminate\\Queue\\CallQueuedHandler@call', $payload['job']);
        $this->assertNull($payload['maxTries']);
        $this->assertNull($payload['maxExceptions']);
        $this->assertFalse($payload['failOnTimeout']);
        $this->assertFalse($payload['countCrashesAsExceptions']);
        $this->assertNull($payload['backoff']);
        $this->assertNull($payload['timeout']);
        $this->assertNull($payload['retryUntil']);
        $this->assertFalse($payload['deleteWhenMissingModels']);
        $this->assertSame([
            'commandName' => ProductionQueuePolicyProbeJob::class,
            'command' => serialize(new ProductionQueuePolicyProbeJob),
            'batchId' => null,
        ], $payload['data']);
        $this->assertNull($payload['delay']);
    }

    public function test_non_database_default_cache_store_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['cache.default' => 'file']);

        $this->assertConfigurationRejected('CACHE_STORE must be "database".');
    }

    public function test_non_database_driver_for_the_database_cache_store_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['cache.stores.database.driver' => 'file']);

        $this->assertConfigurationRejected('cache.stores.database.driver must be "database".');
    }

    public function test_timezone_other_than_asia_manila_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['app.timezone' => 'UTC']);

        $this->assertConfigurationRejected('APP_TIMEZONE must be "Asia/Manila".');
    }

    public function test_valid_production_configuration_passes(): void
    {
        $this->configureValidProductionSettings();

        app(ProductionQueueConfigurationPolicy::class)->assertValid();

        $this->assertTrue(true);
    }

    public function test_local_sync_queue_and_cache_settings_are_not_rejected(): void
    {
        $this->setProcessEnvironment('APP_ENV', 'local');
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'false');
        config([
            'app.env' => 'local',
            'app.production_deployment' => false,
            'app.timezone' => 'UTC',
            'queue.default' => 'sync',
            'cache.default' => 'file',
        ]);

        app(ProductionQueueConfigurationPolicy::class)->assertValid();

        $this->assertTrue(true);
    }

    public function test_validation_does_not_connect_to_database_or_require_queue_tables(): void
    {
        $this->configureValidProductionSettings();
        config([
            'database.default' => 'queue-policy-unavailable-connection',
            'database.connections.queue-policy-unavailable-connection' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
            'queue.failed.database' => 'queue-policy-unavailable-connection',
        ]);

        app(ProductionQueueConfigurationPolicy::class)->assertValid();

        $this->assertTrue(true);
    }

    public function test_conflicting_queue_database_connection_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.connections.database.connection' => 'other']);

        $this->assertConfigurationRejected(
            'queue.connections.database.connection must resolve to the configured database.default connection.'
        );
    }

    public function test_conflicting_cache_lock_connection_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['cache.stores.database.lock_connection' => 'other']);

        $this->assertConfigurationRejected(
            'cache.stores.database.lock_connection must resolve to the configured database.default connection.'
        );
    }

    public function test_conflicting_cache_database_connection_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['cache.stores.database.connection' => 'other']);

        $this->assertConfigurationRejected(
            'cache.stores.database.connection must resolve to the configured database.default connection.'
        );
    }

    public function test_valid_effective_worker_options_are_accepted_before_heartbeat(): void
    {
        $this->configureValidProductionSettings();
        $this->createProcessHeartbeatTable();

        Event::dispatch(new CommandStarting(
            'queue:work',
            $this->workerCommandInput([
                'connection' => 'database',
                '--queue' => 'default',
                '--timeout' => '60',
                '--sleep' => '3',
                '--tries' => '3',
            ]),
            new BufferedOutput
        ));

        Event::dispatch(new WorkerStarting(
            'database',
            'default',
            new WorkerOptions(timeout: 60, sleep: 3, maxTries: 3)
        ));

        $this->assertDatabaseCount('process_heartbeats', 1);
        $this->assertDatabaseHas('process_heartbeats', [
            'role' => 'worker',
            'stopped_at' => null,
        ]);
    }

    public function test_invalid_effective_worker_timeout_is_rejected_before_heartbeat(): void
    {
        $this->configureValidProductionSettings();
        $this->createProcessHeartbeatTable();

        try {
            Event::dispatch(new WorkerStarting(
                'database',
                'default',
                new WorkerOptions(timeout: 61, sleep: 3, maxTries: 3)
            ));
            $this->fail('Invalid worker options should be rejected before heartbeat recording.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'Worker timeout must be a positive integer no greater than 60 seconds.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('process_heartbeats', 0);
    }

    public function test_invalid_effective_worker_connection_and_queue_are_rejected(): void
    {
        $this->configureValidProductionSettings();

        try {
            app(ProductionQueueConfigurationPolicy::class)->assertWorkerOptionsAreValid(
                'redis',
                'priority',
                new WorkerOptions(timeout: 60, sleep: 3, maxTries: 3)
            );
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Worker connection must be "database".', $exception->getMessage());
            $this->assertStringContainsString('Worker queue must be "default".', $exception->getMessage());

            return;
        }

        $this->fail('A worker with an unapproved connection and queue should be rejected.');
    }

    public function test_invalid_worker_sleep_is_rejected(): void
    {
        $this->configureValidProductionSettings();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Worker sleep must be 3 seconds.');

        app(ProductionQueueConfigurationPolicy::class)->assertWorkerOptionsAreValid(
            'database',
            'default',
            new WorkerOptions(timeout: 60, sleep: 4, maxTries: 3)
        );
    }

    public function test_invalid_worker_retry_margin_is_rejected(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.connections.database.retry_after' => 80]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_QUEUE_RETRY_AFTER must be the numeric value 90');

        app(ProductionQueueConfigurationPolicy::class)->assertWorkerOptionsAreValid(
            'database',
            'default',
            new WorkerOptions(timeout: 60, sleep: 3, maxTries: 3)
        );
    }

    public function test_one_shot_worker_cli_overrides_are_validated(): void
    {
        $this->configureValidProductionSettings();
        $input = $this->workerCommandInput([
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--timeout' => '60',
            '--sleep' => '3',
            '--tries' => '3',
        ]);

        Event::dispatch(new CommandStarting('queue:work', $input, new BufferedOutput));

        $invalidInput = $this->workerCommandInput([
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--timeout' => '61',
            '--sleep' => '3',
            '--tries' => '3',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Worker timeout must be');

        Event::dispatch(new CommandStarting('queue:work', $invalidInput, new BufferedOutput));
    }

    public function test_queue_listener_cli_overrides_are_validated_at_startup(): void
    {
        $this->configureValidProductionSettings();
        $input = $this->workerCommandInput([
            'connection' => 'database',
            '--queue' => 'default',
            '--timeout' => '60',
            '--sleep' => '3',
            '--tries' => '2',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Worker tries must be 3.');

        Event::dispatch(new CommandStarting('queue:listen', $input, new BufferedOutput));
    }

    public function test_scheduler_startup_commands_reject_invalid_configuration(): void
    {
        $this->configureValidProductionSettings();
        config(['queue.default' => 'sync']);
        $this->createProcessHeartbeatTable();

        foreach (['schedule:work', 'schedule:run'] as $command) {
            try {
                Event::dispatch(new CommandStarting(
                    $command,
                    new ArrayInput([], new InputDefinition),
                    new BufferedOutput
                ));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('QUEUE_CONNECTION must be "database".', $exception->getMessage());

                continue;
            }

            $this->fail($command.' should reject invalid configuration before scheduled work.');
        }

        $this->assertDatabaseCount('process_heartbeats', 0);
    }

    public function test_direct_scheduled_command_is_protected_on_command_start(): void
    {
        $this->configureValidProductionSettings();
        config(['cache.default' => 'file']);
        $this->createProcessHeartbeatTable();

        try {
            Event::dispatch(new CommandStarting(
                'rental:send-payment-notifications',
                new ArrayInput([], new InputDefinition),
                new BufferedOutput
            ));
            $this->fail('Invalid cache configuration should be rejected before heartbeat recording.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('CACHE_STORE must be "database".', $exception->getMessage());
        }

        $this->assertDatabaseCount('process_heartbeats', 0);
    }

    public function test_scheduler_tick_guard_runs_before_heartbeat_recording(): void
    {
        $this->configureValidProductionSettings();
        config(['cache.default' => 'file']);
        $this->createProcessHeartbeatTable();

        try {
            Event::dispatch(new CommandStarting(
                'schedule:run',
                new ArrayInput([], new InputDefinition),
                new BufferedOutput
            ));
            $this->fail('Invalid cache configuration should be rejected before heartbeat recording.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('CACHE_STORE must be "database".', $exception->getMessage());
        }

        $this->assertDatabaseCount('process_heartbeats', 0);
    }

    public function test_local_worker_and_scheduler_settings_remain_permitted(): void
    {
        $this->setProcessEnvironment('APP_ENV', 'local');
        $this->setProcessEnvironment('APP_DEBUG', 'true');
        $this->setProcessEnvironment('STALLSPACE_PRODUCTION_DEPLOYMENT', 'false');
        config([
            'app.env' => 'local',
            'app.production_deployment' => false,
            'app.timezone' => 'UTC',
            'queue.default' => 'sync',
            'cache.default' => 'file',
        ]);

        $this->assertFalse(
            app(ProductionQueueConfigurationPolicy::class)->isProductionDeployment()
        );
        app(ProductionQueueConfigurationPolicy::class)->assertValid();
        app(ProductionQueueConfigurationPolicy::class)->assertConsoleCommandStartupIsValid(
            'schedule:run',
            new ArrayInput([], new InputDefinition)
        );
    }

    private function createProcessHeartbeatTable(): void
    {
        Schema::create('process_heartbeats', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('role', 20);
            $table->string('instance_identifier', 191)->nullable();
            $table->string('hostname', 255)->nullable();
            $table->unsignedInteger('process_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('heartbeat_at');
            $table->timestamp('stopped_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(
                ['role', 'heartbeat_at'],
                'process_heartbeats_role_heartbeat_idx'
            );
            $table->index(
                ['role', 'stopped_at', 'heartbeat_at'],
                'process_heartbeats_role_stopped_heartbeat_idx'
            );
        });
    }

    private function configureValidProductionSettings(): void
    {
        foreach ([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'STALLSPACE_PRODUCTION_DEPLOYMENT' => 'true',
            'APP_TIMEZONE' => 'Asia/Manila',
            'QUEUE_CONNECTION' => 'database',
            'DB_QUEUE' => 'default',
            'DB_QUEUE_TABLE' => 'jobs',
            'DB_QUEUE_RETRY_AFTER' => '90',
            'QUEUE_FAILED_DRIVER' => 'database-uuids',
            'CACHE_STORE' => 'database',
            'MAIL_TIMEOUT' => '20',
        ] as $key => $value) {
            $this->setProcessEnvironment($key, $value);
        }

        config([
            'app.env' => 'production',
            'app.production_deployment' => true,
            'app.debug' => false,
            'app.timezone' => 'Asia/Manila',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
            'queue.default' => 'database',
            'queue.connections.database.driver' => 'database',
            'queue.connections.database.connection' => null,
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.queue' => 'default',
            'queue.connections.database.retry_after' => 90,
            'queue.failed.driver' => 'database-uuids',
            'queue.failed.database' => 'sqlite',
            'cache.default' => 'database',
            'cache.stores.database.driver' => 'database',
            'cache.stores.database.connection' => null,
            'cache.stores.database.lock_connection' => null,
            'mail.mailers.smtp.timeout' => 20,
        ]);
    }

    private function invokePrivateMailPolicy(
        MailTransportPolicy $policy,
        string $method,
        array $arguments
    ): mixed {
        $reflection = new \ReflectionMethod(MailTransportPolicy::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($policy, $arguments);
    }

    private function setProcessEnvironment(string $key, string $value): void
    {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function unsetProcessEnvironment(string $key): void
    {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }

    private function workerCommandInput(array $parameters): ArrayInput
    {
        return new ArrayInput($parameters, new InputDefinition([
            new InputArgument('connection', InputArgument::OPTIONAL),
            new InputOption('queue', null, InputOption::VALUE_REQUIRED, '', null),
            new InputOption('once', null, InputOption::VALUE_NONE),
            new InputOption('timeout', null, InputOption::VALUE_REQUIRED, '', 60),
            new InputOption('sleep', null, InputOption::VALUE_REQUIRED, '', 3),
            new InputOption('tries', null, InputOption::VALUE_REQUIRED, '', 1),
        ]));
    }

    private function assertConfigurationRejected(string $message): RuntimeException
    {
        try {
            app(ProductionQueueConfigurationPolicy::class)->assertValid();
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return $exception;
        }

        $this->fail('Invalid production configuration should be rejected.');
    }

    private function assertQueuePayloadRejected(string $connection, string $message): void
    {
        try {
            Queue::connection($connection)->push(new ProductionQueuePolicyProbeJob);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }

        $this->fail('Invalid production configuration should reject job payload creation.');
    }

    private function usePayloadCapturingDatabaseConnection(): PayloadCapturingDatabaseQueue
    {
        $queue = new PayloadCapturingDatabaseQueue(
            new Connection(null, 'stallspace-queue-policy-tests'),
            'jobs',
            'default',
            90,
            false
        );

        Queue::extend('database', static function () use ($queue) {
            return new class($queue) implements ConnectorInterface {
                public function __construct(private PayloadCapturingDatabaseQueue $queue) {}

                public function connect(array $config)
                {
                    return $this->queue;
                }
            };
        });

        return $queue;
    }
}

final class ProductionQueuePolicyProbeJob implements ShouldQueue
{
    public function handle(): void
    {
    }
}

final class PayloadCapturingDatabaseQueue extends DatabaseQueue
{
    public array $payloads = [];

    protected function pushToDatabase($queue, $payload, $delay = 0, $attempts = 0)
    {
        $this->payloads[] = $payload;

        return count($this->payloads);
    }
}
