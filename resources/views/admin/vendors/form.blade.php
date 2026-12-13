@extends('layouts.admin')

@php
    $editing = $vendor->exists;
    $pillFor = [
        'Active' => 'pill-green',
        'Pending' => 'pill-yellow',
        'Inactive' => 'pill-gray',
    ];
    $businessTypes = config('vendor.business_types', []);
    $selectedBusinessType = old('business_type', $vendor->business_type);
    $legacyBusinessType = $editing
        && filled($vendor->business_type)
        && ! in_array($vendor->business_type, $businessTypes, true)
        ? $vendor->business_type
        : null;
@endphp

@section('title', $editing ? 'Edit vendor' : 'Register Vendor')
@section('section', 'Vendor Management')
@section('heading', $editing ? 'Edit vendor' : 'Register Vendor')
@section('subheading', $editing ? $vendor->full_name . ' · ' . $vendor->code . ' · ' . $vendor->business_name : 'Register a Vendor account while preserving email verification and document approval requirements.')

@section('back')
<a class="back-link" href="{{ route('admin.vendors.index') }}">
    ← Vendors &nbsp;›&nbsp; {{ $editing ? 'Edit vendor' : 'Register Vendor' }}
</a>
@endsection

@section('actions')
@if ($editing)
    <span class="pill {{ $pillFor[$vendor->status] ?? '' }}">
        {{ $vendor->status }}
    </span>
@endif
@endsection

@section('content')

