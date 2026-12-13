<?php

namespace App\Http\Controllers;

use App\Mail\VendorSelfRegistrationReceivedMail;
use App\Models\Vendor;
use App\Models\VendorAccount;
use App\Models\VendorApprovalRequest;
use App\Models\VendorSelfRegistrationRequest;
use App\Services\AdminNotificationEmailService;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use App\Support\VendorDataValidator;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class VendorSelfRegistrationController extends Controller
{
    public function __construct(
        private readonly VendorDataValidator $vendorDataValidator
    ) {}

    public function create(): View
    {
        return view('vendor.register');
    }

    public function store(
        Request $request,
        PortalNotificationService $notifications,
        AdminNotificationEmailService $adminEmails
    ): RedirectResponse {
        $email = $request->input('email');

        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }

        $data = $this->vendorDataValidator->selfRegistration($request);
        $email = $data['email'];

        $this->ensureEmailAvailable($email);

        if ($this->hasPendingStaffRegistration($email, $data['contact_number'])) {
            throw ValidationException::withMessages([
                'email' => 'A registration using these details is already awaiting review.',
            ]);
        }

        try {
            $registration = DB::transaction(function () use (
                $data,
                $email,
                $notifications
            ): VendorSelfRegistrationRequest {
                $registration = VendorSelfRegistrationRequest::query()->create([
                    'submitted_data' => $data,
                    'pending_email' => $email,
                    'pending_contact_number' => $data['contact_number'],
                    'status' => 'Pending',
                    'submitted_at' => now(),
                ]);

                $applicantName = trim(implode(' ', array_filter([
                    $data['first_name'],
                    $data['middle_name'] ?? null,
                    $data['last_name'],
                ])));
                $requestId = (int) $registration->request_id;

                $notifications->sendToActiveAdministratorsAfterCommit(
                    category: 'vendor.self_registration.submitted',
                    title: 'New vendor self-registration',
                    message: "{$applicantName} submitted a self-registration for {$data['business_name']} (email {$email}, contact {$data['contact_number']}).",
                    relatedRecordType: 'vendor_self_registration_request',
                    relatedRecordId: $requestId,
                    destinationRoute: 'admin.vendor-self-registrations.show',
                    destinationParameters: ['requestId' => $requestId],
                    displayReference: "Self-registration #{$requestId}",
                );

                return $registration;
            });
        } catch (QueryException $exception) {
            $duplicateField = $this->duplicatePendingClaimField($exception);
            if ($duplicateField !== null) {
                throw ValidationException::withMessages([
                    $duplicateField => 'A registration using these details is already awaiting review.',
                ]);
            }

            throw $exception;
        }

        AuditLogger::record(
            $request,
            'vendor_self_registration_submitted',
            'Vendor Self-Registration',
            'A vendor submitted a self-registration request.',
            $registration->request_id
        );

        $vendorName = trim(implode(' ', array_filter([
            $data['first_name'],
            $data['middle_name'] ?? null,
            $data['last_name'],
        ])));

        try {
            Mail::to($email)->send(new VendorSelfRegistrationReceivedMail(
                vendorName: $vendorName !== '' ? $vendorName : 'Vendor',
                businessName: $data['business_name'],
                submittedDate: $registration->submitted_at->format('M d, Y'),
            ));
        } catch (Throwable $exception) {
            Log::warning('Vendor self-registration receipt email delivery failed.', [
                'exception' => $exception::class,
            ]);
        }

        $adminEmails->sendToAdministrators(
            eventType: 'vendor.self_registration.submitted',
            subject: 'New vendor self-registration awaiting review',
            message: "{$vendorName} submitted a registration for {$data['business_name']} on "
                .$registration->submitted_at->format('M d, Y').'.',
            actionLabel: 'Review vendor registrations',
            actionUrl: route('admin.vendor-self-registrations.index'),
        );

        return redirect()
            ->route('vendor.login')
            ->with('status', 'Your registration was submitted for Administrator review. After approval, sign in with a code sent to your registered email.');
    }

    private function ensureEmailAvailable(string $email): void
    {
        $vendorEmailExists = Vendor::query()
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->exists();
        $accountEmailExists = VendorAccount::query()
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->exists();
        $pendingSelfRegistrationExists = VendorSelfRegistrationRequest::query()
            ->where('pending_email', $email)
            ->exists();

        if ($vendorEmailExists || $accountEmailExists || $pendingSelfRegistrationExists) {
            throw ValidationException::withMessages([
                'email' => 'This email cannot be used for a new registration. If you already registered, wait for review or contact the market administrator.',
            ]);
        }
    }

    private function hasPendingStaffRegistration(string $email, string $contactNumber): bool
    {
        $requests = VendorApprovalRequest::query()
            ->where('request_type', 'registration')
            ->where('status', 'Pending')
            ->get(['submitted_data']);

        foreach ($requests as $request) {
            $submitted = $request->submitted_data;
            $submittedEmail = $submitted['email'] ?? null;
            $submittedContact = $submitted['contact_number'] ?? null;

            if (
                (is_string($submittedEmail) && mb_strtolower(trim($submittedEmail)) === $email)
                || $submittedContact === $contactNumber
            ) {
                return true;
            }
        }

        return false;
    }

    private function duplicatePendingClaimField(QueryException $exception): ?string
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $message = strtolower($exception->getMessage());

        if (! in_array($sqlState, ['23000', '23505'], true)) {
            return null;
        }

        if (str_contains($message, 'pending_contact_number')) {
            return 'contact_number';
        }

        return str_contains($message, 'pending_email') ? 'email' : null;
    }
}
