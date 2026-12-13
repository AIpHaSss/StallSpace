<?php

use App\Http\Middleware\ApplicationMaintenance;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureMarketStaff;
use App\Http\Middleware\EnsureVendor;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            ApplicationMaintenance::class,
        ]);

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'market-staff' => EnsureMarketStaff::class,
            'vendor' => EnsureVendor::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
