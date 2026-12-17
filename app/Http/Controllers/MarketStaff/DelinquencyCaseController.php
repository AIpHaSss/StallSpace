<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\DelinquencyCase;
use App\Models\InstallmentScheduleItem;
use App\Models\MarketStaff;
use App\Services\AdminNotificationEmailService;
use App\Support\PortalNotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DelinquencyCaseController extends Controller
{
    public function index(Request $request): View
    {
        $staff = $this->marketStaff($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(DelinquencyCase::STATUSES)],
        ]);

        $query = $this->assignedCases($staff)
            ->with([
                'vendor',
                'reservation.stallResponsibilities.stall',
                'reservation.stallResponsibilities.responsibleStaff',
                'installment',
            ]);

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery
                    ->whereHas('vendor', function (Builder $vendorQuery) use ($search): void {
                        $vendorQuery->where('first_name', 'like', "%{$search}%")
                            ->orWhere('middle_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('business_name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('reservation.stallResponsibilities.stall', function (Builder $stallQuery) use ($search): void {
                        $stallQuery->where('stall_number', 'like', "%{$search}%")
                            ->orWhere('map_id', 'like', "%{$search}%");
                    });

                $caseNumber = preg_replace('/^DLQ-/i', '', $search) ?? $search;
                $caseNumber = ltrim($caseNumber, '0');

                if ($caseNumber !== '' && ctype_digit($caseNumber)) {
                    $searchQuery->orWhere('case_id', (int) $caseNumber)
                        ->orWhere('reservation_id', (int) $caseNumber);
                }
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('case_status', $filters['status']);
        }

        $cases = $query
            ->orderByRaw("CASE WHEN case_status = 'Resolved' THEN 1 ELSE 0 END")
            ->orderBy('original_due_date')
            ->orderByDesc('case_id')
            ->paginate(12)
            ->withQueryString();

        $endorsedCaseIds = $this->endorsedCaseIds($cases->getCollection()->pluck('case_id')->all());

        return view('market-staff.delinquency-cases.index', [
            'marketStaff' => $staff,
            'cases' => $cases,
            'filters' => $filters,
            'statuses' => DelinquencyCase::STATUSES,
            'endorsedCaseIds' => $endorsedCaseIds,
        ]);
    }

    public function show(Request $request, int $caseId): View
    {
        $staff = $this->marketStaff($request);
        $case = $this->assignedCases($staff)
            ->with([
                'vendor',
                'reservation.stallResponsibilities.stall',
                'reservation.stallResponsibilities.responsibleStaff',
                'installment',
            ])
            ->whereKey($caseId)
            ->firstOrFail();
        $endorsementHistory = $this->endorsementHistory($case->case_id);
        $currentBalance = $case->installment?->outstanding_balance
            ?? (float) $case->current_outstanding_balance;

        return view('market-staff.delinquency-cases.show', [
            'marketStaff' => $staff,
            'case' => $case,
            'endorsementHistory' => $endorsementHistory,
            'currentBalance' => $currentBalance,
            'canEndorse' => $case->case_status !== 'Resolved'
                && $currentBalance > 0
                && $endorsementHistory->isEmpty(),
        ]);
    }

    public function endorse(
        Request $request,
        int $caseId,
        PortalNotificationService $notifications,
        AdminNotificationEmailService $adminEmails
    ): RedirectResponse {
        $staff = $this->marketStaff($request);
        $data = $request->validate([
            'remarks' => ['required', 'string', 'max:3000'],
        ]);
        $remarks = trim($data['remarks']);

        if ($remarks === '') {
            throw ValidationException::withMessages([
                'remarks' => 'Endorsement remarks are required.',
            ]);
        }

        $endorsement = DB::transaction(function () use ($request, $staff, $caseId, $remarks, $notifications): array {
            $case = $this->assignedCases($staff)
                ->whereKey($caseId)
                ->lockForUpdate()
                ->firstOrFail();

            $assignedRows = DB::table('reservation_stall')
                ->where('reservation_id', $case->reservation_id)
                ->where('responsible_staff_id', $staff->staff_id)
                ->lockForUpdate()
                ->get();

            if ($assignedRows->isEmpty()) {
                abort(404);
            }

            if ($case->case_status === 'Resolved') {
                throw ValidationException::withMessages([
                    'endorsement' => 'Resolved delinquency cases cannot be endorsed.',
                ]);
            }

            $existingEndorsement = DB::table('audit_logs')
                ->where('module', 'Rental Delinquency')
                ->where('action', 'delinquency_case_endorsed')
                ->where('affected_record_id', (string) $case->case_id)
                ->exists();

            if ($existingEndorsement) {
                throw ValidationException::withMessages([
                    'endorsement' => 'This delinquency case has already been endorsed.',
                ]);
            }

            $installment = InstallmentScheduleItem::query()
                ->whereKey($case->installment_id)
                ->lockForUpdate()
                ->firstOrFail();
            $balanceAtEndorsement = $installment->outstanding_balance;

            if ($balanceAtEndorsement <= 0) {
                throw ValidationException::withMessages([
                    'endorsement' => 'This installment has been fully paid and cannot be endorsed.',
                ]);
            }

            $administrator = $case->assignedAdministrator()
                ->where('is_active', true)
                ->first();

            if (! $administrator) {
                $administrator = Administrator::query()
                    ->where('is_active', true)
                    ->orderBy('admin_id')
                    ->first();
            }

            if (! $administrator) {
                throw ValidationException::withMessages([
                    'endorsement' => 'No active Market Admin is available to receive this endorsement.',
                ]);
            }

            $vendorName = $case->vendor?->full_name ?? 'Vendor unavailable';
            $reservationReference = $case->reservation?->code
                ?? 'Reservation #'.$case->reservation_id;
            $staffName = $staff->full_name;
            $description = "Endorsed {$case->code} to Market Admin. "
                ."Staff ID: {$staff->staff_id}; Staff: {$staffName}. "
                ."Vendor ID: {$case->vendor_id}; Vendor: {$vendorName}. "
                ."Reservation ID: {$case->reservation_id}; Reference: {$reservationReference}. "
                .'Outstanding balance at endorsement: PHP '
                .number_format($balanceAtEndorsement, 2).'. '
                .'Remarks: '.$remarks;

            DB::table('audit_logs')->insert([
                'actor_type' => 'market_staff',
                'actor_id' => $staff->staff_id,
                'actor_name' => $staffName,
                'action' => 'delinquency_case_endorsed',
                'module' => 'Rental Delinquency',
                'description' => $description,
                'affected_record_id' => (string) $case->case_id,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            $stallNumbers = $case->reservation
                ->stallResponsibilities
                ->map(fn ($row) => $row->stall?->stall_number)
                ->filter()
                ->unique()
                ->implode(', ');

            $notifications->send(
                $administrator,
                category: 'rental_delinquency.case_endorsed',
                title: 'Delinquency case endorsed',
                message: "{$case->code} was endorsed by {$staffName} for {$vendorName}, "
                    ."reservation {$reservationReference}; stall(s): "
                    .($stallNumbers !== '' ? $stallNumbers : 'Not recorded')
                    .'; outstanding balance at endorsement: PHP '
                    .number_format($balanceAtEndorsement, 2)
                    .'. Remarks: '.$remarks,
                relatedRecordType: 'delinquency_case',
                relatedRecordId: (int) $case->case_id,
                destinationRoute: 'admin.delinquency-cases.show',
                destinationParameters: ['caseId' => (int) $case->case_id],
                displayReference: $case->code,
            );

            return [
                'case_code' => $case->code,
                'vendor_name' => $vendorName,
                'reservation_reference' => $reservationReference,
                'stall_numbers' => $stallNumbers !== '' ? $stallNumbers : 'Not recorded',
                'outstanding_balance' => $balanceAtEndorsement,
                'original_due_date' => $case->original_due_date->format('M d, Y'),
                'grace_period_expires_on' => $case->grace_period_expires_on->format('M d, Y'),
            ];
        });

        $adminEmails->sendToAdministrators(
            eventType: 'rental_delinquency.case_endorsed',
            subject: 'Delinquency case endorsed for review',
            message: "{$endorsement['case_code']} was endorsed for {$endorsement['vendor_name']} "
                ."({$endorsement['reservation_reference']}), stall(s) {$endorsement['stall_numbers']}. "
                ."Original due date: {$endorsement['original_due_date']}; grace deadline: "
                ."{$endorsement['grace_period_expires_on']}. "
                .'Outstanding balance at endorsement: PHP '
                .number_format((float) $endorsement['outstanding_balance'], 2).'.',
            actionLabel: 'Review delinquency cases',
            actionUrl: route('admin.delinquency-cases.index'),
        );

        return redirect()
            ->route('market-staff.delinquency-cases.show', $caseId)
            ->with('success', 'Delinquency case endorsed to Market Admin.');
    }

    private function assignedCases(MarketStaff $staff): Builder
    {
        return DelinquencyCase::query()
            ->where(function (Builder $query) use ($staff): void {
                $query->where('operational_staff_id', $staff->staff_id)
                    ->orWhere(function (Builder $legacyQuery) use ($staff): void {
                        $legacyQuery->whereNull('operational_staff_id')
                            ->whereHas(
                                'reservation.stallResponsibilities',
                                fn (Builder $responsibilities): Builder => $responsibilities
                                    ->where('responsible_staff_id', $staff->staff_id)
                            );
                    });
            });
    }

    private function endorsedCaseIds(array $caseIds): array
    {
        if ($caseIds === []) {
            return [];
        }

        return DB::table('audit_logs')
            ->where('module', 'Rental Delinquency')
            ->where('action', 'delinquency_case_endorsed')
            ->whereIn('affected_record_id', array_map('strval', $caseIds))
            ->distinct()
            ->pluck('affected_record_id')
            ->all();
    }

    private function endorsementHistory(int $caseId)
    {
        return DB::table('audit_logs')
            ->where('module', 'Rental Delinquency')
            ->where('action', 'delinquency_case_endorsed')
            ->where('affected_record_id', (string) $caseId)
            ->orderBy('created_at')
            ->orderBy('audit_id')
            ->get();
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $staff = $request->attributes->get('market_staff');
        abort_unless($staff instanceof MarketStaff, 403);

        return $staff;
    }
}
