<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_request_stall', function (Blueprint $table): void {
            $table->integer('responsible_staff_id')
                ->nullable()
                ->after('stall_id');
            $table->index(
                'responsible_staff_id',
                'reservation_request_stall_responsible_staff_index'
            );
            $table->foreign(
                'responsible_staff_id',
                'reservation_request_stall_responsible_staff_foreign'
            )
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });

        Schema::table('reservation_stall', function (Blueprint $table): void {
            $table->integer('responsible_staff_id')
                ->nullable()
                ->after('stall_id');
            $table->string('staff_verification_status', 30)
                ->default('Pending')
                ->after('responsible_staff_id');
            $table->integer('staff_verified_by_id')
                ->nullable()
                ->after('staff_verification_status');
            $table->string('staff_verified_by_name', 150)
                ->nullable()
                ->after('staff_verified_by_id');
            $table->timestamp('staff_verified_at')
                ->nullable()
                ->after('staff_verified_by_name');
            $table->text('staff_verification_remarks')
                ->nullable()
                ->after('staff_verified_at');

            $table->index(
                'responsible_staff_id',
                'reservation_stall_responsible_staff_index'
            );
            $table->index(
                'staff_verified_by_id',
                'reservation_stall_staff_verified_by_index'
            );

            $table->foreign(
                'responsible_staff_id',
                'reservation_stall_responsible_staff_foreign'
            )
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->foreign(
                'staff_verified_by_id',
                'reservation_stall_staff_verified_by_foreign'
            )
                ->references('staff_id')
                ->on('market_staff')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
        });

        $this->backfillRequestStallResponsibilities();
        $this->backfillReservationStallResponsibilities();
    }

    public function down(): void
    {
        Schema::table('reservation_stall', function (Blueprint $table): void {
            $table->dropForeign('reservation_stall_staff_verified_by_foreign');
            $table->dropForeign('reservation_stall_responsible_staff_foreign');
            $table->dropIndex('reservation_stall_staff_verified_by_index');
            $table->dropIndex('reservation_stall_responsible_staff_index');
            $table->dropColumn([
                'responsible_staff_id',
                'staff_verification_status',
                'staff_verified_by_id',
                'staff_verified_by_name',
                'staff_verified_at',
                'staff_verification_remarks',
            ]);
        });

        Schema::table('reservation_request_stall', function (Blueprint $table): void {
            $table->dropForeign('reservation_request_stall_responsible_staff_foreign');
            $table->dropIndex('reservation_request_stall_responsible_staff_index');
            $table->dropColumn('responsible_staff_id');
        });
    }

    private function backfillRequestStallResponsibilities(): void
    {
        $rows = DB::table('reservation_requests as requests')
            ->join(
                'reservation_request_stall as request_stalls',
                'request_stalls.request_id',
                '=',
                'requests.request_id'
            )
            ->leftJoin('reservation as reservations', function ($join): void {
                $join->on('reservations.reservation_id', '=', 'requests.reservation_id');
            })
            ->leftJoin('reservation_stall as reservation_stalls', function ($join): void {
                $join->on(
                    'reservation_stalls.reservation_id',
                    '=',
                    'requests.reservation_id'
                )->on('reservation_stalls.stall_id', '=', 'request_stalls.stall_id');
            })
            ->whereNull('request_stalls.responsible_staff_id')
            ->select([
                'requests.request_id',
                'requests.request_source',
                'requests.staff_id as request_staff_id',
                'requests.request_status',
                'requests.reservation_id',
                'reservations.staff_id as coordinator_staff_id',
                'reservation_stalls.stall_id as linked_reservation_stall_id',
                'request_stalls.stall_id',
            ])
            ->orderBy('requests.request_id')
            ->orderBy('request_stalls.stall_id')
            ->get();

        foreach ($rows as $row) {
            $responsibleStaffId = null;

            if ($row->request_source === 'staff' && $row->request_staff_id !== null) {
                $responsibleStaffId = (int) $row->request_staff_id;
            } elseif (
                $row->request_source === 'vendor'
                && $row->request_status === 'Approved'
                && $row->reservation_id !== null
                && $row->coordinator_staff_id !== null
                && $row->linked_reservation_stall_id !== null
            ) {
                $responsibleStaffId = (int) $row->coordinator_staff_id;
            }

            if ($responsibleStaffId === null) {
                continue;
            }

            DB::table('reservation_request_stall')
                ->where('request_id', $row->request_id)
                ->where('stall_id', $row->stall_id)
                ->whereNull('responsible_staff_id')
                ->update(['responsible_staff_id' => $responsibleStaffId]);
        }
    }

    private function backfillReservationStallResponsibilities(): void
    {
        $rows = DB::table('reservation_requests as requests')
            ->join(
                'reservation_request_stall as request_stalls',
                'request_stalls.request_id',
                '=',
                'requests.request_id'
            )
            ->join('reservation as reservations', function ($join): void {
                $join->on('reservations.reservation_id', '=', 'requests.reservation_id');
            })
            ->join('reservation_stall as reservation_stalls', function ($join): void {
                $join->on(
                    'reservation_stalls.reservation_id',
                    '=',
                    'requests.reservation_id'
                )->on('reservation_stalls.stall_id', '=', 'request_stalls.stall_id');
            })
            ->where('requests.request_status', 'Approved')
            ->whereNull('reservation_stalls.responsible_staff_id')
            ->select([
                'requests.request_id',
                'requests.request_source',
                'requests.staff_id as request_staff_id',
                'requests.reservation_id',
                'reservations.staff_id as coordinator_staff_id',
                'request_stalls.stall_id',
                'request_stalls.responsible_staff_id as request_responsible_staff_id',
            ])
            ->orderBy('requests.request_id')
            ->orderBy('request_stalls.stall_id')
            ->get();

        foreach ($rows as $row) {
            $responsibleStaffId = null;

            if (
                $row->request_source === 'staff'
                && $row->request_staff_id !== null
                && (int) $row->request_staff_id === (int) $row->coordinator_staff_id
                && (int) $row->request_responsible_staff_id === (int) $row->request_staff_id
            ) {
                $responsibleStaffId = (int) $row->request_staff_id;
            } elseif (
                $row->request_source === 'vendor'
                && $row->coordinator_staff_id !== null
                && (int) $row->request_responsible_staff_id === (int) $row->coordinator_staff_id
            ) {
                $responsibleStaffId = (int) $row->coordinator_staff_id;
            }

            if ($responsibleStaffId === null) {
                continue;
            }

            DB::table('reservation_stall')
                ->where('reservation_id', $row->reservation_id)
                ->where('stall_id', $row->stall_id)
                ->whereNull('responsible_staff_id')
                ->update(['responsible_staff_id' => $responsibleStaffId]);
        }
    }
};
