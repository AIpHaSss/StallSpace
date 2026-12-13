<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\VendorSelfRegistrationApprovedMail;
use App\Mail\VendorSelfRegistrationRejectedMail;
use App\Models\Vendor;
use App\Models\VendorSelfRegistrationRequest;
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

class VendorSelfRegistrationController extends Controller
{
    public function __construct(
        private readonly VendorDataValidator $vendorDataValidator,
        private readonly VendorAccountProvisioner $accountProvisioner
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['Pending', 'Approved', 'Rejected', 'all'])],
        ]);

        $status = $filters['status'] ?? 'Pending';
        $query = VendorSelfRegistrationRequest::query()
            ->with(['reviewer:admin_id,first_name,last_name', 'vendor:vendor_id,first_name,last_name'])
            ->orderByRaw("CASE WHEN status = 'Pending' THEN 0 ELSE 1 END")
            ->orderByDesc('submitted_at')
            ->orderByDesc('request_id');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $requests = $query->paginate(15)->withQueryString();

        return view('admin.vendor-self-registrations.index', compact('requests', 'status'));
    }

    public function show(int $requestId): View
    {
        $registration = VendorSelfRegistrationRequest::query()
            ->with([
                'reviewer:admin_id,first_name,last_name',
                'vendor:vendor_id,first_name,last_name,business_name,status',
            ])
            ->where('request_id', $requestId)
            ->firstOrFail();

        return view('admin.vendor-self-registrations.show', compact('registration'));
    }

    public function approve(
        Request $request,
        int $requestId,
        PortalNotificationService $notifications
    ): RedirectResponse {
        $data = $request->validate([
            'review_remarks' => ['nullable', 'string', 'max:1000'],
        ]);
        $approval = DB::transaction(function () use (
            $request,
            $requestId,
            $data,
            $notifications
        ): array {
            $registration = VendorSelfRegistrationRequest::query()
                ->where('request_id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensurePending($registration);

            $email = mb_strtolower(trim((string) $registration->pending_email));
            if ($email === '') {
                throw ValidationException::withMessages([
                    'request' => 'This registration is missing a valid email address and cannot be approved.',
                ]);
            }

            $submittedData = $registration->submitted_data;
            $submittedData['email'] = $email;
            $vendorName = trim(implode(' ', array_filter([
                $submittedData['first_name'] ?? null,
                $submittedData['middle_name'] ?? null,
                $submittedData['last_name'] ?? null,
            ])));
            $vendorData = $this->vendorDataValidator
                ->validateRegistrationData($submittedData);
            $vendorData['email'] = $email;

            $vendor = Vendor::query()->create([
                ...$vendorData,
                'staff_id' => null,
                'status' => 'Pending',
                'access_code' => $this->newAccessCode(),
            ]);

            $this->accountProvisioner->provision($vendor, $email);

            $registration->forceFill([
                'status' => 'Approved',
                'vendor_id' => $vendor->vendor_id,
                'reviewer_admin_id' => (int) $request->session()->get('admin_id'),
                'review_remarks' => $data['review_remarks'] ?? null,
                'reviewed_at' => now(),
                'pending_email' => null,
                'pending_contact_number' => null,
            ])->save();

            $this->scheduleVendorDecisionNotification(
                $registration,
                $vendor,
                'Approved',
                $data['review_remarks'] ?? null,
                $notifications
            );

            $request->attributes->set('audit_actor_type', 'admin');
            AuditLogger::record(
                $request,
                'vendor_self_registration_approved',
                'Vendor Self-Registration',
                'Market Administrator approved a vendor self-registration request.',
                $registration->request_id
            );

            return [
                'registration' => $registration,
                'recipient' => $email,
                'vendor_name' => $vendorName !== '' ? $vendorName : 'Vendor',
            ];
        });

        $registration = $approval['registration'];
        $recipient = $approval['recipient'];

        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false) {
            try {
                Mail::to($recipient)->send(new VendorSelfRegistrationApprovedMail(
                    vendorName: $approval['vendor_name'],
                ));
            } catch (Throwable $exception) {
                Log::warning('Vendor self-registration approval email delivery failed.', [
                    'request_id' => (int) $registration->request_id,
                    'exception' => $exception::class,
                ]);
            }
        } else {
            Log::warning('Vendor self-registration approval email was not sent because no valid email is available.', [
                'request_id' => (int) $registration->request_id,
            ]);
        }

        return redirect()
            ->route('admin.vendor-self-registrations.show', $registration->request_id)
            ->with(
                'success',
                'Registration approved. The vendor remains Pending until all required documents are verified and can now request a sign-in code by email.'
            );
    }

    public function reject(
        Request $request,
        int $requestId,
        PortalNotificationService $notifications
    ): RedirectResponse {
        $data = $request->validate([
            'review_remarks' => ['required', 'string', 'max:1000'],
        ]);

        $rejection = DB::transaction(function () use (
            $request,
            $requestId,
            $data,
            $notifications
        ): array {
            $registration = VendorSelfRegistrationRequest::query()
                ->where('request_id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensurePending($registration);
            $vendor = $registration->vendor_id === null
                ? null
                : Vendor::query()->find($registration->vendor_id);
            $submittedData = $registration->submitted_data;
            $recipient = trim((string) ($registration->pending_email ?? ''));

            if ($recipient === '') {
                $recipient = trim((string) ($submittedData['email'] ?? ''));
            }

            $reviewRemarks = trim($data['review_remarks']);
            $vendorName = trim(implode(' ', array_filter([
                $submittedData['first_name'] ?? null,
                $submittedData['middle_name'] ?? null,
                $submittedData['last_name'] ?? null,
            ])));

            $registration->forceFill([
                'status' => 'Rejected',
                'reviewer_admin_id' => (int) $request->session()->get('admin_id'),
                'review_remarks' => $reviewRemarks,
                'reviewed_at' => now(),
                'pending_email' => null,
                'pending_contact_number' => null,
            ])->save();

            $this->scheduleVendorDecisionNotification(
                $registration,
                $vendor,
                'Rejected',
                $reviewRemarks,
                $notifications
            );

            $request->attributes->set('audit_actor_type', 'admin');
            AuditLogger::record(
                $request,
                'vendor_self_registration_rejected',
                'Vendor Self-Registration',
                'Market Administrator rejected a vendor self-registration request.',
                $registration->request_id
            );

            return [
                'registration' => $registration,
                'recipient' => $recipient,
                'vendor_name' => $vendorName !== '' ? $vendorName : 'Vendor',
                'review_remarks' => $reviewRemarks,
            ];
        });

        $registration = $rejection['registration'];
        $recipient = $rejection['recipient'];

        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false) {
            try {
                Mail::to($recipient)->send(new VendorSelfRegistrationRejectedMail(
                    vendorName: $rejection['vendor_name'],
                    reviewRemarks: $rejection['review_remarks'],
                ));
            } catch (Throwable $exception) {
                Log::warning('Vendor self-registration rejection email delivery failed.', [
                    'request_id' => (int) $registration->request_id,
                    'exception' => $exception::class,
                ]);
            }
        } else {
            Log::warning('Vendor self-registration rejection email was not sent because no valid email is available.', [
                'request_id' => (int) $registration->request_id,
            ]);
        }

        return redirect()
            ->route('admin.vendor-self-registrations.show', $registration->request_id)
            ->with('success', 'Self-registration request rejected. Review remarks were recorded.');
    }

    private function ensurePending(VendorSelfRegistrationRequest $registration): void
    {
        if ($registration->status !== 'Pending') {
            throw ValidationException::withMessages([
                'request' => 'This request has already been reviewed and cannot be processed again.',
            ]);
        }
    }

    private function scheduleVendorDecisionNotification(
        VendorSelfRegistrationRequest $registration,
        ?Vendor $vendor,
        string $status,
        ?string $remarks,
        PortalNotificationService $notifications
    ): void {
        if (! $vendor) {
            return;
        }

        $requestId = (int) $registration->request_id;
        $approved = $status === 'Approved';
        $message = $approved
            ? "Your self-registration request #{$requestId} was approved. Your account remains Pending until required documents are verified."
            : "Your self-registration request #{$requestId} was rejected.";

        if (! $approved && trim((string) $remarks) !== '') {
            $message .= ' Review remarks: '.trim((string) $remarks);
        }

        $notifications->sendAfterCommit(
            $vendor,
            category: 'vendor.self_registration.'.strtolower($status),
            title: $approved
                ? 'Vendor registration approved'
                : 'Vendor registration rejected',
            message: $message,
            relatedRecordType: 'vendor_self_registration_request',
            relatedRecordId: $requestId,
            destinationRoute: 'vendor.account',
            destinationParameters: [],
            displayReference: "Self-registration #{$requestId}",
        );
    }

    private function newAccessCode(): string
    {
        do {
            $code = bin2hex(random_bytes(32));
        } while (Vendor::query()->where('access_code', $code)->exists());

        return $code;
    }
}
