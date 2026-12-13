<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AuthController;
use App\Support\AdminLoginAttemptLimiter;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class AdminLoginRateLimitTest extends TestCase
{
    public function test_admin_login_is_accessible_and_only_five_failed_attempts_per_login_id_are_allowed_per_minute(): void
    {
        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSeeText('Login ID')
            ->assertSee('placeholder="ADM-0001"', false)
            ->assertDontSee('name="username"', false);

        $this->withServerVariables(['REMOTE_ADDR' => inet_ntop(random_bytes(16))]);

        $controller = Mockery::mock(AuthController::class)->makePartial();
        $controller->shouldReceive('login')
            ->andReturnUsing(function (Request $request) {
                $request->attributes->set('admin_login_failed', true);

                return back()->withErrors(['login_id' => 'Invalid credentials.']);
            });

        $this->app->instance(AuthController::class, $controller);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('admin.login.submit'), [
                'login_id' => 'ADM-0001',
                'password' => 'invalid',
            ])->assertRedirect(route('admin.login'));
        }

        $this->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'invalid',
        ])
            ->assertStatus(429)
            ->assertSee('Too many login attempts');
    }

    public function test_successful_login_clears_failed_attempts_for_the_login_id_and_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => inet_ntop(random_bytes(16))]);

        $controller = Mockery::mock(AuthController::class)->makePartial();
        $controller->shouldReceive('login')
            ->andReturnUsing(function (Request $request) {
                if ($request->input('password') === 'valid') {
                    AdminLoginAttemptLimiter::clear($request);

                    return redirect()->route('admin.dashboard');
                }

                $request->attributes->set('admin_login_failed', true);

                return back()->withErrors(['login_id' => 'Invalid credentials.']);
            });

        $this->app->instance(AuthController::class, $controller);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->from(route('admin.login'))->post(route('admin.login.submit'), [
                'login_id' => 'ADM-0001',
                'password' => 'invalid',
            ])->assertRedirect(route('admin.login'));
        }

        $this->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'valid',
        ])->assertRedirect(route('admin.dashboard'));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('admin.login'))->post(route('admin.login.submit'), [
                'login_id' => 'ADM-0001',
                'password' => 'invalid',
            ])->assertRedirect(route('admin.login'));
        }

        $this->from(route('admin.login'))->post(route('admin.login.submit'), [
            'login_id' => 'ADM-0001',
            'password' => 'invalid',
        ])->assertStatus(429);
    }

    public function test_admin_ip_throttle_covers_attempts_across_different_login_ids(): void
    {
        $ipAddress = inet_ntop(random_bytes(16));
        $this->withServerVariables(['REMOTE_ADDR' => $ipAddress]);

        $controller = Mockery::mock(AuthController::class)->makePartial();
        $controller->shouldReceive('login')
            ->andReturnUsing(function (Request $request) {
                $request->attributes->set('admin_login_failed', true);

                return back()->withErrors(['login_id' => 'Invalid credentials.']);
            });

        $this->app->instance(AuthController::class, $controller);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->from(route('admin.login'))
                ->post(route('admin.login.submit'), [
                    'login_id' => 'ADM-'.str_pad((string) $attempt, 4, '0', STR_PAD_LEFT),
                    'password' => 'invalid',
                ])
                ->assertRedirect(route('admin.login'));
        }

        $this->from(route('admin.login'))
            ->post(route('admin.login.submit'), [
                'login_id' => 'ADM-0011',
                'password' => 'invalid',
            ])
            ->assertStatus(429)
            ->assertSee('Too many login attempts');
    }
}
