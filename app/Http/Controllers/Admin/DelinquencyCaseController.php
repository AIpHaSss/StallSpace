<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\DelinquencyCase;
use App\Support\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DelinquencyCaseController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $cases = DelinquencyCase::query()
            ->with([
                'vendor',
                'reservation.stalls',
                'reservation.stallResponsibilities.stall',
                'reservation.stallResponsibilities.responsibleStaff',
                'installment',
                'assignedAdministrator',
            ])
            ->when(
                in_array($status, DelinquencyCase::STATUSES, true),
                fn ($query) => $query->where('case_status', $status)
            )
            ->orderByRaw("CASE WHEN case_status = 'Resolved' THEN 1 ELSE 0 END")
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString();
        $endorsedCaseIds = $cases->getCollection()->isEmpty()
            ? []
            : DB::table('audit_logs')
                ->where('module', 'Rental Delinquency')
                ->where('action', 'delinquency_case_endorsed')
                ->whereIn(
                    'affected_record_id',
                    $cases->getCollection()->pluck('case_id')->map(fn ($id) => (string) $id)->all()
                )
                ->distinct()
                ->pluck('affected_record_id')
                ->all();

        return view('admin.delinquency-cases.index', [
            'cases' => $cases,
            'statuses' => DelinquencyCase::STATUSES,
            'endorsedCaseIds' => $endorsedCaseIds,
        ]);
    }

    public function show(int $caseId)
    {
        $case = DelinquencyCase::query()
            ->with([
                'vendor',
                'reservation.stalls',
                'reservation.stallResponsibilities.stall',
                'reservation.stallResponsibilities.responsibleStaff',
                'reservation.payments.staff',
                'reservation.payments.admin',
                'reservation.payments.processedByStaff',
                'reservation.staff',
                'installment',
                'assignedAdministrator',
            ])
            ->findOrFail($caseId);
        $administrators = Administrator::query()
            ->where('is_active', true)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();
        $auditHistory = DB::table('audit_logs')
            ->where('module', 'Rental Delinquency')
            ->where('affected_record_id', (string) $case->case_id)
            ->orderBy('created_at')
            ->orderBy('audit_id')
            ->get();
        $endorsementHistory = DB::table('audit_logs')
            ->where('module', 'Rental Delinquency')
            ->where('action', 'delinquency_case_endorsed')
            ->where('affected_record_id', (string) $case->case_id)
            ->orderBy('created_at')
            ->orderBy('audit_id')
            ->get();

        return view('admin.delinquency-cases.show', [
            'case' => $case,
            'administrators' => $administrators,
            'auditHistory' => $auditHistory,
            'endorsementHistory' => $endorsementHistory,
            'statuses' => DelinquencyCase::STATUSES,
        ]);
    }

    public function update(Request $request, int $caseId)
    {
        $data = $request->validate([
            'case_status' => ['required', Rule::in(DelinquencyCase::STATUSES)],
            'assigned_admin_id' => [
                'nullable',
                'integer',
                Rule::exists('administrator', 'admin_id')
                    ->where(fn ($query) => $query->where('is_active', true)),
            ],
            'investigation_remark' => ['nullable', 'string', 'max:3000'],
        ]);

        $changes = DB::transaction(function () use ($data, $caseId, $request): array {
            $case = DelinquencyCase::query()
                ->whereKey($caseId)
                ->lockForUpdate()
                ->firstOrFail();
            $oldStatus = $case->case_status;
            $oldAdministratorId = $case->assigned_admin_id;
            $newRemark = trim((string) ($data['investigation_remark'] ?? ''));
            $administrator = $request->attributes->get('administrator');

            $case->case_status = $data['case_status'];
            $case->assigned_admin_id = $data['assigned_admin_id'] ?? null;
            $case->resolved_at = $case->case_status === 'Resolved'
                ? ($case->resolved_at ?? now())
                : null;

            if ($newRemark !== '') {
                $actorName = $administrator instanceof Administrator
                    ? trim($administrator->first_name.' '.$administrator->last_name)
                    : 'Market Admin';
                $entry = '['.now()->format('Y-m-d H:i').' - '.$actorName.'] '.$newRemark;
                $case->investigation_remarks = trim(
                    (string) $case->investigation_remarks."\n\n".$entry
                );
            }

            $case->save();

            return [
                'case' => $case,
                'old_status' => $oldStatus,
                'old_administrator_id' => $oldAdministratorId,
                'new_remark' => $newRemark,
            ];
        });

        $request->attributes->set('audit_actor_type', 'admin');

        if ($changes['old_status'] !== $changes['case']->case_status) {
            AuditLogger::record(
                $request,
                'delinquency_status_changed',
                'Rental Delinquency',
                "Changed {$changes['case']->code} status from {$changes['old_status']} "
                    ."to {$changes['case']->case_status}.",
                $changes['case']->case_id
            );
        }

        if ($changes['old_administrator_id'] !== $changes['case']->assigned_admin_id) {
            $newAssignee = $changes['case']->assignedAdministrator;
            AuditLogger::record(
                $request,
                'delinquency_assignment_changed',
                'Rental Delinquency',
                "Changed {$changes['case']->code} assignment from "
                    .($changes['old_administrator_id'] ?? 'unassigned').' to '
                    .($newAssignee
                        ? trim($newAssignee->first_name.' '.$newAssignee->last_name)
                        : ($changes['case']->assigned_admin_id ?? 'unassigned')).'.',
                $changes['case']->case_id
            );
        }

        if ($changes['new_remark'] !== '') {
            AuditLogger::record(
                $request,
                'delinquency_investigation_note_added',
                'Rental Delinquency',
                "Added an investigation remark to {$changes['case']->code}: "
                    .$changes['new_remark'],
                $changes['case']->case_id
            );
        }

        return redirect()
            ->route('admin.delinquency-cases.show', $caseId)
            ->with('success', 'Delinquency case updated.');
    }
}
