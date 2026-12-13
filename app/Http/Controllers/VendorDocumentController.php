<?php

namespace App\Http\Controllers;

use App\Models\Vendor;
use App\Services\VendorDocumentSubmissionService;
use App\Support\AuditLogger;
use App\Support\PortalNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class VendorDocumentController extends Controller
{
    public function __construct(
        private readonly VendorDocumentSubmissionService $submissionService
    ) {}

    public function store(
        Request $request,
        PortalNotificationService $notifications
    ): RedirectResponse {
        if ($request->session()->get('vendor_auth_method') !== 'email') {
            abort(403);
        }

        $vendor = Vendor::with('account')->findOrFail(
            $request->session()->get('vendor_id')
        );

        abort_unless($vendor->canAccessActivatedVendorAccount(), 403);

        $data = $request->validate([
            'document_type' => [
                'required',
                'string',
                'max:100',
                Rule::in(config('vendor_documents.required', [])),
            ],
            'document_file' => [
                'required',
                'file',
                'extensions:jpg,jpeg,png,pdf',
                'mimes:jpg,jpeg,png,pdf',
                'mimetypes:image/jpeg,image/png,application/pdf',
                'max:5120',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    $mimeTypesByExtension = [
                        'jpg' => ['image/jpeg'],
                        'jpeg' => ['image/jpeg'],
                        'png' => ['image/png'],
                        'pdf' => ['application/pdf'],
                    ];
                    $extension = strtolower($value->getClientOriginalExtension());
                    $mimeType = $value->getMimeType();

                    if (! in_array($mimeType, $mimeTypesByExtension[$extension] ?? [], true)) {
                        $fail('The document extension must match its actual file type.');
                    }
                },
            ],
        ]);

        /** @var UploadedFile $file */
        $file = $data['document_file'];
        unset($data['document_file']);

        $document = $this->submissionService->store(
            $vendor,
            $data,
            $file,
            requireActivatedAccount: true
        );

        $documentType = $document->document_type;
        $notifications->sendToActiveAdministratorsAfterCommit(
            category: 'vendor.document.submitted',
            title: 'New vendor document submitted',
            message: "{$vendor->full_name} submitted a {$documentType} document for review.",
            relatedRecordType: 'vendor_document',
            relatedRecordId: (int) $document->document_id,
            destinationRoute: 'admin.vendors.edit',
            destinationParameters: ['vendor' => (int) $vendor->vendor_id],
            displayReference: "{$documentType} | Vendor #{$vendor->vendor_id}",
        );

        AuditLogger::record(
            $request,
            'document_uploaded',
            'Documents',
            'Added a vendor document submission.',
            $document->document_id
        );

        return back()->with('success', 'Document uploaded and submitted for Administrator review.');
    }
}
