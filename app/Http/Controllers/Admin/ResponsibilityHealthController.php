<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Services\ResponsibilityHealthQueryService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResponsibilityHealthController extends Controller
{
    public function index(
        Request $request,
        ResponsibilityHealthQueryService $health
    ) {
        abort_unless(
            $request->attributes->get('administrator') instanceof Administrator,
            403
        );

        $validated = $request->validate([
            'scope' => ['nullable', Rule::in(array_keys(ResponsibilityHealthQueryService::SCOPES))],
            'issue_category' => ['nullable', Rule::in(array_keys(ResponsibilityHealthQueryService::CATEGORIES))],
            'staff_id' => ['nullable', 'integer', 'min:1', 'exists:market_staff,staff_id'],
            'stall_id' => ['nullable', 'integer', 'min:1', 'exists:stall,stall_id'],
            'request_source' => ['nullable', Rule::in(ReservationRequest::SOURCES)],
            'request_status' => ['nullable', Rule::in([
                ...ReservationRequest::STATUSES,
                'Unknown',
            ])],
            'reservation_status' => ['nullable', Rule::in([
                ...Reservation::STATUSES,
                'Unknown',
            ])],
            'finalization_status' => ['nullable', Rule::in(['finalized', 'unfinalized'])],
            'submitted_from' => ['nullable', 'date_format:Y-m-d'],
            'submitted_to' => ['nullable', 'date_format:Y-m-d'],
            'rental_from' => ['nullable', 'date_format:Y-m-d'],
            'rental_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        foreach ([
            ['submitted_from', 'submitted_to'],
            ['rental_from', 'rental_to'],
        ] as [$from, $to]) {
            if (
                isset($validated[$from], $validated[$to])
                && $validated[$to] < $validated[$from]
            ) {
                throw ValidationException::withMessages([
                    $to => "The {$to} date must be on or after {$from}.",
                ]);
            }
        }

        $validated['scope'] ??= match ($validated['issue_category'] ?? null) {
            'stale_dates' => 'stale_dates',
            'closed_exception' => 'closed',
            'historical' => 'history',
            'verification_pending', 'verification_rejected' => 'workflow',
            default => 'actionable',
        };

        return view('admin.responsibility-health.index', [
            ...$health->dashboard($validated),
            'categories' => ResponsibilityHealthQueryService::CATEGORIES,
            'scopes' => ResponsibilityHealthQueryService::SCOPES,
            'staffOptions' => MarketStaff::query()
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get([
                    'staff_id',
                    'first_name',
                    'last_name',
                    'status',
                    'activation_required',
                ]),
            'requestSources' => ReservationRequest::SOURCES,
            'requestStatuses' => ReservationRequest::STATUSES,
            'reservationStatuses' => Reservation::STATUSES,
        ]);
    }
}
