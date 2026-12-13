<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlaceholderController extends Controller
{
    private const SECTIONS = [
        'stalls' => 'My Stalls',
        'reservations' => 'Reservations',
        'payments' => 'Payments',
    ];

    public function stalls(Request $request): View
    {
        return $this->show($request, 'stalls');
    }

    public function reservations(Request $request): View
    {
        return $this->show($request, 'reservations');
    }

    public function payments(Request $request): View
    {
        return $this->show($request, 'payments');
    }

    private function show(Request $request, string $section): View
    {
        $marketStaff = $request->attributes->get('market_staff');
        abort_unless($marketStaff instanceof MarketStaff, 403);

        return view('market-staff.placeholder', [
            'marketStaff' => $marketStaff,
            'sectionTitle' => self::SECTIONS[$section],
        ]);
    }
}
