<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Support\VendorDataValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class VendorController extends Controller
{
    private const VENDOR_COLUMNS = [
        'vendor_id',
        'staff_id',
        'first_name',
        'middle_name',
        'last_name',
        'business_name',
        'business_type',
        'contact_number',
        'email',
        'address',
        'status',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly VendorDataValidator $vendorDataValidator
    ) {}

    public function index(Request $request): View
    {
        $marketStaff = $this->marketStaff($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Vendor::STATUSES)],
        ]);

        $query = $marketStaff->vendors()
            ->select(self::VENDOR_COLUMNS)
            ->with([
                'staff:staff_id,first_name,last_name,status',
                'documents' => fn ($documents) => $documents
                    ->select([
                        'document_id',
                        'vendor_id',
                        'document_type',
                        'quantity_required',
                        'quantity_submitted',
                        'file_path',
                        'verification_status',
                    ]),
            ]);

        if (filled($filters['q'] ?? null)) {
            $this->applySearch($query, trim($filters['q']));
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }

        $vendors = $query
            ->orderByDesc('vendor_id')
            ->paginate(12)
            ->withQueryString();

        $requiredDocuments = array_values(config('vendor_documents.required', []));
        $documentProgress = [];

        foreach ($vendors as $vendor) {
            $missing = $vendor->missingRequiredDocuments();
            $documentProgress[$vendor->vendor_id] = [
                'verified' => count($requiredDocuments) - count($missing),
                'required' => count($requiredDocuments),
                'complete' => $missing === [],
            ];
        }

        return view('market-staff.vendors.index', [
            'marketStaff' => $marketStaff,
            'vendors' => $vendors,
            'documentProgress' => $documentProgress,
            'filters' => $filters,
        ]);
    }

    public function create(Request $request): View
    {
        return view('market-staff.vendors.registration-form', [
            'marketStaff' => $this->marketStaff($request),
        ]);
    }

    public function show(Request $request, int $vendorId): View
    {
        $marketStaff = $this->marketStaff($request);
        $vendor = $this->scopedVendor($marketStaff, $vendorId, true);
        $missingRequiredDocuments = $vendor->missingRequiredDocuments();

        $reservations = $vendor->reservations()
            ->whereHas(
                'stallResponsibilities',
                fn ($responsibilities) => $responsibilities
                    ->where('responsible_staff_id', $marketStaff->staff_id)
            )
            ->with([
                'stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $marketStaff->staff_id)
                    ->select(['stall.stall_id', 'stall.stall_number']),
                'payments:payment_id,reservation_id,payment_type,amount,payment_date,payment_status,official_receipt_no',
            ])
            ->orderByDesc('reservation_id')
            ->limit(10)
            ->get([
                'reservation_id',
                'vendor_id',
                'reservation_date',
                'start_date',
                'end_date',
                'total_amount',
                'reservation_status',
            ]);

        return view('market-staff.vendors.show', compact(
            'marketStaff',
            'vendor',
            'reservations',
            'missingRequiredDocuments'
        ));
    }

    public function viewDocument(Request $request, VendorDocument $document)
    {
        $marketStaff = $this->marketStaff($request);

        $isAssignedVendor = $marketStaff->vendors()
            ->whereKey($document->vendor_id)
            ->exists();
        abort_unless($isAssignedVendor, 404);

        if (! $document->hasValidStoredFile()) {
            abort(404, 'Document file not found.');
        }

        return response()->file(
            Storage::disk('local')->path($document->file_path),
            ['Content-Type' => Storage::disk('local')->mimeType($document->file_path)]
        );
    }

    public function editRequest(Request $request, int $vendorId): View
    {
        $marketStaff = $this->marketStaff($request);
        $vendor = $this->scopedVendor($marketStaff, $vendorId);

        return view('market-staff.vendors.update-request-form', compact(
            'marketStaff',
            'vendor'
        ));
    }

    private function scopedVendor(
        MarketStaff $marketStaff,
        int $vendorId,
        bool $withDetails = false
    ): Vendor {
        $query = $marketStaff->vendors()
            ->select(self::VENDOR_COLUMNS)
            ->where('vendor.vendor_id', $vendorId);

        if ($withDetails) {
            $query->with([
                'staff:staff_id,first_name,last_name,status',
                'documents' => fn ($documents) => $documents
                    ->select([
                        'document_id',
                        'vendor_id',
                        'document_type',
                        'quantity_required',
                        'quantity_submitted',
                        'document_status',
                        'verification_status',
                        'verification_remarks',
                        'file_path',
                        'submission_date',
                    ])
                    ->orderByDesc('document_id'),
                'currentReservation' => fn ($reservation) => $reservation
                    ->select([
                        'reservation_id',
                        'vendor_id',
                        'reservation_date',
                        'start_date',
                        'end_date',
                        'reservation_status',
                    ]),
                'currentReservation.stalls' => fn ($stalls) => $stalls
                    ->wherePivot('responsible_staff_id', $marketStaff->staff_id)
                    ->select(['stall.stall_id', 'stall.stall_number', 'stall.stall_type']),
            ]);
        }

        return $query->firstOrFail();
    }

    private function applySearch($query, string $search): void
    {
        if (ctype_digit($search)) {
            $query->where('vendor_id', (int) $search);

            return;
        }

        foreach (preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $query->where(function ($matches) use ($term): void {
                $pattern = '%'.$term.'%';
                $matches->where('first_name', 'like', $pattern)
                    ->orWhere('middle_name', 'like', $pattern)
                    ->orWhere('last_name', 'like', $pattern)
                    ->orWhere('business_name', 'like', $pattern);
            });
        }
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');

        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }
}
