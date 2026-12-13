@extends('layouts.vendor')

@section('title', 'Documents')
@section('heading', 'Documents')

@section('content')
    @php
        $uploadableDocumentTypes = collect($requiredDocuments)
            ->filter(fn (array $item): bool => ! $item['document']
                || $item['document']->verification_status === 'Rejected')
            ->pluck('type')
            ->values();
        $submittedDocuments = collect($requiredDocuments)
            ->filter(fn (array $item): bool => $item['document'] !== null)
            ->values();
    @endphp

    <div class="vendor-page-intro">
        <p>
            Required vendor documents are shared across your reservations. Submit each required type here;
            if a document is rejected, resubmit it here. Accepted documents support reservation-request eligibility,
            while each reservation keeps its own physical receipt and office verification.
        </p>
    </div>

    @if (session('success'))
        <div class="vendor-alert vendor-alert-success" role="status">{{ session('success') }}</div>
    @endif

    @if (session('error'))
        <div class="vendor-alert vendor-alert-error" role="alert">{{ session('error') }}</div>
    @endif

    @if ($errors->any())
        <div class="vendor-alert vendor-alert-error" role="alert" tabindex="-1">
            <strong>We could not submit that document.</strong>
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($vendor->status === 'Pending')
        <div class="vendor-alert vendor-alert-info" role="status">
            Submit each required document here. A Market Administrator must verify them before your account can become Active.
        </div>
    @endif

    <section class="vendor-document-progress" aria-labelledby="vendor-document-progress-heading">
        <div class="vendor-document-progress-summary">
            <div>
                <h2 id="vendor-document-progress-heading">Document progress</h2>
                <p>
                    <strong>{{ $verifiedDocumentCount }} of {{ $requiredDocumentCount }}</strong>
                    required documents verified
                </p>
            </div>
            <span class="vendor-document-progress-count" aria-hidden="true">
                {{ $verifiedDocumentCount }}/{{ $requiredDocumentCount }}
            </span>
        </div>
        <div
            class="vendor-document-progress-track"
            role="progressbar"
            aria-label="Required documents verified"
            aria-valuemin="0"
            aria-valuemax="{{ $requiredDocumentCount }}"
            aria-valuenow="{{ $verifiedDocumentCount }}"
            aria-valuetext="{{ $verifiedDocumentCount }} of {{ $requiredDocumentCount }} verified"
        >
            <span style="width: {{ $requiredDocumentCount > 0 ? round($verifiedDocumentCount / $requiredDocumentCount * 100) : 0 }}%"></span>
        </div>
        <p class="vendor-document-progress-guidance">
            {{ $requiredDocumentCount }} documents are required. Verified documents cannot be replaced.
        </p>
    </section>

    <section class="vendor-documents-section" aria-labelledby="submitted-documents-heading">
        <header class="vendor-documents-section-header">
            <div>
                <h2 id="submitted-documents-heading">Submitted Documents</h2>
                <p>Review each submission and its latest verification status.</p>
            </div>
            <button
                type="button"
                class="vendor-primary-button"
                data-open-document-upload
                @disabled($uploadableDocumentTypes->isEmpty())
            >
                Upload Document
            </button>
        </header>

        @if ($uploadableDocumentTypes->isEmpty())
            <p class="vendor-documents-note">
                There are no documents available to upload or resubmit right now.
            </p>
        @endif

        @if ($submittedDocuments->isEmpty())
            <div class="vendor-documents-empty-state">
                <span class="vendor-documents-empty-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" focusable="false">
                        <path d="M7 3.75h7l4 4v12.5H7a2 2 0 0 1-2-2v-12.5a2 2 0 0 1 2-2Z" />
                        <path d="M14 3.75v4h4M8.5 12h7M8.5 15.5h7" />
                    </svg>
                </span>
                <h3>No documents submitted yet</h3>
                <p>Your uploaded documents will appear here. Start by submitting your first required document.</p>
            </div>
        @else
            <div class="vendor-documents-table-wrap" role="region" aria-label="Required document submissions" tabindex="0">
                <table class="vendor-documents-table">
                    <thead>
                        <tr>
                            <th scope="col">Document</th>
                            <th scope="col">Submission Date</th>
                            <th scope="col">Record Status</th>
                            <th scope="col">Verification Status</th>
                            <th scope="col">File</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($submittedDocuments as $item)
                            @php
                                $document = $item['document'];
                                $hasValidStoredFile = $document->hasValidStoredFile();
                                $verificationStatus = match ($document->verification_status) {
                                    'Pending' => 'Pending Verification',
                                    'Verified' => 'Verified',
                                    'Rejected' => 'Rejected',
                                    default => $document->verification_status,
                                };
                                $verificationStatusClass = match ($verificationStatus) {
                                    'Pending Verification' => 'vendor-document-status--pending',
                                    'Verified' => 'vendor-document-status--verified',
                                    'Rejected' => 'vendor-document-status--rejected',
                                    default => 'vendor-document-status--neutral',
                                };
                            @endphp
                            <tr>
                                <th scope="row">
                                    <span class="vendor-document-name">{{ $item['type'] }}</span>
                                    @if ($document->verification_status === 'Rejected' && $document->verification_remarks)
                                        <span class="vendor-document-rejection-note">
                                            Administrator feedback: {{ $document->verification_remarks }}
                                        </span>
                                    @endif
                                    @if ($document->verification_status === 'Verified' && ! $hasValidStoredFile)
                                        <span class="vendor-document-rejection-note">
                                            The verified file is unavailable. Contact the Market Administrator.
                                        </span>
                                    @endif
                                </th>
                                <td>{{ $document->submission_date?->format('d M Y') ?? '—' }}</td>
                                <td>
                                    <span class="vendor-document-record-status is-submitted">Submitted</span>
                                </td>
                                <td>
                                    <span class="vendor-document-status {{ $verificationStatusClass }}">
                                        {{ $verificationStatus }}
                                    </span>
                                </td>
                                <td>
                                    @if ($hasValidStoredFile)
                                        <a
                                            class="vendor-document-file-link"
                                            href="{{ route('vendor.documents.file', $document) }}"
                                            target="_blank"
                                            rel="noopener"
                                        >
                                            View file
                                        </a>
                                        @if ($document->original_filename)
                                            <span class="vendor-document-filename">{{ $document->original_filename }}</span>
                                        @endif
                                    @else
                                        <span class="vendor-documents-muted">File unavailable</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($document->verification_status === 'Rejected')
                                        <button
                                            type="button"
                                            class="vendor-document-action"
                                            data-open-document-upload
                                            data-document-type="{{ $item['type'] }}"
                                            aria-label="Resubmit {{ $item['type'] }}"
                                        >
                                            Resubmit
                                        </button>
                                    @elseif ($document->verification_status === 'Pending')
                                        <span class="vendor-documents-muted">Awaiting review</span>
                                    @elseif ($document->verification_status === 'Verified')
                                        <span class="vendor-documents-muted">Complete</span>
                                    @else
                                        <span class="vendor-documents-muted">No action available</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <dialog
        id="vendor-document-upload-modal"
        class="vendor-document-modal"
        aria-labelledby="vendor-document-upload-title"
        data-open-on-load="{{ $errors->has('document_type') || $errors->has('document_file') ? 'true' : 'false' }}"
    >
        <div class="vendor-document-modal-panel">
            <header class="vendor-document-modal-header">
                <div>
                    <h2 id="vendor-document-upload-title">Upload Document</h2>
                    <p>Select the required document and choose a clear, readable file.</p>
                </div>
                <button type="button" class="vendor-document-modal-close" data-close-document-upload aria-label="Close upload dialog">
                    <span aria-hidden="true">&times;</span>
                </button>
            </header>

            <form
                id="vendor-document-upload-form"
                method="POST"
                action="{{ route('vendor.documents.store') }}"
                enctype="multipart/form-data"
                novalidate
            >
                @csrf

                <div class="vendor-document-form-field">
                    <label for="vendor-document-type">Document Type <span aria-hidden="true">*</span></label>
                    <select
                        id="vendor-document-type"
                        name="document_type"
                        required
                        aria-describedby="vendor-document-type-error"
                        @if ($errors->has('document_type')) aria-invalid="true" @endif
                    >
                        <option value="">Select a required document</option>
                        @foreach ($requiredDocuments as $item)
                            <option
                                value="{{ $item['type'] }}"
                                @disabled($item['document'] && $item['document']->verification_status !== 'Rejected')
                                @selected(old('document_type') === $item['type'])
                            >
                                {{ $item['type'] }}
                            </option>
                        @endforeach
                    </select>
                    <p id="vendor-document-type-error" class="vendor-document-field-error" role="alert">
                        @error('document_type') {{ $message }} @enderror
                    </p>
                </div>

                <div class="vendor-document-form-field">
                    <span class="vendor-document-field-label">Document file <span aria-hidden="true">*</span></span>
                    <div class="vendor-document-dropzone" data-document-dropzone>
                        <input
                            id="vendor-document-file"
                            class="vendor-document-file-input"
                            name="document_file"
                            type="file"
                            accept=".jpg,.jpeg,.png,.pdf"
                            required
                            aria-describedby="vendor-document-file-help vendor-document-file-name vendor-document-file-error"
                            @if ($errors->has('document_file')) aria-invalid="true" @endif
                        >
                        <label for="vendor-document-file">
                            <strong>Drop a file here or browse</strong>
                            <span>JPG, JPEG, PNG, or PDF · maximum 5 MB</span>
                        </label>
                    </div>
                    <p id="vendor-document-file-help" class="vendor-document-upload-help">
                        Upload a clear image or PDF. The file is stored securely and only your authorized market staff can review it.
                    </p>
                    <p id="vendor-document-file-name" class="vendor-document-file-name" role="status" aria-live="polite">
                        No file selected.
                    </p>
                    <p id="vendor-document-file-error" class="vendor-document-field-error" role="alert">
                        @error('document_file') {{ $message }} @enderror
                    </p>
                </div>

                <footer class="vendor-document-modal-actions">
                    <button type="button" class="vendor-document-cancel" data-close-document-upload>Cancel</button>
                    <button type="submit" class="vendor-primary-button" data-document-submit>
                        Submit Document
                    </button>
                </footer>
            </form>
        </div>
    </dialog>

    <script>
        (() => {
            const modal = document.getElementById('vendor-document-upload-modal');
            const form = document.getElementById('vendor-document-upload-form');
            const documentType = document.getElementById('vendor-document-type');
            const fileInput = document.getElementById('vendor-document-file');
            const dropzone = document.querySelector('[data-document-dropzone]');
            const fileName = document.getElementById('vendor-document-file-name');
            const fileError = document.getElementById('vendor-document-file-error');
            const typeError = document.getElementById('vendor-document-type-error');
            const submitButton = document.querySelector('[data-document-submit]');
            const maximumFileSize = 5 * 1024 * 1024;
            const allowedExtensions = new Set(['jpg', 'jpeg', 'png', 'pdf']);
            let lastTrigger = null;

            if (!modal || !form || !documentType || !fileInput || !dropzone || !submitButton) {
                return;
            }

            const formatFileSize = (bytes) => bytes < 1024 * 1024
                ? `${Math.max(1, Math.round(bytes / 1024))} KB`
                : `${(bytes / (1024 * 1024)).toFixed(2)} MB`;

            const clearFileError = () => {
                fileError.textContent = '';
                fileInput.removeAttribute('aria-invalid');
                fileInput.setCustomValidity('');
            };

            const validateFile = () => {
                const file = fileInput.files[0];
                clearFileError();

                if (!file) {
                    fileName.textContent = 'No file selected.';
                    fileError.textContent = 'Choose a JPG, JPEG, PNG, or PDF file.';
                    fileInput.setAttribute('aria-invalid', 'true');
                    fileInput.setCustomValidity(fileError.textContent);
                    return false;
                }

                const extension = file.name.split('.').pop().toLowerCase();
                const errors = [];

                if (!allowedExtensions.has(extension)) {
                    errors.push('Choose a JPG, JPEG, PNG, or PDF file.');
                }
                if (file.size > maximumFileSize) {
                    errors.push('The selected file exceeds the 5 MB limit.');
                }

                if (errors.length > 0) {
                    fileError.textContent = errors.join(' ');
                    fileInput.setAttribute('aria-invalid', 'true');
                    fileInput.setCustomValidity(fileError.textContent);
                    fileName.textContent = `${file.name} (${formatFileSize(file.size)})`;
                    return false;
                }

                fileName.textContent = `${file.name} (${formatFileSize(file.size)})`;
                return true;
            };

            const resetForm = () => {
                form.reset();
                typeError.textContent = '';
                documentType.removeAttribute('aria-invalid');
                clearFileError();
                fileName.textContent = 'No file selected.';
                dropzone.classList.remove('is-dragging');
                submitButton.disabled = false;
                submitButton.textContent = 'Submit Document';
                form.removeAttribute('aria-busy');
            };

            const openModal = (trigger) => {
                lastTrigger = trigger;
                resetForm();

                if (trigger.dataset.documentType) {
                    documentType.value = trigger.dataset.documentType;
                }

                if (!modal.open) {
                    modal.showModal();
                }
                documentType.focus();
            };

            document.querySelectorAll('[data-open-document-upload]').forEach((trigger) => {
                trigger.addEventListener('click', () => openModal(trigger));
            });

            document.querySelectorAll('[data-close-document-upload]').forEach((button) => {
                button.addEventListener('click', () => modal.close());
            });

            modal.addEventListener('click', (event) => {
                if (event.target === modal) {
                    modal.close();
                }
            });

            modal.addEventListener('close', () => {
                resetForm();
                lastTrigger?.focus();
            });

            documentType.addEventListener('change', () => {
                typeError.textContent = '';
                documentType.removeAttribute('aria-invalid');
            });

            fileInput.addEventListener('change', validateFile);

            dropzone.addEventListener('dragover', (event) => {
                event.preventDefault();
                dropzone.classList.add('is-dragging');
            });

            dropzone.addEventListener('dragleave', (event) => {
                if (!dropzone.contains(event.relatedTarget)) {
                    dropzone.classList.remove('is-dragging');
                }
            });

            dropzone.addEventListener('drop', (event) => {
                event.preventDefault();
                dropzone.classList.remove('is-dragging');

                const droppedFile = event.dataTransfer?.files[0];
                if (!droppedFile || typeof DataTransfer === 'undefined') {
                    return;
                }

                const transfer = new DataTransfer();
                transfer.items.add(droppedFile);
                fileInput.files = transfer.files;
                fileInput.dispatchEvent(new Event('change', { bubbles: true }));
            });

            form.addEventListener('submit', (event) => {
                let isValid = true;

                if (!documentType.value) {
                    typeError.textContent = 'Select a required document.';
                    documentType.setAttribute('aria-invalid', 'true');
                    isValid = false;
                }

                if (!validateFile()) {
                    isValid = false;
                }

                if (!isValid) {
                    event.preventDefault();
                    (documentType.getAttribute('aria-invalid') ? documentType : fileInput).focus();
                    return;
                }

                form.setAttribute('aria-busy', 'true');
                submitButton.disabled = true;
                submitButton.textContent = 'Submitting…';
            });

            if (modal.dataset.openOnLoad === 'true') {
                modal.showModal();
                documentType.focus();
            }
        })();
    </script>
@endsection
