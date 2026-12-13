<?php

namespace App\Http\Controllers\MarketStaff;

use App\Http\Controllers\Controller;
use App\Models\MarketStaff;
use App\Models\Vendor;
use App\Models\VendorApprovalRequest;
use App\Services\AdminNotificationEmailService;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use App\Support\VendorDataValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VendorRequestController extends Controller
{
    private const FIELD_LABELS = [
        'first_name' => 'First name',
        'middle_name' => 'Middle name',
        'last_name' => 'Last name',
        'business_name' => 'Business name',
        'business_type' => 'Business type',
        'contact_number' => 'Contact number',
        'email' => 'Email address',
        'address' => 'Address',
    ];

    public function __construct(
        private readonly VendorDataValidator $vendorDataValidator
    ) {}

    public function storeRegistration(
        Request $request,
        PortalNotificationService $notifications,
        AdminNotificationEmailService $adminEmails
    ): RedirectResponse {
        $marketStaff = $this->marketStaff($request);
        $data = $this->vendorDataValidator->marketStaffRegistration($request);

        $duplicatePendingRequest = VendorApprovalRequest::query()
            ->where('request_type', 'registration')
            ->where('status', 'Pending')
            ->where('submitted_data->contact_number', $data['contact_number'])
            ->exists();

        if ($duplicatePendingRequest) {
            throw ValidationException::withMessages([
                'contact_number' => 'A vendor registration request with this mobile number is already awaiting review.',
            ]);
        }

        $vendorRequest = DB::transaction(function () use (
            $marketStaff,
            $data,
            $notifications
        ): VendorApprovalRequest {
            $vendorRequest = $marketStaff->vendorApprovalRequests()->create([
                'request_type' => 'registration',
                'submitted_data' => $data,
                'status' => 'Pending',
                'submitted_at' => now(),
            ]);

            $applicantName = trim(implode(' ', array_filter([
                $data['first_name'],
                $data['middle_name'] ?? null,
                $data['last_name'],
            ])));
            $requestId = (int) $vendorRequest->request_id;

            $notifications->sendToActiveAdministratorsAfterCommit(
                category: 'vendor_request.registration.submitted',
                title: 'New vendor registration request',
                message: "Market Staff {$marketStaff->full_name} submitted a registration for {$applicantName} ({$data['business_name']}, {$data['email']}).",
                relatedRecordType: 'vendor_approval_request',
                relatedRecordId: $requestId,
                destinationRoute: 'admin.vendor-requests.show',
                destinationParameters: ['requestId' => $requestId],
                displayReference: "Registration request #{$requestId}",
            );

            return $vendorRequest;
        });

        AuditLogger::record(
            $request,
            'vendor_registration_request_submitted',
            'Vendor Requests',
            'Market Staff submitted a vendor registration request.',
            $vendorRequest->request_id
        );

        $submittedData = $vendorRequest->submitted_data;
        $applicantName = trim(implode(' ', array_filter([
            $submittedData['first_name'] ?? null,
            $submittedData['middle_name'] ?? null,
            $submittedData['last_name'] ?? null,
        ])));

        $adminEmails->sendToAdministrators(
            eventType: 'vendor_request.registration.submitted',
            subject: 'New vendor registration request awaiting review',
            message: "Market Staff {$marketStaff->full_name} submitted a registration for "
                .($applicantName !== '' ? $applicantName : 'a vendor')
                .' ('.$vendorRequest->submitted_data['business_name'].') on '
                .$vendorRequest->submitted_at->format('M d, Y').'.',
            actionLabel: 'Review vendor requests',
            actionUrl: route('admin.vendor-requests.index'),
        );

        return redirect()
            ->route('market-staff.requests.show', $vendorRequest->request_id)
            ->with('success', 'Vendor registration request submitted for Administrator review.');
    }

    public function storeUpdate(
        Request $request,
        int $vendorId,
        PortalNotificationService $notifications
    ): RedirectResponse {
        $marketStaff = $this->marketStaff($request);
        $vendor = $this->scopedVendor($marketStaff, $vendorId);
        $data = $this->vendorDataValidator->marketStaffUpdate($request, $vendor);

        $vendorRequest = DB::transaction(function () use (
            $marketStaff,
            $vendorId,
            $data,
            $notifications
        ): VendorApprovalRequest {
            $vendor = $marketStaff->vendors()
                ->where('vendor.vendor_id', $vendorId)
                ->lockForUpdate()
                ->firstOrFail();
            $data = $this->vendorDataValidator
                ->validateUpdateSubmissionData($data, $vendor);

            $pendingUpdateExists = VendorApprovalRequest::query()
                ->where('vendor_id', $vendor->vendor_id)
                ->where('request_type', 'update')
                ->where('status', 'Pending')
                ->exists();

            if ($pendingUpdateExists) {
                throw ValidationException::withMessages([
                    'request' => 'An information update request for this vendor is already awaiting review.',
                ]);
            }

            $changes = array_filter(
                $data,
                fn ($value, $field): bool => $vendor->getAttribute($field) !== $value,
                ARRAY_FILTER_USE_BOTH
            );

            if ($changes === []) {
                throw ValidationException::withMessages([
                    'request' => 'There are no vendor information changes to submit.',
                ]);
            }

            $vendorRequest = $marketStaff->vendorApprovalRequests()->create([
                'request_type' => 'update',
                'vendor_id' => $vendor->vendor_id,
                'submitted_data' => $changes,
                'status' => 'Pending',
                'submitted_at' => now(),
            ]);

            $vendorName = trim(implode(' ', array_filter([
                $vendor->first_name,
                $vendor->middle_name,
                $vendor->last_name,
            ])));
            $requestId = (int) $vendorRequest->request_id;

            $notifications->sendToActiveAdministratorsAfterCommit(
                category: 'vendor_request.update.submitted',
                title: 'New vendor profile update request',
                message: "Market Staff {$marketStaff->full_name} submitted a profile update for {$vendorName} ({$vendor->business_name}).",
                relatedRecordType: 'vendor_approval_request',
                relatedRecordId: $requestId,
                destinationRoute: 'admin.vendor-requests.show',
                destinationParameters: ['requestId' => $requestId],
                displayReference: "Update request #{$requestId} | Vendor #{$vendor->vendor_id}",
            );

            return $vendorRequest;
        });

        AuditLogger::record(
            $request,
            'vendor_update_request_submitted',
            'Vendor Requests',
            'Market Staff submitted a vendor information update request.',
            $vendorRequest->request_id
        );

        return redirect()
            ->route('market-staff.requests.show', $vendorRequest->request_id)
            ->with('success', 'Vendor information update request submitted for Administrator review.');
    }

    public function index(Request $request): View
    {
        $marketStaff = $this->marketStaff($request);
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(['registration', 'update'])],
            'status' => ['nullable', Rule::in(['Pending', 'Approved', 'Rejected'])],
        ]);

        $query = $marketStaff->vendorApprovalRequests()
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'reviewer:admin_id,first_name,last_name',
            ]);

        if (filled($filters['type'] ?? null)) {
            $query->where('request_type', $filters['type']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }

        $vendorRequests = $query
            ->orderByDesc('submitted_at')
            ->orderByDesc('request_id')
            ->paginate(12)
            ->withQueryString();

        return view('market-staff.requests.index', compact(
            'marketStaff',
            'vendorRequests',
            'filters'
        ));
    }

    public function show(Request $request, int $requestId): View
    {
        $marketStaff = $this->marketStaff($request);
        $vendorRequest = $marketStaff->vendorApprovalRequests()
            ->with([
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'reviewer:admin_id,first_name,last_name',
            ])
            ->where('request_id', $requestId)
            ->firstOrFail();

        $submittedFields = [];

        foreach ($vendorRequest->submitted_data as $field => $value) {
            if (isset(self::FIELD_LABELS[$field])) {
                $submittedFields[] = [
                    'label' => self::FIELD_LABELS[$field],
                    'value' => $value,
                ];
            }
        }

        return view('market-staff.requests.show', compact(
            'marketStaff',
            'vendorRequest',
            'submittedFields'
        ));
    }

    private function scopedVendor(MarketStaff $marketStaff, int $vendorId): Vendor
    {
        return $marketStaff->vendors()
            ->where('vendor.vendor_id', $vendorId)
            ->firstOrFail();
    }

    private function marketStaff(Request $request): MarketStaff
    {
        $marketStaff = $request->attributes->get('market_staff');

        abort_unless($marketStaff instanceof MarketStaff, 403);

        return $marketStaff;
    }
}
