<?php

namespace App\Services;

use App\Models\Administrator;
use App\Models\AuditLog;
use App\Models\MarketStaff;
use App\Models\ReservationRequestStall;
use App\Models\ReservationStall;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MarketStaffResponsibilityTransferService
{
    /**
     * @param  list<int>  $staffIds
     * @return Collection<int, MarketStaff>
     */
    public function lockStaffAccounts(array $staffIds): Collection
    {
        $staffIds = array_values(array_unique(array_map('intval', $staffIds)));
        sort($staffIds, SORT_NUMERIC);

        return MarketStaff::query()
            ->whereIn('staff_id', $staffIds)
            ->orderBy('staff_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('staff_id');
    }

    public function transferRequestStallResponsibility(
        Request $request,
        Administrator $administrator,
        ReservationRequestStall $responsibility,
        MarketStaff $source,
        MarketStaff $replacement,
        Carbon $transferredAt,
        string $failureMessage
    ): void {
        $updated = DB::table('reservation_request_stall')
            ->where('request_id', $responsibility->request_id)
            ->where('stall_id', $responsibility->stall_id)
            ->where('responsible_staff_id', $source->staff_id)
            ->update(['responsible_staff_id' => $replacement->staff_id]);

        if ($updated !== 1) {
            throw new \RuntimeException($failureMessage);
        }

        $coordinatorId = $responsibility->request?->staff_id;
        $this->recordTransferAudit(
            $request,
            $administrator,
            'reservation_request_stall_responsibility_transferred',
            sprintf(
                'Pending request #%d, stall #%d: responsible Market Staff changed from %s (ID #%d) to %s (ID #%d). Original request coordinator remains %s.',
                $responsibility->request_id,
                $responsibility->stall_id,
                $source->full_name,
                $source->staff_id,
                $replacement->full_name,
                $replacement->staff_id,
                $coordinatorId === null
                    ? 'unavailable'
                    : "Market Staff ID #{$coordinatorId}"
            ),
            (int) $responsibility->request_id,
            $transferredAt
        );
    }

    public function transferReservationStallResponsibility(
        Request $request,
        Administrator $administrator,
        ReservationStall $responsibility,
        MarketStaff $source,
        MarketStaff $replacement,
        Carbon $transferredAt,
        string $failureMessage
    ): void {
        $previousVerification = [
            'status' => $responsibility->staff_verification_status,
            'verified_by_id' => $responsibility->staff_verified_by_id,
            'verified_by_name' => $responsibility->staff_verified_by_name,
            'verified_at' => $responsibility->staff_verified_at,
            'remarks' => $responsibility->staff_verification_remarks,
        ];
        $updated = DB::table('reservation_stall')
            ->where('reservation_id', $responsibility->reservation_id)
            ->where('stall_id', $responsibility->stall_id)
            ->where('responsible_staff_id', $source->staff_id)
            ->update([
                'responsible_staff_id' => $replacement->staff_id,
                'staff_verification_status' => ReservationStall::VERIFICATION_PENDING,
                'staff_verified_by_id' => null,
                'staff_verified_by_name' => null,
                'staff_verified_at' => null,
                'staff_verification_remarks' => null,
            ]);

        if ($updated !== 1) {
            throw new \RuntimeException($failureMessage);
        }

        $verificationSnapshot = json_encode(
            $previousVerification,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        $this->recordTransferAudit(
            $request,
            $administrator,
            'reservation_stall_responsibility_transferred',
            sprintf(
                'Reservation #%d, stall #%d: responsible Market Staff changed from %s (ID #%d) to %s (ID #%d). Previous verification snapshot: %s. Live verification reset to Pending.',
                $responsibility->reservation_id,
                $responsibility->stall_id,
                $source->full_name,
                $source->staff_id,
                $replacement->full_name,
                $replacement->staff_id,
                $verificationSnapshot
            ),
            (int) $responsibility->reservation_id,
            $transferredAt
        );
    }

    public function recordTransferAudit(
        Request $request,
        Administrator $administrator,
        string $action,
        string $description,
        int|string $affectedRecordId,
        Carbon $createdAt
    ): void {
        AuditLog::query()->create([
            'actor_type' => 'admin',
            'actor_id' => $administrator->admin_id,
            'actor_name' => trim($administrator->first_name.' '.$administrator->last_name),
            'action' => $action,
            'module' => 'Market Staff Responsibility Transfer',
            'description' => $description,
            'affected_record_id' => (string) $affectedRecordId,
            'ip_address' => $request->ip(),
            'created_at' => $createdAt,
        ]);
    }
}
