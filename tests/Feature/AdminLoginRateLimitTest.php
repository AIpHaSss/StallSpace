<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AuthController;
use App\Support\AdminLoginAttemptLimiter;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class AdminLoginRateLimitTest extends TestCase
{
    public function test_admin_login_is_accessible_and_only_five_failed_attempts_are_allowed_per_minute(): void
    {
        $this->get(route('admin.login'))->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => inet_ntop(random_bytes(16))]);

        $controller = Mockery::mock(AuthController::class)->makePartial();
        $controller->shouldReceive('login')
            ->andReturnUsing(function (Request $request) {
                $request->attributes->set('admin_login_failed', true);

                return back()->withErrors(['username' => 'Invalid credentials.']);
            });

        $this->app->instance(AuthController::class, $controller);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('admin.login.submit'), [
                'username' => 'test',
                'password' => 'invalid',
            ])->assertRedirect(route('admin.login'));
        }

        $this->post(route('admin.login.submit'), [
            'username' => 'test',
            'password' => 'invalid',
        ])
            ->assertStatus(429)
            ->assertSee('Too many login attempts');
    }

    public function test_successful_login_clears_failed_attempts_for_the_username_and_ip(): void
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

                return back()->withErrors(['username' => 'Invalid credentials.']);
            });

        $this->app->instance(AuthController::class, $controller);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->from(route('admin.login'))->post(route('admin.login.submit'), [
                'username' => 'test',
                'password' => 'invalid',
            ])->assertRedirect(route('admin.login'));
        }

        $this->post(route('admin.login.submit'), [
            'username' => 'test',
            'password' => 'valid',
        ])->assertRedirect(route('admin.dashboard'));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('admin.login'))->post(route('admin.login.submit'), [
                'username' => 'test',
                'password' => 'invalid',
            ])->assertRedirect(route('admin.login'));
        }

        $this->from(route('admin.login'))->post(route('admin.login.submit'), [
            'username' => 'test',
            'password' => 'invalid',
        ])->assertStatus(429);
    }
}
