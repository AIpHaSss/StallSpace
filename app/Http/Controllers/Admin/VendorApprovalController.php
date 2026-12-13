<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\VendorSelfRegistrationApprovedMail;
use App\Mail\VendorSelfRegistrationRejectedMail;
use App\Models\MarketStaff;
use App\Models\Vendor;
use App\Models\VendorApprovalRequest;
use App\Services\VendorAccountProvisioner;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use App\Support\VendorDataValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class VendorApprovalController extends Controller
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
        private readonly VendorDataValidator $vendorDataValidator,
        private readonly VendorAccountProvisioner $accountProvisioner
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['registration', 'update'])],
            'status' => ['nullable', Rule::in(['Pending', 'Approved', 'Rejected'])],
            'staff_id' => ['nullable', 'integer', 'exists:market_staff,staff_id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        if (! $request->has('status')) {
            $filters['status'] = 'Pending';
        } else {
            $filters['status'] ??= '';
        }

        $query = VendorApprovalRequest::query()
            ->with([
                'staff:staff_id,first_name,last_name',
                'vendor:vendor_id,first_name,middle_name,last_name,business_name',
                'reviewer:admin_id,first_name,last_name',
            ]);

        if (filled($filters['q'] ?? null)) {
            $this->applySearch($query, trim($filters['q']));
        }

        foreach (['type' => 'request_type', 'status' => 'status', 'staff_id' => 'staff_id'] as $filter => $column) {
            if (filled($filters[$filter] ?? null)) {
                $query->where($column, $filters[$filter]);
            }
        }

        if (filled($filters['from'] ?? null)) {
            $query->whereDate('submitted_at', '>=', $filters['from']);
        }

        if (filled($filters['to'] ?? null)) {
            $query->whereDate('submitted_at', '<=', $filters['to']);
        }

        $vendorRequests = $query
            ->orderByRaw("CASE WHEN status = 'Pending' THEN 0 ELSE 1 END")
            ->orderByDesc('submitted_at')
            ->orderByDesc('request_id')
            ->paginate(15)
            ->withQueryString();
        $staffMembers = MarketStaff::query()
            ->select(['staff_id', 'first_name', 'last_name', 'status'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        return view('admin.vendor-requests.index', compact(
            'vendorRequests',
            'filters',
            'staffMembers'
        ));
    }

    public function show(int $requestId): View
    {
        $vendorRequest = VendorApprovalRequest::query()
            ->with([
                'staff:staff_id,first_name,last_name,email',
                'vendor:vendor_id,first_name,middle_name,last_name,business_name,status',
                'reviewer:admin_id,first_name,last_name',
            ])
            ->where('request_id', $requestId)
            ->firstOrFail();

        $submittedFields = [];

        foreach ($vendorRequest->submitted_data as $field => $value) {
            if (! isset(self::FIELD_LABELS[$field])) {
                continue;
            }

            $submittedFields[] = [
                'label' => self::FIELD_LABELS[$field],
                'current' => $vendorRequest->request_type === 'update'
                    ? $vendorRequest->vendor?->getAttribute($field)
                    : null,
                'requested' => $value,
            ];
        }

        return view('admin.vendor-requests.show', compact(
            'vendorRequest',
            'submittedFields'
        ));
    }

    public function approve(
        Request $request,
        int $requestId,
        PortalNotificationService $notifications
    ): RedirectResponse {
        $data = $request->validate([
            'review_remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $vendorRequest = DB::transaction(function () use (
            $request,
            $requestId,
            $data,
            $notifications
        ): VendorApprovalRequest {
            $vendorRequest = VendorApprovalRequest::query()
                ->where('request_id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensurePending($vendorRequest);
            $recipient = null;

            if ($vendorRequest->request_type === 'registration') {
                $staff = MarketStaff::query()
                    ->where('staff_id', $vendorRequest->staff_id)
                    ->lockForUpdate()
                    ->first();

                if (! $staff || $staff->status !== 'Active') {
                    throw ValidationException::withMessages([
                        'request' => 'The submitting Market Staff member is no longer active. Reject or resolve this request before approval.',
                    ]);
                }
                $recipient = $staff;

                $vendorData = $this->vendorDataValidator
                    ->validateRegistrationData($vendorRequest->submitted_data);

                $vendor = Vendor::create([
                    ...$vendorData,
                    'staff_id' => null,
                    'status' => 'Pending',
                    'access_code' => $this->newAccessCode(),
                ]);
                $this->accountProvisioner->provision($vendor, $vendorData['email']);

                $vendorRequest->vendor_id = $vendor->vendor_id;
            } elseif ($vendorRequest->request_type === 'update') {
                $vendor = Vendor::query()
                    ->where('vendor_id', $vendorRequest->vendor_id)
                    ->where('staff_id', $vendorRequest->staff_id)
                    ->lockForUpdate()
                    ->first();

                if (! $vendor) {
                    throw ValidationException::withMessages([
                        'request' => 'This vendor is no longer assigned to the submitting staff member.',
                    ]);
                }
                $recipient = MarketStaff::query()->find($vendorRequest->staff_id);

                $vendorData = $this->vendorDataValidator
                    ->validateUpdateData($vendorRequest->submitted_data, $vendor);

                $vendor->forceFill($vendorData)->save();
                $this->accountProvisioner->synchronizeEmail(
                    $vendor,
                    $vendorData['email'] ?? null
                );
            } else {
                throw ValidationException::withMessages([
                    'request' => 'This request type cannot be approved.',
                ]);
            }

            $vendorRequest->forceFill([
                'status' => 'Approved',
                'reviewer_admin_id' => (int) $request->session()->get('admin_id'),
                'review_remarks' => $data['review_remarks'] ?? null,
                'reviewed_at' => now(),
            ]);

            $this->scheduleDecisionNotification($vendorRequest, $recipient, $notifications);

            $vendorRequest->save();

            $request->attributes->set('audit_actor_type', 'admin');
            AuditLogger::record(
                $request,
                'vendor_request_approved',
                'Vendor Requests',
                'Market Administrator approved a vendor request.',
                $vendorRequest->request_id
            );

            return $vendorRequest;
        });

        $this->sendRegistrationDecisionEmail($vendorRequest);

        return redirect()
            ->route('admin.vendor-requests.show', $vendorRequest->request_id)
            ->with('success', 'Vendor request approved. New vendor registrations remain Pending until required documents are verified.');
    }

    public function reject(
        Request $request,
        int $requestId,
        PortalNotificationService $notifications
    ): RedirectResponse {
        $data = $request->validate([
            'review_remarks' => ['required', 'string', 'max:1000'],
        ]);

        $vendorRequest = DB::transaction(function () use (
            $request,
            $requestId,
            $data,
            $notifications
        ): VendorApprovalRequest {
            $vendorRequest = VendorApprovalRequest::query()
                ->where('request_id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensurePending($vendorRequest);

            $recipient = MarketStaff::query()->find($vendorRequest->staff_id);
            $vendorRequest->forceFill([
                'status' => 'Rejected',
                'reviewer_admin_id' => (int) $request->session()->get('admin_id'),
                'review_remarks' => trim($data['review_remarks']),
                'reviewed_at' => now(),
            ]);

            $this->scheduleDecisionNotification($vendorRequest, $recipient, $notifications);

            $vendorRequest->save();

            $request->attributes->set('audit_actor_type', 'admin');
            AuditLogger::record(
                $request,
                'vendor_request_rejected',
                'Vendor Requests',
                'Market Administrator rejected a vendor request.',
                $vendorRequest->request_id
            );

            return $vendorRequest;
        });

        $this->sendRegistrationDecisionEmail($vendorRequest);

        return redirect()
            ->route('admin.vendor-requests.show', $vendorRequest->request_id)
            ->with('success', 'Vendor request rejected. The submitting staff member can now view your remarks.');
    }

    private function sendRegistrationDecisionEmail(VendorApprovalRequest $vendorRequest): void
    {
        if ($vendorRequest->request_type !== 'registration') {
            return;
        }

        $submittedData = $vendorRequest->submitted_data;
        $recipient = $submittedData['email'] ?? null;

        if (! is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            Log::warning('Vendor registration decision email was not sent because no valid email is available.', [
                'request_id' => (int) $vendorRequest->request_id,
            ]);

            return;
        }

        $vendorName = trim(implode(' ', array_filter([
            $submittedData['first_name'] ?? null,
            $submittedData['middle_name'] ?? null,
            $submittedData['last_name'] ?? null,
        ])));

        try {
            if ($vendorRequest->status === 'Approved') {
                Mail::to($recipient)->send(new VendorSelfRegistrationApprovedMail(
                    vendorName: $vendorName !== '' ? $vendorName : 'Vendor',
                ));
            } else {
                Mail::to($recipient)->send(new VendorSelfRegistrationRejectedMail(
                    vendorName: $vendorName !== '' ? $vendorName : 'Vendor',
                    reviewRemarks: $vendorRequest->review_remarks,
                ));
            }
        } catch (Throwable $exception) {
            Log::warning('Vendor registration decision email delivery failed.', [
                'request_id' => (int) $vendorRequest->request_id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function scheduleDecisionNotification(
        VendorApprovalRequest $vendorRequest,
        ?MarketStaff $recipient,
        PortalNotificationService $notifications
    ): void {
        if (! $recipient) {
            return;
        }

        $requestId = (int) $vendorRequest->request_id;
        $vendorId = $vendorRequest->vendor_id === null
            ? null
            : (int) $vendorRequest->vendor_id;
        $requestType = $vendorRequest->request_type;
        $status = $vendorRequest->status;

        if (
            ! in_array($requestType, ['registration', 'update'], true)
            || ! in_array($status, ['Approved', 'Rejected'], true)
        ) {
            return;
        }

        $remarks = trim((string) $vendorRequest->review_remarks);
        $isRegistration = $requestType === 'registration';
        $isApproved = $status === 'Approved';

        $eventType = 'vendor_request.'.($isRegistration ? 'registration' : 'update').'.'.strtolower($status);
        $title = match ([$isRegistration, $isApproved]) {
            [true, true] => 'Vendor registration request approved',
            [true, false] => 'Vendor registration request rejected',
            [false, true] => 'Vendor profile update request approved',
            default => 'Vendor profile update request rejected',
        };
        $message = match ([$isRegistration, $isApproved]) {
            [true, true] => "Your vendor registration request #{$requestId} was approved. Vendor #{$vendorId} was created with Pending status until required documents are verified.",
            [true, false] => "Your vendor registration request #{$requestId} was rejected.",
            [false, true] => "Your vendor profile update request #{$requestId} was approved for vendor #{$vendorId}.",
            default => "Your vendor profile update request #{$requestId} for vendor #{$vendorId} was rejected.",
        };

        if (! $isApproved && $remarks !== '') {
            $message .= ' Review remarks: '.$remarks;
        }

        $reference = "Request #{$requestId}";

        if ($vendorId !== null) {
            $reference .= " | Vendor #{$vendorId}";
        }

        $notifications->sendAfterCommit(
            $recipient,
            category: $eventType,
            title: $title,
            message: $message,
            relatedRecordType: 'vendor_approval_request',
            relatedRecordId: $requestId,
            destinationRoute: $recipient->status === 'Active'
                ? 'market-staff.requests.show'
                : null,
            destinationParameters: $recipient->status === 'Active'
                ? ['requestId' => $requestId]
                : [],
            displayReference: $reference,
        );
    }

    private function applySearch($query, string $search): void
    {
        $query->where(function ($matches) use ($search): void {
            if (ctype_digit($search)) {
                $matches->where('request_id', (int) $search)
                    ->orWhere('vendor_id', (int) $search);
            }

            foreach (preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) as $term) {
                $pattern = '%'.$term.'%';
                $matches->orWhere('submitted_data->first_name', 'like', $pattern)
                    ->orWhere('submitted_data->last_name', 'like', $pattern)
                    ->orWhere('submitted_data->business_name', 'like', $pattern)
                    ->orWhereHas('vendor', function ($vendor) use ($pattern): void {
                        $vendor->where('first_name', 'like', $pattern)
                            ->orWhere('middle_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern)
                            ->orWhere('business_name', 'like', $pattern);
                    });
                $matches->orWhereHas('staff', function ($staff) use ($pattern): void {
                    $staff->where('first_name', 'like', $pattern)
                        ->orWhere('last_name', 'like', $pattern);
                });
            }
        });
    }

    private function ensurePending(VendorApprovalRequest $vendorRequest): void
    {
        if ($vendorRequest->status !== 'Pending') {
            throw ValidationException::withMessages([
                'request' => 'This request has already been reviewed and cannot be processed again.',
            ]);
        }
    }

    private function newAccessCode(): string
    {
        do {
            $code = bin2hex(random_bytes(32));
        } while (Vendor::query()->where('access_code', $code)->exists());

        return $code;
    }
}
