<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\SystemHealthMonitor;
use Illuminate\Http\Response;

class SystemHealthController extends Controller
{
    public function index(SystemHealthMonitor $monitor): Response
    {
        return response()
            ->view('super-admin.system-health', [
                'health' => $monitor->inspect(),
            ])
            ->header('Cache-Control', 'private, no-store');
    }
}
