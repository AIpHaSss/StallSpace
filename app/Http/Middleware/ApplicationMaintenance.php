<?php

namespace App\Http\Middleware;

use App\Support\SystemSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApplicationMaintenance
{
    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->is('super-admin', 'super-admin/*')
            || ! app(SystemSettings::class)->maintenanceEnabled()
        ) {
            return $next($request);
        }

        return response()
            ->view('errors.system-maintenance', [
                'systemName' => app(SystemSettings::class)->systemName(),
            ], Response::HTTP_SERVICE_UNAVAILABLE)
            ->header('Retry-After', '300');
    }
}