<form method="POST" action="{{ $editing ? route('admin.vendors.update', $vendor) : route('admin.vendors.store') }}">
    @csrf

    @if ($editing)
        @method('PUT')
    @endif

    <div class="form-grid">
        <section class="panel">
            <div class="panel-head">
                <h3>Basic information</h3>
                <span class="muted tiny">* Required fields</span>
            </div>

            <h4>Vendor identity</h4>

            <div class="row-3 field">
                <div>
                    <label for="first_name">First name <span class="req">*</span></label>
                    <input id="first_name" name="first_name" type="text"
                        placeholder="Enter first name"
                        value="{{ old('first_name', $vendor->first_name) }}" required>
                    @error('first_name')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="middle_name">Middle name / initial</label>
                    <input id="middle_name" name="middle_name" type="text"
                        placeholder="Optional"
                        value="{{ old('middle_name', $vendor->middle_name) }}">
                </div>

                <div>
                    <label for="last_name">Last name <span class="req">*</span></label>
                    <input id="last_name" name="last_name" type="text"
                        placeholder="Enter last name"
                        value="{{ old('last_name', $vendor->last_name) }}" required>
                    @error('last_name')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="row-2 field">
                <div>
                    <label for="business_name">Business name <span class="req">*</span></label>
                    <input id="business_name" name="business_name" type="text"
                        placeholder="Enter registered or trading name"
                        value="{{ old('business_name', $vendor->business_name) }}" required>
                    @error('business_name')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="business_type">Business Type <span class="muted">(optional)</span></label>
                    <select
                        id="business_type"
                        name="business_type"
                        @if ($errors->has('business_type')) aria-invalid="true" aria-describedby="business_type-error" @endif
                    >
                        <option value="">Select business type</option>
                        @if ($legacyBusinessType !== null)
                            <option value="{{ $legacyBusinessType }}" @selected($selectedBusinessType === $legacyBusinessType)>
                                {{ $legacyBusinessType }} (legacy)
                            </option>
                        @endif
                        @foreach ($businessTypes as $businessType)
                            <option value="{{ $businessType }}" @selected($selectedBusinessType === $businessType)>
                                {{ $businessType }}
                            </option>
                        @endforeach
                    </select>
                    @error('business_type')
                        <p id="business_type-error" class="field-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <h4>Contact information</h4>

            <div class="row-2 field">
                <div>
                    <label for="contact_number">Mobile number <span class="req">*</span></label>
                    <input
                        id="contact_number"
                        name="contact_number"
                        type="tel"
                        inputmode="numeric"
                        maxlength="11"
                        minlength="11"
                        pattern="[0-9]{11}"
                        placeholder="e.g. 09171234567"
                        value="{{ old('contact_number', $vendor->contact_number) }}"
                        data-digits-only
                        title="Enter exactly 11 digits."
                        required
                    >

                    @error('contact_number')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="email">Email address @if (! $vendor->exists)<span class="required">*</span>@endif</label>
                    <input id="email" name="email" type="email"
                        placeholder="vendor@email.com"
                        value="{{ old('email', $vendor->email) }}"
                        @if (! $vendor->exists) required @endif>
                    @if (! $vendor->exists)
                        <p class="hint">A one-time sign-in code will be sent to this email to verify ownership. Vendors use the existing email-code sign-in; Admins cannot set a password.</p>
                    @endif
                    @error('email')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="field">
                <label for="address">Complete address <span class="req">*</span></label>
                <input id="address" name="address" type="text"
                    placeholder="House / lot no., street, barangay, city, and province"
                    value="{{ old('address', $vendor->address) }}" required>
                <p class="hint">Use the vendor's current residential or mailing address.</p>
                @error('address')
                    <p class="field-error">{{ $message }}</p>
                @enderror
            </div>

            <div class="field" style="margin-bottom:0">
                <label for="notes">Notes</label>
                <textarea id="notes" name="notes"
                    placeholder="Add relevant vendor information or follow-up reminders...">{{ old('notes', $vendor->notes) }}</textarea>
                <p class="hint">Optional. These notes are visible to market administrators only.</p>
            </div>
        </section>

        <div>
            <section class="panel">
                <h3>Assignment &amp; status</h3>

                <div class="field">
                    <label for="staff_id">
                        Assigned Market Staff
                        @if (! $editing)<span class="muted">(optional)</span>@else<span class="req">*</span>@endif
                    </label>

                    @if ($editing)
                        <select id="staff_id" name="staff_id" required>
                            <option value="">Select Market Staff</option>

                            @foreach ($staff as $member)
                                <option
                                    value="{{ $member->staff_id }}"
                                    @selected((string) old('staff_id', $vendor->staff_id) === (string) $member->staff_id)
                                >
                                    {{ $member->first_name }} {{ $member->last_name }}
                                    @if ($member->status === 'Inactive')
                                        (Inactive — Current Assignment)
                                    @endif
                                </option>
                            @endforeach
                        </select>

                        <p class="hint">
                            Only active staff members can receive new vendor assignments.
                            An existing inactive assignment remains visible until reassigned.
                        </p>
                    @else
                        <select id="staff_id" name="staff_id">
                            <option value="">Not assigned yet</option>

                            @foreach ($staff as $member)
                                <option
                                    value="{{ $member->staff_id }}"
                                    @selected((string) old('staff_id') === (string) $member->staff_id)
                                >
                                    {{ $member->first_name }} {{ $member->last_name }}
                                </option>
                            @endforeach
                        </select>

                        <p class="hint">
                            Assignment can be completed now or managed later.
                        </p>
                    @endif

                    @error('staff_id')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="field" style="margin-bottom:0">
                    <label for="status">Vendor status</label>

                    @if (!$editing)
                        <input
                            type="text"
                            name="status"
                            value="Pending"
                            readonly
                        >
                        <p class="hint">
                            The Vendor must submit all required documents and have them verified before activation.
                        </p>
                    @elseif (!$vendor->hasVerifiedRequiredDocuments())
                        <input
                            type="hidden"
                            name="status"
                            value="{{ $vendor->status === 'Inactive' ? 'Inactive' : 'Pending' }}"
                        >
                        <input
                            type="text"
                            value="{{ $vendor->status === 'Inactive' ? 'Inactive' : 'Pending' }}"
                            readonly
                        >
                        <p class="hint">
                            @if ($vendor->status === 'Inactive')
                                This vendor remains Inactive until all required documents are verified and an Administrator explicitly reactivates the account.
                            @else
                                The vendor must submit all required documents and have them verified before activation.
                            @endif
                        </p>
                    @else
                        <select id="status" name="status">
                            <option value="Active" @selected(old('status', $vendor->status) === 'Active')>
                                Active
                            </option>
                            <option value="Inactive" @selected(old('status', $vendor->status) === 'Inactive')>
                                Inactive
                            </option>
                        </select>
                        <p class="hint">
                            All required documents have been verified.
                        </p>
                    @endif

                    @error('status')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>
            </section>

            @if ($editing)
                <section class="panel">
                    <h3>Record information</h3>
                    <div class="kv">
                        <span>Vendor ID</span>
                        <b>{{ $vendor->code }}</b>
                    </div>
                    <div class="kv">
                        <span>Registered</span>
                        <b>{{ $vendor->created_at?->format('d M Y') }}</b>
                    </div>
                    <div class="kv">
                        <span>Last updated</span>
                        <b>{{ ($vendor->updated_at ?? $vendor->created_at)?->format('d M Y, g:i A') }}</b>
                    </div>
                </section>
            @else
                <section class="panel">
                    <h3>Before you save</h3>
                    <p class="muted tiny">
                        Confirm the Vendor's name, email, and mobile number to avoid duplicate records.
                    </p>
                    <p class="muted tiny" style="margin-top:10px">
                        The account will remain Pending and email-unverified until the Vendor uses the one-time email code. Required documents must still be verified before activation.
                    </p>
                </section>
            @endif
        </div>
    </div>

    <div class="form-footer">
        <span>
            {{ $editing ? 'Changes will update this vendor\'s existing record.' : 'Review the information before registering the Vendor.' }}
        </span>

        <div class="actions">
            <a class="btn btn-outline" href="{{ route('admin.vendors.index') }}">
                Cancel
            </a>
            <button type="submit" class="btn btn-primary">
                {{ $editing ? 'Save changes' : 'Register Vendor' }}
            </button>
        </div>
    </div>
