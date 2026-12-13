<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketStaff;
use App\Models\Stall;
use App\Models\Vendor;
use App\Models\VendorApprovalRequest;
use App\Models\VendorDocument;
use App\Models\VendorSelfRegistrationRequest;
use App\Notifications\MarketStaffNotification;
use App\Services\VendorAccountProvisioner;
use App\Services\VendorDocumentDeletionService;
use App\Services\VendorDocumentSubmissionService;
use App\Services\VendorLoginCodeService;
use App\Support\AuditLogger;
use App\Support\MarketStaffAssignmentNotifier;
use App\Support\PortalNotificationService;
use App\Support\VendorDataValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorController extends Controller
{
    private const ADMIN_ASSISTED_REGISTRATION_ACTION = 'vendor_registered_admin_assisted';

    public function __construct(
        private readonly VendorDataValidator $vendorDataValidator,
        private readonly VendorDocumentSubmissionService $documentSubmissionService,
        private readonly VendorAccountProvisioner $accountProvisioner,
        private readonly VendorLoginCodeService $loginCodeService
    ) {}

    public function index(Request $request)
    {
        $query = Vendor::query()->with([
            'staff',
            'currentReservation.stalls',
        ]);

        if ($search = trim((string) $request->input('q'))) {
            $query->where(function ($w) use ($search) {
                $w->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('business_name', 'like', "%{$search}%")
                    ->orWhere('contact_number', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhereHas('reservations.stalls', function ($s) use ($search) {
                        $s->where('stall_number', 'like', "%{$search}%");
                    });
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($section = $request->input('section')) {
            $query->whereHas('reservations.stalls', function ($s) use ($section) {
                $s->where('stall_type', $section);
            });
        }

        $vendors = $query
            ->with(['account', 'documents'])
            ->orderByDesc('vendor_id')
            ->paginate(10)
            ->withQueryString();
        $vendorIds = $vendors->getCollection()
            ->pluck('vendor_id')
            ->map(fn ($vendorId) => (int) $vendorId)
            ->all();
        $adminAssistedVendorIds = AuditLog::query()
            ->where('module', 'Vendor Management')
            ->where('action', self::ADMIN_ASSISTED_REGISTRATION_ACTION)
            ->whereIn('affected_record_id', $vendorIds)
            ->pluck('affected_record_id')
            ->map(fn ($vendorId) => (int) $vendorId)
            ->all();
        $selfRegisteredVendorIds = VendorSelfRegistrationRequest::query()
            ->where('status', 'Approved')
            ->whereIn('vendor_id', $vendorIds)
            ->pluck('vendor_id')
            ->map(fn ($vendorId) => (int) $vendorId)
            ->all();

        return view('admin.vendors.index', [
            'vendors' => $vendors,
            'adminAssistedVendorIds' => $adminAssistedVendorIds,
            'selfRegisteredVendorIds' => $selfRegisteredVendorIds,
            'totalVendors' => Vendor::count(),
            'activeVendors' => Vendor::where('status', 'Active')->count(),
            'pendingVendors' => Vendor::where('status', 'Pending')->count(),
            'inactiveVendors' => Vendor::where('status', 'Inactive')->count(),
            'sections' => Stall::whereNotNull('stall_type')
                ->distinct()
                ->orderBy('stall_type')
                ->pluck('stall_type'),
        ]);
    }

    public function create()
    {
        return view('admin.vendors.form', [
            'vendor' => new Vendor(['status' => 'Pending']),
            'staff' => MarketStaff::query()
                ->eligibleForResponsibilities()
                ->orderBy('first_name')
                ->get(),
            'availableDocumentTypes' => config('vendor_documents.required', []),
        ]);
    }

    public function store(Request $request)
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }

        $data = $this->vendorDataValidator->adminAssistedRegistration($request);

        $created = DB::transaction(function () use ($data, $request): array {
            $this->ensureNoPendingRegistrationClaim(
                $data['email'],
                $data['contact_number']
            );

            $assignedStaffId = filled($data['staff_id'] ?? null)
                ? (int) $data['staff_id']
                : null;
            if ($assignedStaffId !== null) {
                $assignedStaff = MarketStaff::query()
                    ->whereKey($assignedStaffId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $assignedStaff->isEligibleForResponsibilities()) {
                    throw ValidationException::withMessages([
                        'staff_id' => 'The selected Market Staff member is inactive or has not completed account activation.',
                    ]);
                }
            }

            $vendor = Vendor::query()->create([
                ...$data,
                'staff_id' => $assignedStaffId,
                'status' => 'Pending',
                'access_code' => $this->newLegacyAccessCode(),
            ]);
            $account = $this->accountProvisioner->provision($vendor, $data['email']);

            $administrator = $request->attributes->get('administrator');
            AuditLog::query()->create([
                'actor_type' => 'admin',
                'actor_id' => (int) $request->session()->get('admin_id'),
                'actor_name' => $administrator
                    ? trim($administrator->first_name.' '.$administrator->last_name)
                    : null,
                'action' => self::ADMIN_ASSISTED_REGISTRATION_ACTION,
                'module' => 'Vendor Management',
                'description' => "Admin-assisted registration created Vendor account {$account->vendor_id}.",
                'affected_record_id' => (string) $account->vendor_id,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            return [$vendor, $account];
        });

        [$vendor, $account] = $created;
        $code = $this->loginCodeService->issue($account);
        $invitationSent = $this->loginCodeService->deliver($account, $code);

        return redirect()->route('admin.vendors.index')
            ->with(
                'success',
                $invitationSent
                    ? "Vendor {$vendor->full_name} ({$vendor->code}) was registered as Pending. A one-time sign-in code was sent to the Vendor's email."
                    : "Vendor {$vendor->full_name} ({$vendor->code}) was registered as Pending. The Vendor can request a new one-time sign-in code from the login page."
            );
    }

    public function edit(Vendor $vendor)
    {
        $staff = MarketStaff::query()
            ->eligibleForResponsibilities()
            ->orderBy('first_name')
            ->get();

        if ($vendor->staff && ! $vendor->staff->isEligibleForResponsibilities()) {
            $staff->prepend($vendor->staff);
        }

        return view('admin.vendors.form', [
            'vendor' => $vendor->load('documents'),
            'staff' => $staff,
            'availableDocumentTypes' => $this->getAvailableDocumentTypes($vendor),
        ]);
    }

    public function update(
        Request $request,
        Vendor $vendor,
        MarketStaffAssignmentNotifier $assignmentNotifier
    ) {
        $data = $this->validated($request, $vendor);
        $newStaffId = (int) MarketStaff::query()
            ->findOrFail($data['staff_id'])
            ->staff_id;
        $preflightPreviousStaffId = $vendor->staff_id === null
            ? null
            : (int) $vendor->staff_id;
        $staffIdsToLock = collect([$preflightPreviousStaffId, $newStaffId])
            ->filter(fn ($staffId): bool => $staffId !== null)
            ->map(fn ($staffId): int => (int) $staffId)
            ->unique()
            ->sort()
            ->values();

        // If all four required documents are not verified,
        // keep an inactive vendor inactive and all other vendors Pending.
        if (! $vendor->hasVerifiedRequiredDocuments()) {
            $data['status'] = $vendor->status === 'Inactive'
                ? 'Inactive'
                : 'Pending';
        } else {
            // Once all documents are verified, only Active or Inactive is allowed.
            if (! in_array($data['status'], ['Active', 'Inactive'], true)) {
                return back()
                    ->withInput()
                    ->withErrors([
                        'status' => 'This vendor must be assigned either Active or Inactive status.',
                    ]);
            }
        }

        [$vendor, $previousStaffId] = DB::transaction(function () use (
            $vendor,
            $data,
            $newStaffId,
            $preflightPreviousStaffId,
            $staffIdsToLock
        ): array {
            $lockedStaff = MarketStaff::query()
                ->whereIn('staff_id', $staffIdsToLock)
                ->orderBy('staff_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('staff_id');
            $assignedStaff = $lockedStaff->get($newStaffId);
            if (! $assignedStaff) {
                throw ValidationException::withMessages([
                    'staff_id' => 'The selected Market Staff account no longer exists.',
                ]);
            }

            $lockedVendor = Vendor::query()
                ->whereKey($vendor->vendor_id)
                ->lockForUpdate()
                ->firstOrFail();
            $previousStaffId = $lockedVendor->staff_id === null
                ? null
                : (int) $lockedVendor->staff_id;

            if ($previousStaffId !== $preflightPreviousStaffId) {
                throw ValidationException::withMessages([
                    'staff_id' => 'The Vendor assignment changed while this page was open. Refresh and try again.',
                ]);
            }

            if (
                $previousStaffId !== $newStaffId
                && ! $assignedStaff->isEligibleForResponsibilities()
            ) {
                throw ValidationException::withMessages([
                    'staff_id' => 'The selected Market Staff member is inactive or has not completed account activation.',
                ]);
            }

            $lockedVendor->update($data);
            $this->accountProvisioner->synchronizeEmail(
                $lockedVendor,
                $data['email'] ?? null
            );

            return [$lockedVendor, $previousStaffId];
        }, 3);

        AuditLogger::record(
            $request,
            'updated',
            'Vendors',
            'Updated a vendor record.',
            $vendor->vendor_id
        );

        if ($previousStaffId !== $newStaffId) {
            $vendorCode = $vendor->code;
            $deliveries = [];

            if ($previousStaffId !== null) {
                $deliveries[] = [
                    'staff_id' => $previousStaffId,
                    'notification' => new MarketStaffNotification(
                        eventType: 'vendor.assignment.transferred_away',
                        title: 'Vendor assignment transferred',
                        message: "Vendor {$vendorCode} was reassigned from you to another Market Staff member by Market Administration.",
                        displayReference: $vendorCode,
                    ),
                ];
            }

            $deliveries[] = [
                'staff_id' => $newStaffId,
                'notification' => new MarketStaffNotification(
                    eventType: 'vendor.assignment.received',
                    title: 'Vendor assignment received',
                    message: "Vendor {$vendorCode} was assigned to you by Market Administration.",
                    displayReference: $vendorCode,
                ),
            ];

            $assignmentNotifier->afterCommit($deliveries);
        }

        return redirect()->route('admin.vendors.edit', $vendor)
            ->with('success', 'Vendor record updated.');
    }

    // DELETE VENDOR
    public function destroy(Request $request, Vendor $vendor)
    {
        if ($vendor->reservations()->exists()) {
            return redirect()->route('admin.vendors.index')
                ->with('error', 'This vendor cannot be deleted because reservation history exists. You can mark the vendor as Inactive instead.');
        }

        if ($vendor->reservationRequests()->exists()) {
            return redirect()->route('admin.vendors.index')
                ->with('error', 'This vendor cannot be deleted because reservation request history exists. Mark the vendor as Inactive instead.');
        }

        if ($vendor->documents()->exists()) {
            return redirect()->route('admin.vendors.index')
                ->with('error', 'This vendor cannot be deleted because document records exist. Mark the vendor as Inactive instead.');
        }

        if ($vendor->approvalRequests()->exists()) {
            return redirect()->route('admin.vendors.index')
                ->with('error', 'This vendor cannot be deleted because approval request history exists. Mark the vendor as Inactive instead.');
        }

        if (Schema::hasTable('vendor_accounts') && $vendor->account()->exists()) {
            return redirect()->route('admin.vendors.index')
                ->with('error', 'This vendor has an authentication account and cannot be deleted. Mark the vendor as Inactive instead.');
        }

        $vendorName = $vendor->full_name;
        $vendorId = $vendor->vendor_id;

        $vendor->delete();

        AuditLogger::record(
            $request,
            'deleted',
            'Vendors',
            'Deleted a vendor record.',
            $vendorId
        );

        return redirect()->route('admin.vendors.index')
            ->with('success', "Vendor {$vendorName} was deleted successfully.");
    }

    /*
    |--------------------------------------------------------------------------
    | VENDOR DOCUMENT MANAGEMENT
    |--------------------------------------------------------------------------
    */

    public function storeDocument(Request $request, Vendor $vendor)
    {
        $allowedTypes = array_merge(
            config('vendor_documents.required', []),
            ['Other']
        );

        $data = $request->validate([
            'document_type' => [
                'required',
                'string',
                'max:100',
                Rule::in($allowedTypes),
            ],
            'quantity_required' => [
                'required',
                'integer',
                'min:1',
                'max:99',
            ],
            'quantity_submitted' => [
                'required',
                'integer',
                'min:0',
                'max:99',
            ],
            'submission_date' => [
                'nullable',
                'date',
            ],
            'document_file' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:5120',
            ],
        ]);

        $file = $data['document_file'];
        unset($data['document_file']);

        $document = $this->documentSubmissionService->store($vendor, $data, $file);

        AuditLogger::record(
            $request,
            'document_uploaded',
            'Documents',
            'Added a vendor document submission.',
            $document->document_id
        );

        return back()->with('success', 'Document uploaded successfully.');
    }

    public function viewDocument(VendorDocument $document)
    {
        if (
            ! $document->file_path ||
            ! Storage::disk('local')->exists($document->file_path)
        ) {
            abort(404, 'Document file not found.');
        }

        $filePath = Storage::disk('local')->path($document->file_path);

        $mimeType = Storage::disk('local')->mimeType($document->file_path);

        return response()->file($filePath, [
            'Content-Type' => $mimeType,
        ]);
    }

    public function updateDocumentVerification(
        Request $request,
        VendorDocument $document,
        PortalNotificationService $notifications
    ) {
        $data = Validator::make($request->all(), [
            'verification_status' => [
                'required',
                Rule::in(['Verified', 'Rejected']),
            ],
            'verification_remarks' => [
                'nullable',
                'string',
                'max:1000',
                'required_if:verification_status,Rejected',
            ],
        ])->validateWithBag('verification-'.$document->document_id);

        [
            $vendor,
            $allDocumentsVerified,
            $documentType,
            $documentId,
            $statusChanged,
        ] = DB::transaction(function () use ($document, $data): array {
            $vendor = Vendor::query()
                ->lockForUpdate()
                ->findOrFail($document->vendor_id);
            $document = VendorDocument::query()
                ->lockForUpdate()
                ->findOrFail($document->document_id);
            $statusChanged = $document->verification_status !== $data['verification_status'];

            $document->update([
                'verification_status' => $data['verification_status'],
                'verification_remarks' => $data['verification_remarks'] ?? null,
                'verified_at' => $data['verification_status'] === 'Verified'
                    ? now()
                    : null,
            ]);

            $allDocumentsVerified = true;

            foreach (config('vendor_documents.required', []) as $documentType) {
                $latestDocument = $vendor->documents()
                    ->where('document_type', $documentType)
                    ->orderByDesc('document_id')
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $latestDocument
                    || $latestDocument->verification_status !== 'Verified'
                    || ! $latestDocument->hasValidStoredFile()
                ) {
                    $allDocumentsVerified = false;
                    break;
                }
            }

            if (! $allDocumentsVerified) {
                if ($vendor->status !== 'Inactive') {
                    $vendor->update(['status' => 'Pending']);
                }
            } elseif ($vendor->status === 'Pending') {
                $vendor->update(['status' => 'Active']);
            }

            return [
                $vendor,
                $allDocumentsVerified,
                (string) $document->document_type,
                (int) $document->document_id,
                $statusChanged,
            ];
        });

        if ($statusChanged) {
            $verified = $data['verification_status'] === 'Verified';
            $remarks = trim((string) ($data['verification_remarks'] ?? ''));
            $message = $verified
                ? "Your {$documentType} document was verified."
                : "Your {$documentType} document was rejected.";

            if (! $verified && $remarks !== '') {
                $message .= ' Review remarks: '.$remarks;
            }

            $notifications->sendAfterCommit(
                $vendor,
                category: 'vendor.document.'.strtolower($data['verification_status']),
                title: $verified ? 'Vendor document verified' : 'Vendor document rejected',
                message: $message,
                relatedRecordType: 'vendor_document',
                relatedRecordId: $documentId,
                destinationRoute: 'vendor.documents.index',
                displayReference: "{$documentType} | Vendor #{$vendor->vendor_id}",
            );
        }

        AuditLogger::record(
            $request,
            'document_verification_updated',
            'Documents',
            'Set document verification status to '.$data['verification_status'].'.',
            $document->document_id
        );

        if ($vendor->status === 'Inactive') {
            $message = 'Document verification status updated. The vendor remains Inactive until an Administrator explicitly reactivates the account.';
        } elseif ($allDocumentsVerified) {
            $message = 'Document verified. All required documents are approved. Vendor is now Active.';
        } else {
            $message = 'Document verification status updated. Vendor remains Pending until all required documents are verified.';
        }

        return back()->with('success', $message);
    }

    public function destroyDocument(
        Request $request,
        VendorDocument $document,
        VendorDocumentDeletionService $documentDeletion
    ) {
        // Verified documents are permanent records.
        if ($document->verification_status === 'Verified') {
            return back()->with(
                'error',
                'This document has already been approved and cannot be deleted.'
            );
        }

        try {
            $cleanupWarning = $documentDeletion->delete($document);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        AuditLogger::record(
            $request,
            'document_deleted',
            'Documents',
            'Removed a vendor document submission.',
            $document->document_id
        );

        if ($cleanupWarning !== null) {
            return back()->with('error', $cleanupWarning);
        }

        return back()->with(
            'success',
            'Document and uploaded file removed.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | AVAILABLE DOCUMENT TYPES
    |--------------------------------------------------------------------------
    */

    private function getAvailableDocumentTypes(Vendor $vendor): array
    {
        $documentTypes = [
            'Business Permit',
            'Barangay Clearance',
            'Valid Government ID',
            'Cedula',
            'Other',
        ];

        $submittedTypes = $vendor->documents()
            ->pluck('document_type')
            ->toArray();

        return array_values(
            array_diff($documentTypes, $submittedTypes)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | VENDOR VALIDATION
    |--------------------------------------------------------------------------
    */

    private function validated(Request $request, ?Vendor $vendor = null): array
    {
        return $this->vendorDataValidator->administrator($request, $vendor);
    }

    private function ensureNoPendingRegistrationClaim(
        string $email,
        string $contactNumber
    ): void {
        $selfRegistration = VendorSelfRegistrationRequest::query()
            ->where('status', 'Pending')
            ->where(function ($query) use ($email, $contactNumber): void {
                $query->whereRaw('LOWER(TRIM(pending_email)) = ?', [$email])
                    ->orWhere('pending_contact_number', $contactNumber);
            })
            ->lockForUpdate()
            ->first();

        if ($selfRegistration) {
            $emailMatches = mb_strtolower(trim((string) $selfRegistration->pending_email)) === $email;
            $field = $emailMatches ? 'email' : 'contact_number';

            throw ValidationException::withMessages([
                $field => 'A registration using these details is already awaiting review.',
            ]);
        }

        $staffRegistrationRequests = VendorApprovalRequest::query()
            ->where('request_type', 'registration')
            ->where('status', 'Pending')
            ->lockForUpdate()
            ->get(['submitted_data']);

        foreach ($staffRegistrationRequests as $registrationRequest) {
            $submittedData = $registrationRequest->submitted_data;
            $submittedEmail = $submittedData['email'] ?? null;
            $submittedContactNumber = $submittedData['contact_number'] ?? null;
            $emailMatches = is_string($submittedEmail)
                && mb_strtolower(trim($submittedEmail)) === $email;

            if ($emailMatches || $submittedContactNumber === $contactNumber) {
                $field = $emailMatches ? 'email' : 'contact_number';

                throw ValidationException::withMessages([
                    $field => 'A registration using these details is already awaiting review.',
                ]);
            }
        }
    }

    private function newLegacyAccessCode(): string
    {
        do {
            $code = bin2hex(random_bytes(32));
        } while (Vendor::query()->where('access_code', $code)->exists());

        return $code;
    }
}
