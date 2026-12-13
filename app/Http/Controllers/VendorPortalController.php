<?php

namespace App\Http\Controllers;

use App\Models\ReservationRequest;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Support\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class VendorPortalController extends Controller
{
    public function welcome()
    {
        return view('vendor.welcome');
    }

    public function dashboard(Request $request)
    {
        $vendor = Vendor::with(['account', 'documents', 'staff'])
            ->findOrFail(
                $request->session()->get('vendor_id')
            );

        AuditLogger::record(
            $request,
            'portal_accessed',
            'Vendor Portal',
            'Vendor accessed the portal dashboard.',
            $vendor->vendor_id
        );

        $today = now()->toDateString();

        $reservations = $vendor->reservations()
            ->where('reservation_status', 'Confirmed')
            ->where(function ($query) use ($today) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $today);
            })
            ->with([
                'stalls',
                'payments',
                'installmentSchedule.items',
            ])
            ->orderBy('start_date')
            ->get();

        $installmentItems = $reservations
            ->flatMap(fn ($reservation) => $reservation->installmentSchedule?->items ?? collect());
        $installmentItems->each(fn ($item) => $item->refreshStatus());
        $installmentCounts = $installmentItems->countBy('installment_status');
        $installmentSummary = [
            'outstanding' => $installmentItems->sum(
                fn ($item): float => $item->outstanding_balance
            ),
            'overdue' => $installmentCounts->get('Overdue', 0),
            'due' => $installmentCounts->get('Due', 0),
            'partially_paid' => $installmentCounts->get('Partially Paid', 0),
            'upcoming' => $installmentCounts->get('Upcoming', 0),
        ];

        $currentReservations = $reservations
            ->filter(fn ($reservation): bool => $reservation->start_date
                && $reservation->start_date->toDateString() <= $today)
            ->values();
        $upcomingReservations = $reservations
            ->filter(fn ($reservation): bool => $reservation->start_date
                && $reservation->start_date->toDateString() > $today)
            ->values();

        $requiredDocuments = $this->requiredDocumentsFor($vendor);
        $documentOverview = [
            'total' => $requiredDocuments->count(),
            'verified' => 0,
            'pending' => 0,
            'rejected' => 0,
            'missing' => 0,
            'missing_types' => [],
        ];

        foreach ($requiredDocuments as $item) {
            $document = $item['document'];

            if ($document && $document->verification_status === 'Rejected') {
                $documentOverview['rejected']++;
            } elseif (
                ! $document
                || ! $document->hasValidStoredFile()
            ) {
                $documentOverview['missing']++;
                $documentOverview['missing_types'][] = $item['type'];
            } elseif ($document->verification_status === 'Verified') {
                $documentOverview['verified']++;
            } else {
                $documentOverview['pending']++;
            }
        }

        $reservationRequestCounts = [];

        foreach (ReservationRequest::STATUSES as $status) {
            $reservationRequestCounts[$status] = $vendor->reservationRequests()
                ->where('request_source', ReservationRequest::SOURCE_VENDOR)
                ->where('request_status', $status)
                ->count();
        }

        return view('vendor.dashboard', compact(
            'vendor',
            'currentReservations',
            'upcomingReservations',
            'installmentSummary',
            'documentOverview',
            'reservationRequestCounts'
        ));
    }

    public function account(Request $request): View
    {
        $vendor = Vendor::with('account')->findOrFail(
            $request->session()->get('vendor_id')
        );

        return view('vendor.account', compact('vendor'));
    }

    public function documents(Request $request): View
    {
        $vendor = Vendor::with('documents')->findOrFail(
            $request->session()->get('vendor_id')
        );

        $requiredDocuments = $this->requiredDocumentsFor($vendor);
        $requiredDocumentCount = $requiredDocuments->count();
        $verifiedDocumentCount = $requiredDocuments->filter(
            fn (array $item): bool => $item['document']?->verification_status === 'Verified'
                && $item['document']->hasValidStoredFile()
        )->count();

        return view('vendor.documents', compact(
            'vendor',
            'requiredDocuments',
            'requiredDocumentCount',
            'verifiedDocumentCount'
        ));
    }

    public function payments(Request $request): View
    {
        $vendor = Vendor::query()->findOrFail(
            $request->session()->get('vendor_id')
        );

        $reservations = $vendor->reservations()
            ->with([
                'stalls',
                'payments',
                'installmentSchedule.items',
                'additionalRentalCharges.stall',
                'additionalRentalCharges.payments.admin',
                'contractRequirements.vendorDocument',
            ])
            ->orderByDesc('start_date')
            ->orderByDesc('reservation_id')
            ->paginate(10);

        $reservations->getCollection()->each(
            fn ($reservation) => $reservation->installmentSchedule?->items
                ->each(fn ($item) => $item->refreshStatus())
        );

        return view('vendor.payments.index', compact(
            'vendor',
            'reservations'
        ));
    }

    public function viewDocument(
        Request $request,
        VendorDocument $document
    ) {
        $vendorId = $request->session()->get('vendor_id');

        // Make sure the document belongs to the logged-in vendor.
        if ((int) $document->vendor_id !== (int) $vendorId) {
            abort(404);
        }

        // Make sure the uploaded file exists.
        if (
            ! $document->file_path ||
            ! Storage::disk('local')->exists($document->file_path)
        ) {
            abort(404, 'Document file not found.');
        }

        $filePath = Storage::disk('local')
            ->path($document->file_path);

        $mimeType = Storage::disk('local')
            ->mimeType($document->file_path);

        AuditLogger::record(
            $request,
            'document_accessed',
            'Vendor Portal',
            'Vendor accessed an uploaded document.',
            $document->document_id
        );

        return response()->file($filePath, [
            'Content-Type' => $mimeType,
        ]);
    }

    public function logout(Request $request)
    {
        AuditLogger::record(
            $request,
            'logout',
            'Vendor Portal',
            'Vendor signed out.'
        );

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('welcome');
    }

    private function requiredDocumentsFor(Vendor $vendor): Collection
    {
        return collect(config('vendor_documents.required', []))
            ->map(function (string $documentType) use ($vendor): array {
                $latest = $vendor->documents
                    ->where('document_type', $documentType)
                    ->sortByDesc('document_id')
                    ->first();

                return [
                    'type' => $documentType,
                    'document' => $latest,
                ];
            })
            ->values();
    }
}