</form>

@if ($editing)
    @php
        $documentTypes = [
            'Business Permit',
            'Barangay Clearance',
            'Valid Government ID',
            'Cedula',
            'Other',
        ];

        $latestDocumentsByType = $vendor->documents
            ->sortByDesc('document_id')
            ->unique('document_type')
            ->keyBy('document_type');

        $availableDocumentTypes = array_values(array_filter(
            $documentTypes,
            function ($type) use ($latestDocumentsByType) {
                $latestDocument = $latestDocumentsByType->get($type);

                return !$latestDocument ||
                    $latestDocument->verification_status === 'Rejected';
            }
        ));

        $hasDocumentUploadErrors =
            $errors->has('document_type') ||
            $errors->has('quantity_required') ||
            $errors->has('quantity_submitted') ||
            $errors->has('submission_date') ||
            $errors->has('document_file');
    @endphp

    <div class="two-col vendor-document-layout" style="margin-top:22px">
        <section class="panel">
            <div class="document-panel-heading">
                <div>
                    <h3>Submitted documents</h3>
                    <p class="muted tiny">
                        Required vendor documents are shared across this vendor's reservations; physical checklist
                        receipt and office verification remain separate for each reservation.
                    </p>
                </div>

                <button
                    class="btn btn-primary btn-sm"
                    type="button"
                    id="openDocumentModal"
                    @disabled(count($availableDocumentTypes) === 0)
                >
                    @include('partials.icon', ['name' => 'plus'])
                    Upload document
                </button>
            </div>

            @if (count($availableDocumentTypes) === 0)
                <p class="hint document-complete-message">
                    All available document types have already been submitted for this vendor.
                </p>
            @endif

            <div class="table-wrap submitted-documents-table">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Document</th>
                            <th>Quantity</th>
                            <th>Record status</th>
                            <th>Verification</th>
                            <th>File</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    @forelse ($vendor->documents as $d)
                        @if (!$loop->first)
                            <tbody class="document-separator" aria-hidden="true">
                                <tr><td colspan="6"></td></tr>
                            </tbody>
                        @endif

                        <tbody class="document-record">
                            <tr class="document-record-row">
                                <td class="document-name">{{ $d->document_type }}</td>

                                <td>
                                    {{ $d->quantity_submitted }} /
                                    {{ $d->quantity_required }}
                                </td>

                                <td>
                                    <span class="pill plain {{ $d->document_status === 'Complete' ? 'pill-green' : 'pill-yellow' }}">
                                        {{ $d->document_status }}
                                    </span>
                                </td>

                                <td>
                                    @php
                                        $verificationPill = [
                                            'Pending' => 'pill-yellow',
                                            'Verified' => 'pill-green',
                                            'Rejected' => 'pill-gray',
                                        ];
                                    @endphp

                                    <span class="pill plain {{ $verificationPill[$d->verification_status] ?? 'pill-gray' }}">
                                        {{ $d->verification_status }}
                                    </span>
                                </td>

                                <td>
                                    @if ($d->file_path)
                                        <a class="document-view-link"
                                            href="{{ route('admin.documents.file', $d) }}"
                                            target="_blank"
                                            rel="noopener">
                                            View file
                                        </a>
                                        <p class="hint document-filename">{{ $d->original_filename }}</p>
                                    @else
                                        <span class="muted tiny">No file</span>
                                    @endif
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="btn btn-outline btn-sm open-review-modal"
                                        data-review-modal="reviewDocumentModal{{ $d->document_id }}"
                                    >
                                        Review
                                    </button>

                                    @if ($d->verification_status === 'Rejected' &&
                                        $latestDocumentsByType->get($d->document_type)?->document_id === $d->document_id)
                                        <button
                                            type="button"
                                            class="btn btn-primary btn-sm open-resubmit-modal"
                                            data-resubmit-type="{{ $d->document_type }}"
                                        >
                                            Resubmit
                                        </button>
                                    @endif

                                    @if ($d->verification_status === 'Verified')
                                        <span class="document-protected-label">
                                            ✓ Approved
                                        </span>
                                    @else
                                        <span class="muted tiny">
                                            Retained for audit
                                        </span>
                                    @endif
                                </td>
                            </tr>

                        </tbody>
                    @empty
                        <tbody>
                            <tr>
                                <td colspan="6" class="empty">
                                    No documents recorded.
                                </td>
                            </tr>
                        </tbody>
                    @endforelse
                </table>
            </div>

            {{-- Individual document review modals --}}
            @foreach ($vendor->documents as $d)
                @php
                    $verificationErrorBag = 'verification-' . $d->document_id;
                    $hasVerificationOldInput =
                        (string) old('verification_document_id') === (string) $d->document_id;
                    $verificationStatus = $hasVerificationOldInput
                        ? old('verification_status', $d->verification_status)
                        : $d->verification_status;
                    $verificationRemarks = $hasVerificationOldInput
                        ? old('verification_remarks', $d->verification_remarks)
                        : $d->verification_remarks;
                @endphp

                <dialog id="reviewDocumentModal{{ $d->document_id }}" class="document-modal review-document-modal">
                    <div class="document-modal-content">
                        <div class="document-modal-header">
                            <div>
                                <h3>Review {{ $d->document_type }}</h3>
                                <p class="muted tiny">Review the uploaded file and update its verification status.</p>
                            </div>

                            <button
                                type="button"
                                class="document-modal-close close-review-modal"
                                aria-label="Close modal"
                            >&times;</button>
                        </div>

                        <div class="review-document-details">
                            <div class="kv">
                                <span>Quantity submitted</span>
                                <b>{{ $d->quantity_submitted }} / {{ $d->quantity_required }}</b>
                            </div>
                            <div class="kv">
                                <span>Record status</span>
                                <b>{{ $d->document_status }}</b>
                            </div>
                            <div class="kv">
                                <span>Verification status</span>
                                <b>{{ $d->verification_status }}</b>
                            </div>

                            <div class="field">
                                <label>Uploaded file</label>
                                @if ($d->file_path)
                                    <a class="document-view-link"
                                        href="{{ route('admin.documents.file', $d) }}"
                                        target="_blank"
                                        rel="noopener">
                                        View uploaded document
                                    </a>
                                    <p class="hint">{{ $d->original_filename }}</p>
                                @else
                                    <span class="muted tiny">No file uploaded.</span>
                                @endif
                            </div>
                        </div>

                        <form method="POST"
                            action="{{ route('admin.documents.verification', $d) }}"
                            class="document-verification-form">
                            @csrf
                            @method('PATCH')

                            <input
                                type="hidden"
                                name="verification_document_id"
                                value="{{ $d->document_id }}"
                            >

                            <div class="field">
                                <label>
                                    Verification remarks
                                    <span class="hint">(required when rejecting)</span>
                                </label>

                                @if ($d->verification_status === 'Rejected' && $d->verification_remarks)
                                    <p class="rejection-reason">
                                        {{ $d->verification_remarks }}
                                    </p>
                                @endif

                                <textarea
                                    name="verification_remarks"
                                    rows="3"
                                    placeholder="Required when rejecting a document..."
                                    @if ($verificationStatus === 'Rejected') required @endif
                                >{{ $verificationRemarks }}</textarea>

                                @error('verification_remarks', $verificationErrorBag)
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="field">
                                <label for="verification_status_{{ $d->document_id }}">Verification decision</label>
                                <select
                                    id="verification_status_{{ $d->document_id }}"
                                    name="verification_status"
                                    required
                                    onchange="this.form.elements['verification_remarks'].required = this.value === 'Rejected'"
                                >
                                    <option value="Verified" @selected($verificationStatus === 'Verified')>
                                        Verified
                                    </option>
                                    <option value="Rejected" @selected($verificationStatus === 'Rejected')>
                                        Rejected
                                    </option>
                                </select>

                                @error('verification_status', $verificationErrorBag)
                                    <p class="field-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="document-modal-actions">
                                <button type="button" class="btn btn-outline close-review-modal">
                                    Cancel
                                </button>
                                <button class="btn btn-primary" type="submit">
                                    Update verification
                                </button>
                            </div>
                        </form>
                    </div>
                </dialog>

                @if ($hasVerificationOldInput)
                    <script>
                        document.addEventListener('DOMContentLoaded', function () {
                            const reviewModal = document.getElementById('reviewDocumentModal{{ $d->document_id }}');
                            if (reviewModal && !reviewModal.open) {
                                reviewModal.showModal();
                            }
                        });
                    </script>
                @endif
            @endforeach
        </section>
    </div>

    {{-- Upload document modal --}}
    <dialog id="documentUploadModal" class="document-modal">
        <div class="document-modal-content">
            <div class="document-modal-header">
                <div>
                    <h3>Upload vendor document</h3>
                    <p class="muted tiny">
                        Select a document that has not yet been submitted.
                    </p>
                </div>

                <button
                    type="button"
                    class="document-modal-close"
                    id="closeDocumentModal"
                    aria-label="Close modal"
                >&times;</button>
            </div>

            <form
                method="POST"
                action="{{ route('admin.vendors.documents.store', $vendor) }}"
                enctype="multipart/form-data"
                id="documentUploadForm"
            >
                @csrf

                <div class="field">
                    <label for="document_type">Document type <span class="req">*</span></label>

                    <select id="document_type" name="document_type" required>
                        <option value="">Select document type</option>

                        @foreach ($availableDocumentTypes as $documentType)
                            <option
                                value="{{ $documentType }}"
                                @selected(old('document_type') === $documentType)
                            >
                                {{ $documentType }}
                            </option>
                        @endforeach
                    </select>

                    @error('document_type')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="row-2 field">
                    <div>
                        <label for="quantity_required">Required quantity <span class="req">*</span></label>
                        <input
                            id="quantity_required"
                            name="quantity_required"
                            type="number"
                            min="1"
                            max="99"
                            value="{{ old('quantity_required', 1) }}"
                            required
                        >

                        @error('quantity_required')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="quantity_submitted">Submitted quantity <span class="req">*</span></label>
                        <input
                            id="quantity_submitted"
                            name="quantity_submitted"
                            type="number"
                            min="0"
                            max="99"
                            value="{{ old('quantity_submitted', 1) }}"
                            required
                        >

                        @error('quantity_submitted')
                            <p class="field-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="field">
                    <label for="submission_date">Date received</label>
                    <input
                        id="submission_date"
                        name="submission_date"
                        type="date"
                        value="{{ old('submission_date', now()->toDateString()) }}"
                    >

                    @error('submission_date')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="document_file">Document file <span class="req">*</span></label>
                    <input
                        id="document_file"
                        name="document_file"
                        type="file"
                        accept=".jpg,.jpeg,.png,.pdf"
                        required
                    >

                    <p class="hint">
                        Accepted formats: JPG, JPEG, PNG, and PDF. Maximum file size: 5 MB.
                    </p>

                    @error('document_file')
                        <p class="field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="document-modal-actions">
                    <button type="button" class="btn btn-outline" id="cancelDocumentModal">
                        Cancel
                    </button>

                    <button class="btn btn-primary" type="submit">
                        @include('partials.icon', ['name' => 'plus'])
                        Submit document
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <style>
        .document-panel-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 14px;
            margin-bottom: 18px;
        }

        .document-panel-heading h3 {
            margin-bottom: 5px;
        }

        .document-panel-heading .muted {
            margin-bottom: 0;
        }

        .document-complete-message {
            padding: 10px 12px;
            margin: 0 0 14px;
            border-radius: 8px;
            background: #f1f5ed;
        }

        .document-protected-label {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            color: #28734b;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .document-modal {
            width: min(560px, calc(100% - 32px));
            max-width: 560px;
            max-height: 90vh;
            padding: 0;
            border: 0;
            border-radius: 14px;
            color: inherit;
            background: #fffef8;
            box-shadow: 0 22px 70px rgba(0, 0, 0, .25);
        }

        .document-modal::backdrop {
            background: rgba(13, 30, 23, .58);
            backdrop-filter: blur(2px);
        }

        .document-modal-content {
            padding: 24px;
            overflow-y: auto;
            max-height: 90vh;
        }

        .document-modal-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            padding-bottom: 18px;
            margin-bottom: 18px;
            border-bottom: 1px solid #e7e5d9;
        }

        .document-modal-header h3 {
            margin: 0 0 5px;
        }

        .document-modal-header p {
            margin: 0;
        }

        .document-modal-close {
            width: 34px;
            height: 34px;
            flex: 0 0 34px;
            border: 0;
            border-radius: 8px;
            background: #f0efe6;
            color: #244536;
            font-size: 24px;
            line-height: 1;
            cursor: pointer;
        }

        .document-modal-close:hover {
            background: #e5e3d8;
        }

        .review-document-details {
            padding: 14px;
            margin-bottom: 18px;
            border: 1px solid #e7e5d9;
            border-radius: 10px;
            background: #faf9f2;
        }

        .review-document-details .kv {
            margin-bottom: 10px;
        }

        .review-document-details .field {
            margin-top: 14px;
            margin-bottom: 0;
        }

        .review-document-modal .document-verification-form {
            margin-top: 16px;
        }

        .review-document-modal .document-modal-actions {
            justify-content: flex-end;
        }

        .document-modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 22px;
            padding-top: 16px;
            border-top: 1px solid #e7e5d9;
        }

        .document-modal form .field:last-of-type {
            margin-bottom: 0;
        }

        @media (max-width: 640px) {
            .document-panel-heading {
                flex-direction: column;
            }

            .document-modal-content {
                padding: 18px;
            }

            .document-modal-actions {
                flex-direction: column-reverse;
            }

            .document-modal-actions .btn {
                width: 100%;
                justify-content: center;
            }
        }
    </style>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const modal = document.getElementById('documentUploadModal');
            const openButton = document.getElementById('openDocumentModal');
            const closeButton = document.getElementById('closeDocumentModal');
            const cancelButton = document.getElementById('cancelDocumentModal');

            const resubmitButtons = document.querySelectorAll('.open-resubmit-modal');
            const documentTypeSelect = document.getElementById('document_type');

            resubmitButtons.forEach(function (button) {
                button.addEventListener('click', function () {
                    const documentType = this.dataset.resubmitType;

                    documentTypeSelect.value = documentType;
                    openModal();
                });
            });

            document.querySelectorAll('.open-review-modal').forEach(function (button) {
                button.addEventListener('click', function () {
                    const reviewModal = document.getElementById(button.dataset.reviewModal);
                    if (reviewModal && !reviewModal.open) {
                        reviewModal.showModal();
                    }
                });
            });

            document.querySelectorAll('.review-document-modal').forEach(function (reviewModal) {
                reviewModal.querySelectorAll('.close-review-modal').forEach(function (button) {
                    button.addEventListener('click', function () {
                        reviewModal.close();
                    });
                });

                reviewModal.addEventListener('click', function (event) {
                    if (event.target === reviewModal) {
                        reviewModal.close();
                    }
                });
            });

            if (!modal) {
                return;
            }

            function openModal() {
                if (!modal.open) {
                    modal.showModal();
                }
            }

            function closeModal() {
                if (modal.open) {
                    modal.close();
                }
            }

            if (openButton) {
                openButton.addEventListener('click', openModal);
            }

            if (closeButton) {
                closeButton.addEventListener('click', closeModal);
            }

            if (cancelButton) {
                cancelButton.addEventListener('click', closeModal);
            }

            modal.addEventListener('click', function (event) {
                if (event.target === modal) {
                    closeModal();
                }
            });

            // Reopen the modal automatically if upload validation fails.
            @if ($hasDocumentUploadErrors)
                openModal();
            @endif
        });
    </script>
@endif

@endsection
