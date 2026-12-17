<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\Stall;
use App\Models\Vendor;
use App\Services\AdminReportQueryService;
use App\Services\AdminReservationContractsReportService;
use App\Services\AdminVendorDocumentsReportService;
use App\Services\AdminPaymentsDelinquencyReportService;
use App\Services\AdminOperationsOversightReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const PERIODS = [
        'daily',
        'weekly',
        'monthly',
        'quarterly',
        'yearly',
        'custom',
    ];

    public function index(
        Request $request,
        AdminReportQueryService $reports,
        AdminVendorDocumentsReportService $vendorReports,
        AdminReservationContractsReportService $reservationReports,
        AdminPaymentsDelinquencyReportService $paymentReports,
        AdminOperationsOversightReportService $operationsReports
    ): View {
        abort_unless(
            $request->attributes->get('administrator') instanceof Administrator,
            403
        );

        $category = $request->query('category', 'overview');
        abort_unless(
            in_array(
                $category,
                [
                    'overview',
                    'markets-stalls',
                    'vendors-documents',
                    'reservations-contracts',
                    'payments-delinquency',
                    'operations-oversight',
                ],
                true
            ),
            404
        );

        if ($category === 'markets-stalls') {
            return $this->marketsStalls($request, $reports);
        }

        if ($category === 'vendors-documents') {
            return $this->vendorsDocuments($request, $reports, $vendorReports);
        }

        if ($category === 'reservations-contracts') {
            return $this->reservationsContracts($request, $reports, $reservationReports);
        }

        if ($category === 'payments-delinquency') {
            return $this->paymentsDelinquency($request, $reports, $paymentReports);
        }

        if ($category === 'operations-oversight') {
            return $this->operationsOversight($request, $reports, $operationsReports);
        }

        $request->merge([
            'period' => $request->query('period', 'monthly'),
        ]);

        $filters = $request->validate([
            'period' => ['required', Rule::in(self::PERIODS)],
            'date' => ['exclude_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_from' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
            ],
            'date_to' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Reservation::STATUSES)],
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendor', 'vendor_id')],
            'sort' => [
                'nullable',
                Rule::in(['reservation_date', 'reservation_id', 'reservation_status']),
            ],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $range = $reports->dateRange(
            $filters['period'],
            $filters['date'] ?? null,
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );
        $metrics = $reports->overview($range['from'], $range['to']);

        $reservations = $reports->reservationQuery(
            $range['from'],
            $range['to'],
            $filters
        )
            ->paginate(25, ['*'], 'reservation_page')
            ->withQueryString();

        $vendorQuery = Vendor::query()
            ->select([
                'vendor_id',
                'first_name',
                'last_name',
                'business_name',
                'status',
            ])
            ->with([
                'currentReservation:reservation_id,vendor_id,reservation_status',
                'currentReservation.stalls:stall_id,stall_number',
            ])
            ->when(filled($filters['search'] ?? null), function (Builder $query) use ($filters): void {
                $search = '%'.trim((string) $filters['search']).'%';
                $query->where(function (Builder $vendorQuery) use ($search): void {
                    $vendorQuery
                        ->where('first_name', 'like', $search)
                        ->orWhere('last_name', 'like', $search)
                        ->orWhere('business_name', 'like', $search);
                });
            })
            ->orderByDesc('vendor_id');

        $vendors = $vendorQuery
            ->paginate(15, ['*'], 'vendor_page')
            ->withQueryString();

        $vendorOptions = Vendor::query()
            ->select(['vendor_id', 'first_name', 'last_name'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $selectedVendor = $vendorOptions->first(
            fn (Vendor $vendor): bool => (int) $vendor->vendor_id
                === (int) ($filters['vendor_id'] ?? 0)
        );

        $hasSecondaryFilters = filled($filters['status'] ?? null)
            || filled($filters['vendor_id'] ?? null)
            || ($filters['sort'] ?? 'reservation_date') !== 'reservation_date'
            || ($filters['direction'] ?? 'asc') !== 'asc';

        return view('admin.reports.index', [
            'period' => $filters['period'],
            'date' => $range['date'],
            'dateFrom' => $range['from']->toDateString(),
            'dateTo' => $range['to']->toDateString(),
            'rangeLabel' => $range['label'],
            'timezone' => config('app.timezone'),
            'filters' => $filters,
            'metrics' => $metrics,
            'assignedStalls' => $metrics['assigned_stalls'],
            'reservations' => $reservations,
            'vendors' => $vendors,
            'vendorOptions' => $vendorOptions,
            'selectedVendor' => $selectedVendor,
            'hasFilters' => $request->query->count() > 0,
            'hasSecondaryFilters' => $hasSecondaryFilters,
            'selectedStatus' => $filters['status'] ?? null,
            'sort' => $filters['sort'] ?? 'reservation_date',
            'direction' => $filters['direction'] ?? 'asc',
            'selectedVendorId' => $filters['vendor_id'] ?? null,
            'search' => $filters['search'] ?? '',
        ]);
    }

    public function exportMarketsStalls(
        Request $request,
        AdminReportQueryService $reports
    ): StreamedResponse {
        abort_unless(
            $request->attributes->get('administrator') instanceof Administrator,
            403
        );

        [$filters, $range, $summary] = $this->validatedMarketFilters(
            $request,
            $reports
        );
        $filters = $this->marketFilterDefaults($filters);
        $today = now(config('app.timezone'))->toDateString();
        $query = $reports
            ->marketStallDirectoryQuery($filters, $today)
            ->reorder('stall.stall_id');
        $activity = $reports->marketActivity($range['from'], $range['to']);

        return response()->streamDownload(function () use (
            $query,
            $reports,
            $today,
            $filters,
            $range,
            $summary,
            $activity
        ): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }

            $writeRow = static function ($stream, array $cells): void {
                fputcsv($stream, array_map(
                    static function ($value): string {
                        $value = (string) ($value ?? '');

                        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
                            ? "'".$value
                            : $value;
                    },
                    $cells
                ), ',', '"', '');
            };

            $writeRow($output, ['Markets & Stalls report']);
            $writeRow($output, ['Reporting period', $range['label']]);
            $writeRow($output, ['Generated', now(config('app.timezone'))->toDateTimeString()]);
            $writeRow($output, ['Applied filters', $this->marketFilterDescription($filters)]);
            foreach ([
                'Total stalls' => $summary['metrics']['total_stalls'],
                'Active stalls' => $summary['metrics']['active_stalls'],
                'Archived stalls' => $summary['metrics']['archived_stalls'],
                'Occupied stalls' => $summary['metrics']['occupied_stalls'],
                'Available stalls' => $summary['metrics']['available_stalls'],
                'Occupancy rate' => $summary['metrics']['occupancy_rate'].'%',
                'Unique stall IDs archived' => $activity['archived'],
                'Unique stall IDs restored' => $activity['restored'],
                'Confirmed status events' => $activity['confirmed_status_updates'],
                'Cancelled status events' => $activity['cancelled_status_updates'],
                'Completed status events' => $activity['completed_status_updates'],
                'Unique newly reserved stalls' => 'Unavailable from recorded history',
                'Unique released / cancelled stalls' => 'Unavailable from recorded history',
            ] as $label => $value) {
                $writeRow($output, [$label, $value]);
            }

            $writeRow($output, []);
            $writeRow($output, [
                'Stall code',
                'Map ID',
                'Section',
                'Block',
                'Stall status',
                'Occupancy status',
                'Assigned vendor',
                'Responsible Market Staff',
                'Current reservation / contract status',
            ]);

            $query->chunkById(500, function ($stalls) use (
                $reports,
                $today,
                $output,
                $writeRow
            ): void {
                foreach ($stalls as $stall) {
                    $row = $reports->presentStall($stall, $today);
                    $writeRow($output, [
                        $row['stall_number'],
                        $row['map_id'],
                        $row['section'],
                        $row['block'],
                        $row['stall_status'],
                        $row['occupancy_status'],
                        implode('; ', $row['vendors']),
                        implode('; ', $row['responsible_staff']),
                        implode('; ', $row['reservation_statuses']),
                    ]);
                }
            }, 'stall.stall_id', 'stall_id');

            fclose($output);
        }, 'markets-and-stalls-report.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function exportVendorsDocuments(
        Request $request,
        AdminReportQueryService $reports,
        AdminVendorDocumentsReportService $vendorReports
    ): StreamedResponse {
        abort_unless(
            $request->attributes->get('administrator') instanceof Administrator,
            403
        );

        [$filters, $range, $summary] = $this->validatedVendorFilters(
            $request,
            $reports,
            $vendorReports
        );
        $filters = $this->vendorFilterDefaults($filters);
        $query = $vendorReports
            ->vendorDirectoryQuery($filters, $range['from'], $range['to'])
            ->reorder('vendor.vendor_id');

        return response()->streamDownload(function () use (
            $query,
            $vendorReports,
            $filters,
            $range,
            $summary
        ): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }

            $writeRow = static function ($stream, array $cells): void {
                fputcsv($stream, array_map(
                    static function ($value): string {
                        $value = (string) ($value ?? '');

                        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
                            ? "'".$value
                            : $value;
                    },
                    $cells
                ), ',', '"', '');
            };

            $metrics = $summary['metrics'];
            $writeRow($output, ['Vendors & Documents report']);
            $writeRow($output, ['Reporting period', $range['label']]);
            $writeRow($output, ['Generated', now(config('app.timezone'))->toDateTimeString()]);
            $writeRow($output, ['Applied filters', $this->vendorFilterDescription($filters)]);
            foreach ([
                'Total registered vendors' => $metrics['total_vendors'],
                'Vendor records created in period' => $metrics['new_vendors'],
                'Active vendor accounts' => $metrics['active_vendors'],
                'Pending vendor accounts' => $metrics['pending_vendors'],
                'Inactive vendor accounts' => $metrics['inactive_vendors'],
                'Rejected vendor status' => 'Not supported; registration requests can be rejected',
                'Documents submitted' => $metrics['documents_total'],
                'Pending document submissions' => $metrics['documents_pending'],
                'Verified document submissions' => $metrics['documents_verified'],
                'Rejected document submissions' => $metrics['documents_rejected'],
                'Vendors missing required documents' => $metrics['vendors_missing_required_documents'],
                'Documents with review activity' => $metrics['documents_reviewed'],
                'Review decision events' => $metrics['review_events'],
                'Average review time' => 'Unavailable from reliable stored timestamps',
            ] as $label => $value) {
                $writeRow($output, [$label, $value]);
            }

            foreach ([
                'Vendor account status' => $summary['vendor_statuses'],
                'Account activation status' => $summary['activation_statuses'],
                'Document verification status' => $summary['document_statuses'],
                'Document completeness status' => $summary['document_completion'],
            ] as $section => $rows) {
                $writeRow($output, []);
                $writeRow($output, [$section, 'Count', 'Percent']);
                foreach ($rows as $row) {
                    $writeRow($output, [
                        $row['label'],
                        $row['total'],
                        $row['percentage'].'%',
                    ]);
                }
            }

            foreach ([
                'Self-registration requests' => $summary['registration_requests']['self_registration'],
                'Market Staff registration requests' => $summary['registration_requests']['staff_submitted_registration'],
            ] as $section => $rows) {
                $writeRow($output, []);
                $writeRow($output, [$section, 'Count', 'Percent']);
                foreach ($rows as $row) {
                    $writeRow($output, [
                        $row['label'],
                        $row['total'],
                        $row['percentage'].'%',
                    ]);
                }
            }

            $writeRow($output, []);
            $writeRow($output, ['Document type', 'Verification status', 'Count', 'Percent by type']);
            foreach ($summary['document_types'] as $type) {
                foreach ($summary['documents_by_type'][$type] ?? [] as $row) {
                    $writeRow($output, [
                        $type,
                        $row['label'],
                        $row['total'],
                        $row['percentage'].'%',
                    ]);
                }
                $outcomes = $summary['review_outcomes_by_type'][$type] ?? [];
                $writeRow($output, [
                    $type.' review decision events',
                    'Verified',
                    $outcomes['approved'] ?? 0,
                    '',
                ]);
                $writeRow($output, [
                    $type.' review decision events',
                    'Rejected',
                    $outcomes['rejected'] ?? 0,
                    '',
                ]);
            }

            $writeRow($output, []);
            $writeRow($output, [
                'Registration and submission trend',
                'Vendor records created',
                'Self-registration requests',
                'Staff registration requests',
                'Document submissions',
            ]);
            foreach ($summary['trends']['rows'] as $row) {
                $writeRow($output, [
                    $row['period'],
                    $row['vendor_records_created'],
                    $row['self_registration_requests'],
                    $row['staff_registration_requests'],
                    $row['document_submissions'],
                ]);
            }

            $writeRow($output, []);
            $writeRow($output, ['Reviewer activity', 'Role', 'Decision events', 'Verified', 'Rejected']);
            foreach ($summary['reviewers'] as $reviewer) {
                $writeRow($output, [
                    $reviewer['name'],
                    $reviewer['type'],
                    $reviewer['events'],
                    $reviewer['approved'],
                    $reviewer['rejected'],
                ]);
            }

            $writeRow($output, []);
            $writeRow($output, [
                'Vendor code',
                'Vendor name',
                'Business name',
                'Business type',
                'Registration date',
                'Account status',
                'Activation status',
                'Required document progress',
                'Assigned Market Staff',
                'Current reservation and stalls',
            ]);

            $query->chunkById(250, function ($vendors) use (
                $vendorReports,
                $output,
                $writeRow
            ): void {
                foreach ($vendors as $vendor) {
                    $row = $vendorReports->presentVendor($vendor);
                    $writeRow($output, [
                        $row['code'],
                        $row['name'],
                        $row['business_name'],
                        $row['business_type'],
                        $row['registered_at'],
                        $row['status'],
                        $row['activation_status'],
                        $row['document_progress'],
                        $row['assigned_staff'],
                        $row['reservation_summary'],
                    ]);
                }
            }, 'vendor.vendor_id', 'vendor_id');

            fclose($output);
        }, 'vendors-and-documents-report.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function exportReservationsContracts(
        Request $request,
        AdminReportQueryService $reports,
        AdminReservationContractsReportService $reservationReports
    ): StreamedResponse {
        abort_unless(
            $request->attributes->get('administrator') instanceof Administrator,
            403
        );

        [$filters, $range, $summary] = $this->validatedReservationFilters(
            $request,
            $reports,
            $reservationReports
        );
        $filters = $this->reservationFilterDefaults($filters);
        $reservationQuery = $reservationReports
            ->reservationDirectoryQuery($filters, $range['from'], $range['to'])
            ->reorder('reservation.reservation_id');
        $requestQuery = $reservationReports
            ->requestDirectoryQuery($filters, $range['from'], $range['to'])
            ->reorder('reservation_requests.request_id');

        return response()->streamDownload(function () use (
            $reservationQuery,
            $requestQuery,
            $reservationReports,
            $filters,
            $range,
            $summary
        ): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }

            $writeRow = static function ($stream, array $cells): void {
                fputcsv($stream, array_map(
                    static function ($value): string {
                        $value = (string) ($value ?? '');

                        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
                            ? "'".$value
                            : $value;
                    },
                    $cells
                ), ',', '"', '');
            };

            $writeRow($output, ['Reservations & Contracts report']);
            $writeRow($output, ['Reporting period', $range['label']]);
            $writeRow($output, ['Generated', now(config('app.timezone'))->toDateTimeString()]);
            $writeRow($output, ['Date basis', 'Request submission, reservation date, event audit timestamp, or stored contract finalization timestamp as labeled']);
            $writeRow($output, ['Applied filters', $this->reservationFilterDescription($filters)]);

            foreach ($summary['metrics'] as $label => $value) {
                $writeRow($output, [ucwords(str_replace('_', ' ', $label)), $value]);
            }
            $writeRow($output, [
                'Request-stage staff verification',
                'Not tracked as a request workflow status',
            ]);

            foreach ([
                'Request status snapshot' => $summary['request_statuses'],
                'Reservation status snapshot' => $summary['reservation_statuses'],
                'Reservation contract status snapshot' => $summary['contract_statuses'],
                'Current stall verification snapshot' => $summary['verification_statuses'],
                'Latest saved Rental Summary cycle status' => $summary['latest_review_cycle_statuses'],
            ] as $section => $rows) {
                $writeRow($output, []);
                $writeRow($output, [$section, 'Count', 'Percent']);
                foreach ($rows as $row) {
                    $writeRow($output, [
                        $row['label'],
                        $row['total'],
                        $row['percentage'].'%',
                    ]);
                }
            }

            $writeRow($output, []);
            $writeRow($output, ['Contract requirement type', 'Total items', 'Completed', 'Outstanding']);
            foreach ($summary['requirement_types'] as $row) {
                $writeRow($output, [
                    $row['type'],
                    $row['total'],
                    $row['completed'],
                    $row['outstanding'],
                ]);
            }

            $writeRow($output, []);
            $writeRow($output, ['Admin Rental Summary decisions', 'Decisions', 'Approved', 'Returned']);
            foreach ($summary['admin_review_activity_by_admin'] as $row) {
                $writeRow($output, [
                    $row['name'],
                    $row['decisions'],
                    $row['approved'],
                    $row['returned'],
                ]);
            }

            $writeRow($output, []);
            $writeRow($output, [
                'Reporting trend',
                'Requests submitted',
                'Requests approved',
                'Requests rejected',
                'Reservations confirmed',
                'Reservations cancelled',
                'Reservations completed',
                'Staff verification events',
                'Staff endorsements',
                'Admin summary approvals',
                'Admin summary returns',
                'Contracts finalized',
            ]);
            foreach ($summary['trends']['rows'] as $row) {
                $writeRow($output, [
                    $row['period'],
                    $row['requests_submitted'],
                    $row['requests_approved'],
                    $row['requests_rejected'],
                    $row['reservations_confirmed'],
                    $row['reservations_cancelled'],
                    $row['reservations_completed'],
                    $row['staff_verification_events'],
                    $row['staff_endorsements'],
                    $row['admin_summary_approvals'],
                    $row['admin_summary_returns'],
                    $row['contracts_finalized'],
                ]);
            }

            $writeRow($output, []);
            $writeRow($output, [
                'Reservation reference',
                'Vendor / business',
                'Stall count',
                'Stalls',
                'Sections',
                'Reservation date',
                'Request submitted',
                'Current reservation status',
                'Linked request status',
                'Staff verification progress',
                'Current contract status',
                'Latest Rental Summary review status',
                'Checklist progress',
                'Signed contract requirement',
                'Saved monthly rates by stall',
                'Saved base rental total',
                'Finalized at',
            ]);

            $reservationQuery->chunkById(250, function ($reservations) use (
                $reservationReports,
                $output,
                $writeRow
            ): void {
                $related = $reservationReports->relatedReservationData($reservations);
                foreach ($reservations as $reservation) {
                    $row = $reservationReports->presentReservation(
                        $reservation,
                        $related['request']->get($reservation->reservation_id),
                        $related['cycles']->get($reservation->reservation_id)
                    );
                    $writeRow($output, [
                        $row['reference'],
                        $row['vendor'],
                        $row['stall_count'],
                        implode('; ', $row['stalls']),
                        implode('; ', $row['sections']),
                        $row['reservation_date'],
                        $row['request_submitted_at'],
                        $row['reservation_status'],
                        $row['request_status'],
                        $row['verification_progress'],
                        $row['contract_status'],
                        $row['review_cycle_status'],
                        $row['requirements_progress'],
                        $row['signed_contract_status'],
                        implode('; ', $row['saved_monthly_rates']),
                        number_format($row['total_amount'], 2, '.', ''),
                        $row['contract_finalized_at'],
                    ]);
                }
            }, 'reservation.reservation_id', 'reservation_id');

            $writeRow($output, []);
            $writeRow($output, [
                'Request reference',
                'Vendor / business',
                'Source',
                'Coordinator',
                'Stall count',
                'Stalls and responsible staff',
                'Reservation date',
                'Submitted at',
                'Reviewed at',
                'Request status',
                'Reviewed by',
                'Resulting reservation',
            ]);

            $requestQuery->chunkById(250, function ($requests) use (
                $reservationReports,
                $output,
                $writeRow
            ): void {
                foreach ($requests as $request) {
                    $row = $reservationReports->presentRequest($request);
                    $stalls = collect($row['stall_rows'])
                        ->map(fn (array $stall): string => $stall['stall']
                            .' — '.$stall['responsible_staff'])
                        ->implode('; ');
                    $writeRow($output, [
                        $row['reference'],
                        $row['vendor'],
                        $row['source'],
                        $row['coordinator'],
                        $row['stall_count'],
                        $stalls,
                        $row['reservation_date'],
                        $row['submitted_at'],
                        $row['reviewed_at'],
                        $row['request_status'],
                        $row['reviewer'],
                        $row['reservation_reference'],
                    ]);
                }
            }, 'reservation_requests.request_id', 'request_id');

            fclose($output);
        }, 'reservations-and-contracts-report.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function marketsStalls(
        Request $request,
        AdminReportQueryService $reports
    ): View {
        [$filters, $range, $summary] = $this->validatedMarketFilters(
            $request,
            $reports
        );
        $filters = $this->marketFilterDefaults($filters);
        $today = now(config('app.timezone'))->toDateString();
        $stalls = $reports
            ->marketStallDirectoryQuery($filters, $today)
            ->paginate(25, ['*'], 'stall_page')
            ->withQueryString();
        $stalls->getCollection()->transform(
            fn (Stall $stall): array => $reports->presentStall($stall, $today)
        );
        $activity = $reports->marketActivity($range['from'], $range['to']);
        $exportQuery = $filters;
        $exportQuery['category'] = 'markets-stalls';

        return view('admin.reports.markets-stalls', [
            'period' => $filters['period'],
            'date' => $range['date'],
            'dateFrom' => $range['from']->toDateString(),
            'dateTo' => $range['to']->toDateString(),
            'rangeLabel' => $range['label'],
            'timezone' => config('app.timezone'),
            'filters' => $filters,
            'summary' => $summary,
            'activity' => $activity,
            'stalls' => $stalls,
            'hasSecondaryFilters' => collect([
                'section',
                'block',
                'stall_status',
                'occupancy_status',
                'staff_id',
            ])->contains(fn (string $key): bool => filled($filters[$key] ?? null))
                || ($filters['sort'] ?? 'stall_number') !== 'stall_number'
                || ($filters['direction'] ?? 'asc') !== 'asc',
            'hasFilters' => collect($request->query())
                ->except(['category', 'stall_page'])
                ->isNotEmpty(),
            'exportUrl' => route(
                'admin.reports.markets-stalls.export',
                $exportQuery
            ),
        ]);
    }

    private function vendorsDocuments(
        Request $request,
        AdminReportQueryService $reports,
        AdminVendorDocumentsReportService $vendorReports
    ): View {
        [$filters, $range, $summary] = $this->validatedVendorFilters(
            $request,
            $reports,
            $vendorReports
        );
        $filters = $this->vendorFilterDefaults($filters);
        $vendors = $vendorReports
            ->vendorDirectoryQuery($filters, $range['from'], $range['to'])
            ->paginate(25, ['*'], 'vendor_page')
            ->withQueryString();
        $vendors->getCollection()->transform(
            fn (Vendor $vendor): array => $vendorReports->presentVendor($vendor)
        );
        $staffOptions = MarketStaff::query()
            ->select(['staff_id', 'first_name', 'last_name'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();
        $staffNames = $staffOptions->mapWithKeys(
            fn (MarketStaff $staff): array => [(string) $staff->staff_id => $staff->full_name]
        );
        $exportQuery = $filters;
        $exportQuery['category'] = 'vendors-documents';

        return view('admin.reports.vendors-documents', [
            'period' => $filters['period'],
            'date' => $range['date'],
            'dateFrom' => $range['from']->toDateString(),
            'dateTo' => $range['to']->toDateString(),
            'rangeLabel' => $range['label'],
            'timezone' => config('app.timezone'),
            'filters' => $filters,
            'summary' => $summary,
            'vendors' => $vendors,
            'staffOptions' => $staffOptions,
            'staffNames' => $staffNames,
            'hasSecondaryFilters' => filled($filters['vendor_status'] ?? null)
                || filled($filters['document_status'] ?? null)
                || filled($filters['staff_id'] ?? null)
                || ($filters['sort'] ?? 'registered_at') !== 'registered_at'
                || ($filters['direction'] ?? 'desc') !== 'desc',
            'hasFilters' => collect($request->query())
                ->except(['category', 'vendor_page'])
                ->isNotEmpty(),
            'exportUrl' => route(
                'admin.reports.vendors-documents.export',
                $exportQuery
            ),
        ]);
    }

    public function exportOperationsOversight(
        Request $request,
        AdminReportQueryService $reports,
        AdminOperationsOversightReportService $operationsReports
    ): StreamedResponse {
        abort_unless(
            $request->attributes->get('administrator') instanceof Administrator,
            403
        );

        [$filters, $range, $summary] = $this->validatedOperationsFilters(
            $request,
            $reports,
            $operationsReports
        );
        $filters = $this->operationsFilterDefaults($filters);
        $query = $operationsReports
            ->directoryQuery($filters, $range['from'], $range['to'])
            ->reorder('audit_id');

        return response()->streamDownload(function () use (
            $query,
            $operationsReports,
            $filters,
            $range,
            $summary
        ): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }
            $writeRow = static function ($stream, array $cells): void {
                fputcsv($stream, array_map(
                    static function ($value): string {
                        $value = (string) ($value ?? '');

                        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
                            ? "'".$value
                            : $value;
                    },
                    $cells
                ), ',', '"', '');
            };

            $writeRow($output, ['Operations & Oversight report']);
            $writeRow($output, ['Reporting period', $range['label']]);
            $writeRow($output, ['Generated', now(config('app.timezone'))->toDateTimeString()]);
            $writeRow($output, ['Applied filters', $this->operationsFilterDescription($filters)]);
            foreach ($summary['metrics'] as $label => $value) {
                $writeRow($output, [\Illuminate\Support\Str::headline($label), $value]);
            }

            $writeRow($output, []);
            $writeRow($output, [
                'Event date and time',
                'Actor',
                'Actor role',
                'Action',
                'Module',
                'Target record',
                'Description',
            ]);
            $query->chunkById(500, function ($logs) use (
                $operationsReports,
                $output,
                $writeRow
            ): void {
                foreach ($logs as $log) {
                    $row = $operationsReports->presentAudit($log);
                    $writeRow($output, [
                        $row['created_at']?->toDateTimeString(),
                        $row['actor_name'],
                        $row['actor_type'],
                        $row['action'],
                        $row['module'],
                        $row['affected_record_id'],
                        $row['description'],
                    ]);
                }
            }, 'audit_id');
            fclose($output);
        }, 'operations-and-oversight-report.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function operationsOversight(
        Request $request,
        AdminReportQueryService $reports,
        AdminOperationsOversightReportService $operationsReports
    ): View {
        [$filters, $range, $summary] = $this->validatedOperationsFilters(
            $request,
            $reports,
            $operationsReports
        );
        $filters = $this->operationsFilterDefaults($filters);
        $events = $operationsReports
            ->directoryQuery($filters, $range['from'], $range['to'])
            ->paginate(25, ['*'], 'event_page')
            ->withQueryString();
        $events->getCollection()->transform(
            fn ($log): array => $operationsReports->presentAudit($log)
        );

        $exportQuery = $filters;
        $exportQuery['category'] = 'operations-oversight';

        return view('admin.reports.operations-oversight', [
            'period' => $filters['period'],
            'date' => $range['date'],
            'dateFrom' => $range['from']->toDateString(),
            'dateTo' => $range['to']->toDateString(),
            'rangeLabel' => $range['label'],
            'timezone' => config('app.timezone'),
            'filters' => $filters,
            'summary' => $summary,
            'events' => $events,
            'staffActivity' => $operationsReports->staffActivity(
                $range['from'],
                $range['to']
            ),
            'administrativeActivity' => $operationsReports->administrativeActivity(
                $range['from'],
                $range['to']
            ),
            'notificationActivity' => $operationsReports->notificationActivity(
                $range['from'],
                $range['to']
            ),
            'systemActivity' => $operationsReports->systemActivity(
                $range['from'],
                $range['to']
            ),
            'filterOptions' => $operationsReports->filterOptions(),
            'hasSecondaryFilters' => filled($filters['actor_type'] ?? null)
                || filled($filters['module'] ?? null)
                || filled($filters['action'] ?? null)
                || filled($filters['record_reference'] ?? null)
                || ($filters['sort'] ?? 'created_at') !== 'created_at'
                || ($filters['direction'] ?? 'desc') !== 'desc',
            'hasFilters' => collect($request->query())
                ->except(['category', 'event_page'])
                ->isNotEmpty(),
            'exportUrl' => route(
                'admin.reports.operations-oversight.export',
                $exportQuery
            ),
        ]);
    }

    private function validatedOperationsFilters(
        Request $request,
        AdminReportQueryService $reports,
        AdminOperationsOversightReportService $operationsReports
    ): array {
        $request->merge(['period' => $request->query('period', 'monthly')]);
        $options = $operationsReports->filterOptions();
        $filters = $request->validate([
            'category' => ['nullable', 'string', Rule::in(['operations-oversight'])],
            'period' => ['required', Rule::in(self::PERIODS)],
            'date' => ['exclude_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_from' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d'],
            'date_to' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
            'search' => ['nullable', 'string', 'max:100'],
            'record_reference' => ['nullable', 'string', 'max:100'],
            'actor_type' => [
                'nullable',
                'string',
                Rule::in($options['actor_types']),
            ],
            'module' => [
                'nullable',
                'string',
                Rule::in($options['modules']),
            ],
            'action' => [
                'nullable',
                'string',
                Rule::in($options['actions']),
            ],
            'sort' => [
                'nullable',
                'string',
                Rule::in(['created_at', 'audit_id', 'actor_type', 'action', 'module']),
            ],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        $range = $reports->dateRange(
            $filters['period'],
            $filters['date'] ?? null,
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );
        $summary = $operationsReports->summary($range['from'], $range['to']);

        return [$filters, $range, $summary];
    }

    private function operationsFilterDefaults(array $filters): array
    {
        return array_merge([
            'period' => 'monthly',
            'sort' => 'created_at',
            'direction' => 'desc',
        ], $filters);
    }

    private function operationsFilterDescription(array $filters): string
    {
        $parts = [];
        foreach ([
            'search' => 'Search',
            'record_reference' => 'Record reference',
            'actor_type' => 'Actor role',
            'module' => 'Module',
            'action' => 'Action',
        ] as $key => $label) {
            if (filled($filters[$key] ?? null)) {
                $parts[] = $label.': '.$filters[$key];
            }
        }

        return $parts === [] ? 'None' : implode('; ', $parts);
    }

    public function exportPaymentsDelinquency(
        Request $request,
        AdminReportQueryService $reports,
        AdminPaymentsDelinquencyReportService $paymentReports
    ): StreamedResponse {
        abort_unless(
            $request->attributes->get('administrator') instanceof Administrator,
            403
        );

        [$filters, $range, $summary] = $this->validatedPaymentFilters(
            $request,
            $reports,
            $paymentReports
        );
        $filters = $this->paymentFilterDefaults($filters);
        $query = $paymentReports
            ->paymentDirectoryQuery($filters, $range['from'], $range['to'])
            ->reorder('payment_id');

        return response()->streamDownload(function () use (
            $query,
            $paymentReports,
            $filters,
            $range,
            $summary
        ): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }
            $writeRow = static function ($stream, array $cells): void {
                fputcsv($stream, array_map(
                    static function ($value): string {
                        $value = (string) ($value ?? '');

                        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value)
                            ? "'".$value
                            : $value;
                    },
                    $cells
                ), ',', '"', '');
            };

            $writeRow($output, ['Payments & Delinquency report']);
            $writeRow($output, ['Reporting period', $range['label']]);
            $writeRow($output, ['Generated', now(config('app.timezone'))->toDateTimeString()]);
            $writeRow($output, ['Applied filters', $this->paymentFilterDescription($filters)]);
            foreach ($summary['metrics'] as $label => $value) {
                $writeRow($output, [\Illuminate\Support\Str::headline($label), $value]);
            }

            $writeRow($output, []);
            $writeRow($output, [
                'Payment reference',
                'Reservation reference',
                'Vendor',
                'Payment date',
                'Amount',
                'Payment status',
                'Payment type',
                'Processor',
            ]);
            $query->chunkById(500, function ($payments) use ($output, $writeRow): void {
                foreach ($payments as $payment) {
                    $processor = $payment->processedByStaff?->full_name
                        ?? $payment->admin?->full_name
                        ?? 'Unattributed';
                    $vendor = $payment->reservation?->vendor;
                    $writeRow($output, [
                        $payment->official_receipt_no ?: 'Payment #'.$payment->payment_id,
                        $payment->reservation ? 'RES-'.(1000 + (int) $payment->reservation_id) : '',
                        $vendor?->full_name ?? '',
                        $payment->payment_date?->toDateString(),
                        number_format((float) $payment->amount, 2, '.', ''),
                        $payment->payment_status,
                        $payment->payment_type,
                        $processor,
                    ]);
                }
            }, 'payment_id');
            fclose($output);
        }, 'payments-and-delinquency-report.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function paymentsDelinquency(
        Request $request,
        AdminReportQueryService $reports,
        AdminPaymentsDelinquencyReportService $paymentReports
    ): View {
        [$filters, $range, $summary] = $this->validatedPaymentFilters(
            $request,
            $reports,
            $paymentReports
        );
        $filters = $this->paymentFilterDefaults($filters);

        $payments = $paymentReports
            ->paymentDirectoryQuery($filters, $range['from'], $range['to'])
            ->paginate(25, ['*'], 'payment_page')
            ->withQueryString();
        $installments = $paymentReports
            ->installmentQuery()
            ->paginate(25, ['*'], 'installment_page')
            ->withQueryString();
        $delinquencies = $paymentReports
            ->delinquencyQuery($filters)
            ->paginate(25, ['*'], 'delinquency_page')
            ->withQueryString();
        $reminders = $paymentReports
            ->reminderQuery($range['from'], $range['to'])
            ->paginate(25, ['*'], 'reminder_page')
            ->withQueryString();
        $accountability = $paymentReports->staffAccountability(
            $range['from'],
            $range['to'],
            $filters
        );

        $exportQuery = $filters;
        $exportQuery['category'] = 'payments-delinquency';

        return view('admin.reports.payments-delinquency', [
            'period' => $filters['period'],
            'date' => $range['date'],
            'dateFrom' => $range['from']->toDateString(),
            'dateTo' => $range['to']->toDateString(),
            'rangeLabel' => $range['label'],
            'timezone' => config('app.timezone'),
            'filters' => $filters,
            'summary' => $summary,
            'payments' => $payments,
            'installments' => $installments,
            'delinquencies' => $delinquencies,
            'reminders' => $reminders,
            'accountability' => $accountability,
            'hasSecondaryFilters' => filled($filters['payment_status'] ?? null)
                || filled($filters['payment_type'] ?? null)
                || filled($filters['staff_id'] ?? null)
                || filled($filters['vendor_id'] ?? null)
                || filled($filters['reservation_reference'] ?? null)
                || filled($filters['delinquency_status'] ?? null)
                || ($filters['sort'] ?? 'payment_date') !== 'payment_date'
                || ($filters['direction'] ?? 'desc') !== 'desc',
            'hasFilters' => collect($request->query())
                ->except(['category', 'payment_page', 'installment_page', 'delinquency_page', 'reminder_page'])
                ->isNotEmpty(),
            'exportUrl' => route(
                'admin.reports.payments-delinquency.export',
                $exportQuery
            ),
        ]);
    }

    private function validatedPaymentFilters(
        Request $request,
        AdminReportQueryService $reports,
        AdminPaymentsDelinquencyReportService $paymentReports
    ): array {
        $request->merge(['period' => $request->query('period', 'monthly')]);
        $filters = $request->validate([
            'category' => ['nullable', 'string', Rule::in(['payments-delinquency'])],
            'period' => ['required', Rule::in(self::PERIODS)],
            'date' => ['exclude_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_from' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d'],
            'date_to' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
            'search' => ['nullable', 'string', 'max:100'],
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendor', 'vendor_id')],
            'reservation_reference' => ['nullable', 'string', 'max:30'],
            'payment_status' => [
                'nullable',
                'string',
                Rule::in(['Paid', 'Recorded', 'Pending', 'Cancelled', 'Partial']),
            ],
            'payment_type' => [
                'nullable',
                'string',
                Rule::in(['Full Payment', 'Partial Payment', 'Installment Payment', 'Cash']),
            ],
            'staff_id' => ['nullable', 'integer', Rule::exists('market_staff', 'staff_id')],
            'delinquency_status' => [
                'nullable',
                'string',
                Rule::in(['Open', 'Under Investigation', 'Awaiting Vendor Appearance', 'Resolved']),
            ],
            'sort' => [
                'nullable',
                'string',
                Rule::in(['payment_date', 'payment_id', 'amount', 'payment_status', 'payment_type']),
            ],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        $range = $reports->dateRange(
            $filters['period'],
            $filters['date'] ?? null,
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );
        $summary = $paymentReports->summary(
            $range['from'],
            $range['to'],
            $filters
        );

        return [$filters, $range, $summary];
    }

    private function paymentFilterDefaults(array $filters): array
    {
        return array_merge([
            'period' => 'monthly',
            'sort' => 'payment_date',
            'direction' => 'desc',
        ], $filters);
    }

    private function paymentFilterDescription(array $filters): string
    {
        $labels = [
            'search' => 'Search',
            'vendor_id' => 'Vendor',
            'reservation_reference' => 'Reservation',
            'payment_status' => 'Payment status',
            'payment_type' => 'Payment type',
            'staff_id' => 'Processor',
            'delinquency_status' => 'Delinquency status',
        ];
        $parts = [];
        foreach ($labels as $key => $label) {
            if (filled($filters[$key] ?? null)) {
                $parts[] = $label.': '.$filters[$key];
            }
        }

        return $parts === [] ? 'None' : implode('; ', $parts);
    }

    private function reservationsContracts(
        Request $request,
        AdminReportQueryService $reports,
        AdminReservationContractsReportService $reservationReports
    ): View {
        [$filters, $range, $summary] = $this->validatedReservationFilters(
            $request,
            $reports,
            $reservationReports
        );
        $filters = $this->reservationFilterDefaults($filters);

        $reservations = $reservationReports
            ->reservationDirectoryQuery($filters, $range['from'], $range['to'])
            ->paginate(25, ['*'], 'reservation_page')
            ->withQueryString();
        $reservationRelated = $reservationReports->relatedReservationData(
            $reservations->getCollection()
        );
        $reservations->getCollection()->transform(
            fn (Reservation $reservation): array => $reservationReports->presentReservation(
                $reservation,
                $reservationRelated['request']->get($reservation->reservation_id),
                $reservationRelated['cycles']->get($reservation->reservation_id)
            )
        );

        $requests = $reservationReports
            ->requestDirectoryQuery($filters, $range['from'], $range['to'])
            ->paginate(25, ['*'], 'request_page')
            ->withQueryString();
        $requests->getCollection()->transform(
            fn (ReservationRequest $reservationRequest): array => $reservationReports
                ->presentRequest($reservationRequest)
        );

        $exportQuery = $filters;
        $exportQuery['category'] = 'reservations-contracts';
        $staffNames = collect($summary['staff'])->mapWithKeys(
            fn (MarketStaff $staff): array => [(string) $staff->staff_id => $staff->full_name]
        );

        return view('admin.reports.reservations-contracts', [
            'period' => $filters['period'],
            'date' => $range['date'],
            'dateFrom' => $range['from']->toDateString(),
            'dateTo' => $range['to']->toDateString(),
            'rangeLabel' => $range['label'],
            'timezone' => config('app.timezone'),
            'filters' => $filters,
            'summary' => $summary,
            'reservations' => $reservations,
            'requests' => $requests,
            'staffOptions' => $summary['staff'],
            'staffNames' => $staffNames,
            'sections' => $summary['sections'],
            'hasSecondaryFilters' => filled($filters['request_status'] ?? null)
                || filled($filters['reservation_status'] ?? null)
                || filled($filters['section'] ?? null)
                || filled($filters['staff_id'] ?? null)
                || filled($filters['contract_status'] ?? null)
                || filled($filters['multi_stall'] ?? null)
                || ($filters['sort'] ?? 'reservation_date') !== 'reservation_date'
                || ($filters['request_sort'] ?? 'submitted_at') !== 'submitted_at'
                || ($filters['direction'] ?? 'desc') !== 'desc',
            'hasFilters' => collect($request->query())
                ->except(['category', 'reservation_page', 'request_page'])
                ->isNotEmpty(),
            'exportUrl' => route(
                'admin.reports.reservations-contracts.export',
                $exportQuery
            ),
        ]);
    }

    private function validatedReservationFilters(
        Request $request,
        AdminReportQueryService $reports,
        AdminReservationContractsReportService $reservationReports
    ): array {
        $request->merge([
            'period' => $request->query('period', 'monthly'),
        ]);
        $filters = $request->validate([
            'category' => [
                'nullable',
                'string',
                Rule::in(['reservations-contracts']),
            ],
            'period' => ['required', Rule::in(self::PERIODS)],
            'date' => ['exclude_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_from' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
            ],
            'date_to' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
            'search' => ['nullable', 'string', 'max:100'],
            'request_status' => [
                'nullable',
                'string',
                Rule::in(ReservationRequest::STATUSES),
            ],
            'reservation_status' => [
                'nullable',
                'string',
                Rule::in(Reservation::STATUSES),
            ],
            'section' => ['nullable', 'string', 'max:100'],
            'staff_id' => [
                'nullable',
                'integer',
                Rule::exists('market_staff', 'staff_id'),
            ],
            'contract_status' => [
                'nullable',
                'string',
                Rule::in([
                    Reservation::CONTRACT_AWAITING_FINALIZATION,
                    Reservation::CONTRACT_REQUIREMENTS_SUBMITTED,
                    Reservation::CONTRACT_UNDER_VERIFICATION,
                    Reservation::CONTRACT_REQUIREMENTS_INCOMPLETE,
                    Reservation::CONTRACT_FINALIZED,
                    'not-initialized',
                ]),
            ],
            'multi_stall' => ['nullable', 'string', Rule::in(['yes', 'no'])],
            'sort' => [
                'nullable',
                'string',
                Rule::in([
                    'reservation_date',
                    'reservation_id',
                    'reservation_status',
                    'total_amount',
                    'stall_count',
                ]),
            ],
            'request_sort' => [
                'nullable',
                'string',
                Rule::in(['submitted_at', 'request_status', 'request_id']),
            ],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        $range = $reports->dateRange(
            $filters['period'],
            $filters['date'] ?? null,
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );
        $summary = $reservationReports->summary($range['from'], $range['to']);

        if (
            filled($filters['section'] ?? null)
            && ! in_array($filters['section'], $summary['sections'], true)
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'section' => 'The selected market section is invalid.',
            ]);
        }

        return [$filters, $range, $summary];
    }

    private function reservationFilterDefaults(array $filters): array
    {
        return array_merge([
            'period' => 'monthly',
            'sort' => 'reservation_date',
            'request_sort' => 'submitted_at',
            'direction' => 'desc',
        ], $filters);
    }

    private function reservationFilterDescription(array $filters): string
    {
        $labels = [
            'search' => 'Search',
            'request_status' => 'Request status',
            'reservation_status' => 'Reservation status',
            'section' => 'Market section',
            'staff_id' => 'Responsible staff',
            'contract_status' => 'Contract status',
            'multi_stall' => 'Multi-stall',
        ];
        $active = [];
        foreach ($labels as $key => $label) {
            if (! filled($filters[$key] ?? null)) {
                continue;
            }
            if ($key === 'staff_id') {
                $staff = MarketStaff::query()->find($filters[$key]);
                $value = $staff?->full_name ?? 'Staff '.$filters[$key];
            } else {
                $value = (string) $filters[$key];
            }
            $active[] = $label.': '.$value;
        }

        return $active === [] ? 'None' : implode('; ', $active);
    }

    private function validatedVendorFilters(
        Request $request,
        AdminReportQueryService $reports,
        AdminVendorDocumentsReportService $vendorReports
    ): array {
        $request->merge([
            'period' => $request->query('period', 'monthly'),
        ]);
        $filters = $request->validate([
            'category' => ['nullable', 'string', Rule::in(['vendors-documents'])],
            'period' => ['required', Rule::in(self::PERIODS)],
            'date' => ['exclude_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_from' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
            ],
            'date_to' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
            'search' => ['nullable', 'string', 'max:100'],
            'vendor_status' => [
                'nullable',
                'string',
                Rule::in(Vendor::STATUSES),
            ],
            'document_status' => [
                'nullable',
                'string',
                Rule::in(['Pending', 'Verified', 'Rejected', 'none']),
            ],
            'staff_id' => [
                'nullable',
                'integer',
                Rule::exists('market_staff', 'staff_id'),
            ],
            'sort' => [
                'nullable',
                'string',
                Rule::in(['vendor_name', 'business_name', 'registered_at', 'vendor_status']),
            ],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        $range = $reports->dateRange(
            $filters['period'],
            $filters['date'] ?? null,
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );
        $summary = $vendorReports->summary($range['from'], $range['to']);

        return [$filters, $range, $summary];
    }

    private function validatedMarketFilters(
        Request $request,
        AdminReportQueryService $reports
    ): array {
        $request->merge([
            'period' => $request->query('period', 'monthly'),
        ]);
        $today = now(config('app.timezone'))->toDateString();
        $summary = $reports->marketSummary($today);
        $filters = $request->validate([
            'category' => ['nullable', 'string', Rule::in(['markets-stalls'])],
            'period' => ['required', Rule::in(self::PERIODS)],
            'date' => ['exclude_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_from' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
            ],
            'date_to' => [
                'exclude_unless:period,custom',
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
            'search' => ['nullable', 'string', 'max:100'],
            'section' => ['nullable', 'string', Rule::in($summary['sections'])],
            'block' => ['nullable', 'string', Rule::in($summary['blocks'])],
            'stall_status' => [
                'nullable',
                'string',
                Rule::in(array_merge(Stall::STATUSES, ['Archived'])),
            ],
            'occupancy_status' => [
                'nullable',
                'string',
                Rule::in(['occupied', 'available', 'other', 'archived']),
            ],
            'staff_id' => ['nullable', 'integer', Rule::exists('market_staff', 'staff_id')],
            'sort' => [
                'nullable',
                'string',
                Rule::in(['stall_number', 'section', 'stall_status', 'occupancy_status', 'map_id']),
            ],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        $range = $reports->dateRange(
            $filters['period'],
            $filters['date'] ?? null,
            $filters['date_from'] ?? null,
            $filters['date_to'] ?? null
        );

        return [$filters, $range, $summary];
    }

    private function marketFilterDefaults(array $filters): array
    {
        return array_merge([
            'period' => 'monthly',
            'search' => '',
            'sort' => 'stall_number',
            'direction' => 'asc',
        ], $filters);
    }

    private function marketFilterDescription(array $filters): string
    {
        $descriptions = [];
        foreach ([
            'search' => 'Search',
            'section' => 'Section',
            'block' => 'Block',
            'stall_status' => 'Stall status',
            'occupancy_status' => 'Occupancy',
            'staff_id' => 'Staff ID',
        ] as $key => $label) {
            if (filled($filters[$key] ?? null)) {
                $descriptions[] = $label.': '.$filters[$key];
            }
        }
        if (
            ($filters['sort'] ?? 'stall_number') !== 'stall_number'
            || ($filters['direction'] ?? 'asc') !== 'asc'
        ) {
            $descriptions[] = 'Sort: '.($filters['sort'] ?? 'stall_number')
                .' ('.($filters['direction'] ?? 'asc').')';
        }

        return $descriptions === [] ? 'None' : implode('; ', $descriptions);
    }

    private function vendorFilterDefaults(array $filters): array
    {
        return array_merge([
            'period' => 'monthly',
            'search' => '',
            'sort' => 'registered_at',
            'direction' => 'desc',
        ], $filters);
    }

    private function vendorFilterDescription(array $filters): string
    {
        $descriptions = [];
        foreach ([
            'search' => 'Search',
            'vendor_status' => 'Account status',
            'document_status' => 'Document status',
            'staff_id' => 'Assigned staff ID',
        ] as $key => $label) {
            if (filled($filters[$key] ?? null)) {
                $descriptions[] = $label.': '.$filters[$key];
            }
        }

        if (
            ($filters['sort'] ?? 'registered_at') !== 'registered_at'
            || ($filters['direction'] ?? 'desc') !== 'desc'
        ) {
            $descriptions[] = 'Sort: '.($filters['sort'] ?? 'registered_at')
                .' ('.($filters['direction'] ?? 'desc').')';
        }

        return $descriptions === [] ? 'None' : implode('; ', $descriptions);
    }
}
