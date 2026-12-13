<?php

namespace App\Providers;

use App\Models\MarketStaff;
use App\Support\AdminLoginAttemptLimiter;
use App\Support\AuditLogger;
use App\Support\MailTransportPolicy;
use App\Support\MarketStaffLoginAttemptLimiter;
use App\Support\ProcessHeartbeatRecorder;
use App\Support\ProductionQueueConfigurationPolicy;
use App\Support\ScheduledTaskRunRecorder;
use App\Support\SuperAdminLoginAttemptLimiter;
use App\View\Composers\PortalNotificationComposer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View as ViewInstance;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProcessHeartbeatRecorder::class);
        $this->app->singleton(ScheduledTaskRunRecorder::class);
    }

    public function boot(): void
    {
        Queue::createPayloadUsing(static function ($connection, $queue, $payload): array {
            app(ProductionQueueConfigurationPolicy::class)->assertPayloadConnectionIsValid($connection);

            return [];
        });

        Event::listen(
            WorkerStarting::class,
            static function (WorkerStarting $event): void {
                app(ProductionQueueConfigurationPolicy::class)->assertWorkerOptionsAreValid(
                    (string) $event->connectionName,
                    (string) $event->queue,
                    $event->workerOptions
                );
                app(ProcessHeartbeatRecorder::class)->workerStarted($event);
            }
        );
        Event::listen(
            Looping::class,
            static function (Looping $event): void {
                app(ProcessHeartbeatRecorder::class)->workerLooping($event);
            }
        );
        Event::listen(
            JobPopped::class,
            static function (JobPopped $event): void {
                app(ProcessHeartbeatRecorder::class)->workerJobPopped($event);
            }
        );
        Event::listen(
            JobProcessing::class,
            static function (JobProcessing $event): void {
                app(ProcessHeartbeatRecorder::class)->workerJobProcessing($event);
            }
        );
        Event::listen(
            JobProcessed::class,
            static function (JobProcessed $event): void {
                app(ProcessHeartbeatRecorder::class)->workerJobProcessed($event);
            }
        );
        Event::listen(
            JobExceptionOccurred::class,
            static function (JobExceptionOccurred $event): void {
                app(ProcessHeartbeatRecorder::class)->workerJobExceptionOccurred($event);
            }
        );
        Event::listen(
            WorkerStopping::class,
            static function (WorkerStopping $event): void {
                app(ProcessHeartbeatRecorder::class)->workerStopped($event);
            }
        );
        Event::listen(
            CommandStarting::class,
            static function (CommandStarting $event): void {
                app(ProductionQueueConfigurationPolicy::class)->assertConsoleCommandStartupIsValid(
                    $event->command,
                    $event->input
                );
                app(ProcessHeartbeatRecorder::class)->schedulerCommandStarting($event);
            }
        );
        Event::listen(
            CommandFinished::class,
            static function (CommandFinished $event): void {
                if ($event->command !== 'schedule:run') {
                    return;
                }

                $heartbeats = app(ProcessHeartbeatRecorder::class);
                $schedulerTickId = $heartbeats->currentSchedulerTickId();
                $heartbeats->schedulerCommandFinished($event);
                app(ScheduledTaskRunRecorder::class)->schedulerTickFinished($schedulerTickId);
            }
        );
        Event::listen(
            ScheduledTaskStarting::class,
            static function (ScheduledTaskStarting $event): void {
                app(ScheduledTaskRunRecorder::class)->starting($event);
            }
        );
        Event::listen(
            ScheduledTaskFinished::class,
            static function (ScheduledTaskFinished $event): void {
                app(ScheduledTaskRunRecorder::class)->finished($event);
            }
        );
        Event::listen(
            ScheduledTaskFailed::class,
            static function (ScheduledTaskFailed $event): void {
                app(ScheduledTaskRunRecorder::class)->failed($event);
            }
        );
        Event::listen(
            ScheduledTaskSkipped::class,
            static function (ScheduledTaskSkipped $event): void {
                app(ScheduledTaskRunRecorder::class)->skipped($event);
            }
        );

        Event::listen(
            MessageSending::class,
            static function (MessageSending $event): void {
                $mailer = $event->data['mailer'] ?? null;
                app(MailTransportPolicy::class)->assertProductionConfiguration(
                    is_string($mailer) ? $mailer : ''
                );
            }
        );

        View::composer([
            'super-admin.layouts.app',
            'layouts.admin',
            'market-staff.layouts.app',
            'layouts.vendor',
        ], PortalNotificationComposer::class);

        $vendorEmailThrottleKey = static function (Request $request): string {
            $email = $request->input('email');

            return is_string($email)
                ? hash('sha256', mb_strtolower(trim($email)))
                : hash('sha256', '');
        };

        $formatThrottleWait = static function (int $seconds): string {
            $minutes = intdiv($seconds, 60);
            $remainingSeconds = $seconds % 60;
            $duration = [];

            if ($minutes > 0) {
                $duration[] = $minutes.' minute'.($minutes === 1 ? '' : 's');
            }

            if ($remainingSeconds > 0) {
                $duration[] = $remainingSeconds.' second'.($remainingSeconds === 1 ? '' : 's');
            }

            return implode(' and ', $duration);
        };

        $vendorOtpThrottleResponse = static function (Request $request, array $headers) use ($formatThrottleWait) {
            $retryAfter = filter_var($headers['Retry-After'] ?? null, FILTER_VALIDATE_INT);
            $wait = is_int($retryAfter) && $retryAfter > 0
                ? $formatThrottleWait($retryAfter)
                : 'a short while';
            $isVerification = $request->routeIs('vendor.login.verify');
            $message = $isVerification
                ? "Too many verification attempts. Please wait {$wait} before trying again."
                : "Too many sign-in code requests. Please wait {$wait} before trying again.";
            $email = $request->input('email');

            return response()->view(
                $isVerification ? 'vendor.login-code' : 'vendor.login',
                [
                    'rateLimitMessage' => $message,
                    'rateLimitEmail' => is_string($email) ? trim($email) : '',
                ],
                429,
                $headers
            );
        };

        RateLimiter::for('vendor-registration', function (Request $request) use ($vendorEmailThrottleKey) {
            return [
                Limit::perMinute(10)->by('vendor-registration:ip:'.$request->ip()),
                Limit::perMinutes(5, 3)->by('vendor-registration:email:'.$vendorEmailThrottleKey($request)),
            ];
        });

        RateLimiter::for('vendor-login-code-request', function (Request $request) use (
            $vendorEmailThrottleKey,
            $vendorOtpThrottleResponse
        ) {
            return [
                Limit::perMinute(10)
                    ->by('vendor-login-code-request:ip:'.$request->ip())
                    ->response($vendorOtpThrottleResponse),
                Limit::perMinutes(5, 3)
                    ->by('vendor-login-code-request:email:'.$vendorEmailThrottleKey($request))
                    ->response($vendorOtpThrottleResponse),
            ];
        });

        RateLimiter::for('vendor-login-code-verify', function (Request $request) use (
            $vendorEmailThrottleKey,
            $vendorOtpThrottleResponse
        ) {
            $failed = fn () => $request->attributes->get('vendor_code_verify_failed') === true;

            return [
                Limit::perMinute(10)
                    ->by('vendor-login-code-verify:ip:'.$request->ip())
                    ->after($failed)
                    ->response($vendorOtpThrottleResponse),
                Limit::perMinute(5)
                    ->by('vendor-login-code-verify:email:'.$vendorEmailThrottleKey($request))
                    ->after($failed)
                    ->response($vendorOtpThrottleResponse),
            ];
        });

        RateLimiter::for('admin-login', function (Request $request) {
            $failed = fn () => $request->attributes->get('admin_login_failed') === true;
            $response = function (Request $request, array $headers) {
                $retryAfter = (int) ($headers['Retry-After'] ?? 60);
                AuditLogger::recordFailedLogin($request, 'market_administrator');

                return response()->view('auth.admin-login', [
                    'errors' => (new ViewErrorBag)->put('default', new MessageBag([
                        'login_id' => "Too many login attempts. Please try again in {$retryAfter} seconds.",
                    ])),
                ], 429, $headers);
            };

            return [
                Limit::perMinute(5)
                    ->by(AdminLoginAttemptLimiter::key($request))
                    ->after($failed)
                    ->response($response),
                Limit::perMinute(10)
                    ->by(AdminLoginAttemptLimiter::ipKey($request))
                    ->after($failed)
                    ->response($response),
            ];
        });

        RateLimiter::for('super-admin-login', function (Request $request) {
            $failed = fn () => $request->attributes->get('super_admin_login_failed') === true;
            $response = function (Request $request, array $headers) {
                $retryAfter = (int) ($headers['Retry-After'] ?? 60);
                AuditLogger::recordFailedLogin($request, 'super_admin');

                return response()->view('super-admin.auth.login', [
                    'errors' => (new ViewErrorBag)->put('default', new MessageBag([
                        'login_id' => "Too many login attempts. Please try again in {$retryAfter} seconds.",
                    ])),
                ], 429, $headers);
            };

            return [
                Limit::perMinute(5)
                    ->by(SuperAdminLoginAttemptLimiter::key($request))
                    ->after($failed)
                    ->response($response),
                Limit::perMinute(10)
                    ->by(SuperAdminLoginAttemptLimiter::ipKey($request))
                    ->after($failed)
                    ->response($response),
            ];
        });

        RateLimiter::for('market-staff-login', function (Request $request) {
            return Limit::perMinute(5)
                ->by(MarketStaffLoginAttemptLimiter::key($request))
                ->after(fn () => $request->attributes->get('market_staff_login_failed') === true)
                ->response(function (Request $request, array $headers) {
                    $retryAfter = (int) ($headers['Retry-After'] ?? 60);
                    AuditLogger::recordFailedLogin($request, 'market_staff');

                    return response()->view('market-staff.auth.login', [
                        'errors' => (new ViewErrorBag)->put('default', new MessageBag([
                            'username' => "Too many login attempts. Please try again in {$retryAfter} seconds.",
                        ])),
                    ], 429, $headers);
                });
        });

        View::composer([
            'market-staff.layouts.app',
            'market-staff.notifications.index',
        ], function (ViewInstance $view): void {
            $request = request();

            if (! $request->attributes->has('market_staff_unread_notification_count')) {
                $marketStaff = $request->attributes->get('market_staff');
                $unreadNotificationCount = $marketStaff instanceof MarketStaff
                    && Schema::hasTable('notifications')
                        ? $marketStaff->unreadNotifications()->count()
                        : 0;

                $request->attributes->set(
                    'market_staff_unread_notification_count',
                    $unreadNotificationCount
                );
            }

            $view->with(
                'unreadNotificationCount',
                $request->attributes->get('market_staff_unread_notification_count')
            );
        });
    }
}
