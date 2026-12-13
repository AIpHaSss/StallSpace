<?php

namespace Database\Seeders;

use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Stall;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Demo admin Login ID is derived from its generated admin_id.
        // Password: password

        $admin = Administrator::create([
            'first_name' => 'Market',
            'last_name' => 'Admin',
            'username' => 'admin',
            'password_hash' => Hash::make('password'),
        ]);

        // Create Market Staff.
        $staff = collect([
            ['Ramon', 'Villanueva'],
            ['Liza', 'Mercado'],
            ['Pedro', 'Aquino'],
        ])->map(fn ($n) => MarketStaff::create([
            'first_name' => $n[0],
            'last_name' => $n[1],
        ]));

        // [number, location, section, staff index]
        $stallRows = [
            ['ST-A01', 'Block A, Ground floor', 'Vegetable Section', 0],
            ['ST-A03', 'Block A, Ground floor', 'Flower Section', 0],
            ['ST-A05', 'Block A, Ground floor', 'Vegetable Section', 0],
            ['ST-A12', 'Block A, Ground floor', 'Vegetable Section', 0],
            ['ST-B08', 'Block B, Ground floor', 'Wet Section', 1],
            ['ST-B10', 'Block B, Ground floor', 'Wet Section', 1],
            ['ST-B12', 'Block B, Ground floor', 'Wet Section', 1],
            ['ST-B14', 'Block B, Ground floor', 'Wet Section', 1],
            ['ST-C01', 'Block C, Second floor', 'Dry Goods Section', 2],
            ['ST-C04', 'Block C, Second floor', 'Dry Goods Section', 2],
            ['ST-C15', 'Block C, Second floor', 'Dry Goods Section', 2],
            ['ST-C17', 'Block C, Second floor', 'Dry Goods Section', 2],
        ];

        $stalls = [];

        foreach ($stallRows as [$no, $loc, $type, $s]) {
            $stalls[$no] = Stall::create([
                'staff_id' => $staff[$s]->staff_id,
                'stall_number' => $no,
                'stall_location' => $loc,
                'stall_type' => $type,
                'stall_status' => 'Available',
            ]);
        }

        // Vendor information:
        // first, middle, last, business, type, phone, email, status, access code, staff index

        $vendorRows = [
            ['Maria', 'L.', 'Santos', 'Santos Fresh Produce', 'Fruit & vegetables', '0917 845 2301', 'maria.santos@email.com', 'Active', '123456', 0],
            ['Jose', 'R.', 'Dela Cruz', 'Dela Cruz Fish Trading', 'Fish & seafood', '0918 632 1184', 'jose.delacruz@email.com', 'Active', '234567', 1],
            ['Ana', 'P.', 'Reyes', 'Reyes General Store', 'Dry goods', '0927 410 6672', 'ana.reyes@email.com', 'Active', '345678', 2],
            ['Roberto', 'M.', 'Garcia', 'Garcia Meat Shop', 'Meat & poultry', '0916 728 9045', 'roberto.garcia@email.com', 'Active', null, 1],
            ['Elena', 'F.', 'Mendoza', 'Mendoza Rice Retail', 'Rice & grains', '0920 553 8196', 'elena.mendoza@email.com', 'Pending', null, 0],
            ['Pedro', 'A.', 'Ramos', 'Ramos Native Products', 'Native products', '0915 386 2240', 'pedro.ramos@email.com', 'Inactive', null, 2],
            ['Luz', 'V.', 'Bautista', 'Luz Flower Shop', 'Flowers & plants', '0919 207 5833', 'luz.bautista@email.com', 'Active', '456789', 0],
        ];

        $v = [];

        foreach ($vendorRows as $r) {
            $v[$r[2]] = Vendor::create([
                'first_name' => $r[0],
                'middle_name' => $r[1],
                'last_name' => $r[2],
                'business_name' => $r[3],
                'business_type' => $r[4],
                'contact_number' => $r[5],
                'email' => $r[6],
                'address' => '24 Mabini Street, Brgy. San Vicente, Calapan City, Oriental Mindoro',
                'status' => $r[7],
                'access_code' => $r[8],
                'staff_id' => $staff[$r[9]]->staff_id,
            ]);
        }

        $month = now()->startOfMonth();

        // Create one reservation containing one or more stalls.
        $reserve = function (
            string $vendor,
            array $stallNumbers,
            string $status,
            int $day,
            float $total
        ) use ($v, $stalls, $admin, $month) {

            $vendorRecord = $v[$vendor];

            $reservation = Reservation::create([
                'vendor_id' => $vendorRecord->vendor_id,
                'staff_id' => $vendorRecord->staff_id,
                'admin_id' => $admin->admin_id,
                'reservation_date' => $month->copy()->addDays($day),
                'start_date' => $month->copy()->addDays($day),
                'end_date' => $month->copy()->addDays($day)->addYear(),
                'total_amount' => $total,
                'reservation_status' => $status,
                'remarks' => $status === 'Cancelled'
                    ? 'Vendor withdrew the request.'
                    : null,
            ]);

            // Attach all selected stalls to one reservation.
            $stallIds = [];

            foreach ($stallNumbers as $stallNumber) {
                $stallIds[] = $stalls[$stallNumber]->stall_id;
            }

            $reservation->stalls()->attach($stallIds);

            // Refresh the status of every selected stall.
            foreach ($stallNumbers as $stallNumber) {
                $stalls[$stallNumber]->refreshStatus();
            }

            return $reservation;
        };

        $n = 0;

        // Record physical payments.
        $pay = function (
            Reservation $res,
            float $amount,
            string $type = 'Cash'
        ) use (&$n, $admin, $month) {

            $n++;

            Payment::create([
                'reservation_id' => $res->reservation_id,
                'staff_id' => $res->staff_id,
                'admin_id' => $admin->admin_id,
                'payment_type' => $type,
                'amount' => $amount,
                'payment_date' => $month->copy()->addDays(5),
                'payment_status' => 'Paid',
                'official_receipt_no' => 'OR-' . str_pad(
                    (string) $n,
                    5,
                    '0',
                    STR_PAD_LEFT
                ),
            ]);
        };

        // Maria has three stalls under ONE reservation.
        $pay(
            $reserve(
                'Santos',
                ['ST-A12', 'ST-B10', 'ST-C17'],
                'Confirmed',
                0,
                12000
            ),
            12000
        );

        $pay(
            $reserve('Dela Cruz', ['ST-B08'], 'Confirmed', 1, 6000),
            2000,
            'Partial'
        );

        $reserve('Dela Cruz', ['ST-C01'], 'Pending', 1, 3000);

        $pay(
            $reserve('Reyes', ['ST-C15'], 'Confirmed', 2, 4800),
            4800
        );

        $pay(
            $reserve('Garcia', ['ST-B14'], 'Confirmed', 0, 5400),
            5400
        );

        $reserve('Garcia', ['ST-B12'], 'Cancelled', 3, 3000);

        $reserve('Mendoza', ['ST-A05'], 'Pending', 3, 3600);

        $pay(
            $reserve('Ramos', ['ST-C04'], 'Confirmed', 0, 3000),
            3000
        );

        $pay(
            $reserve('Bautista', ['ST-A03'], 'Confirmed', 2, 3600),
            3600
        );

        // Vendor documents.
        foreach ([
            ['Business permit', 1, 1],
            ['Barangay clearance', 1, 1],
            ['Health certificate', 1, 0],
        ] as [$type, $req, $sub]) {

            VendorDocument::create([
                'vendor_id' => $v['Santos']->vendor_id,
                'document_type' => $type,
                'quantity_required' => $req,
                'quantity_submitted' => $sub,
                'document_status' => $sub >= $req
                    ? 'Complete'
                    : 'Incomplete',
                'submission_date' => $sub
                    ? $month->copy()->addDays(1)
                    : null,
            ]);
        }
    }
}
