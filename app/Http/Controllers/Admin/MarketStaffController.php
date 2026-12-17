<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\AuditLog;
use App\Models\DelinquencyCase;
use App\Models\MarketStaff;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use App\Models\ReservationRequestStall;
use App\Models\ReservationStall;
use App\Models\Stall;
use App\Models\Vendor;
use App\Notifications\MarketStaffNotification;
use App\Rules\PasswordByteLimit;
use App\Services\MarketStaffActivationService;
use App\Services\MarketStaffResponsibilityPreviewService;
use App\Services\MarketStaffResponsibilityTransferService;
use App\Support\AuditLogger;
use App\Support\MarketStaffAssignmentNotifier;
use App\Support\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class MarketStaffController extends Controller
{
    // DISPLAY ALL MARKET STAFF
    public function index(Request $request)
    {
        $query = MarketStaff::query()
            ->select([
                'staff_id',
                'first_name',
                'last_name',
                'email',
                'contact_number',
                'status',
                'created_at',
                'username',
                'must_change_password',
                'activation_required',
            ])
            ->withCount('vendors');

        if ($search = trim((string) $request->input('q'))) {
            $query->where(function ($w) use ($search) {
                $w->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('contact_number', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        return view('admin.market-staff.index', [
            'staffMembers' => $query
                ->orderBy('first_name')
                ->paginate(10)
                ->withQueryString(),

            'totalStaff' => MarketStaff::count(),
            'activeStaff' => MarketStaff::where('status', 'Active')->count(),
            'inactiveStaff' => MarketStaff::where('status', 'Inactive')->count(),
        ]);
    }

    // SHOW REGISTRATION FORM
    public function create()
    {
        return view('admin.market-staff.form', [
            'staffMember' => new MarketStaff([
                'status' => 'Active',
            ]),
        ]);
    }

    // REGISTER NEW MARKET STAFF
    public function store(Request $request, MarketStaffActivationService $activation)
    {
        $data = $this->validated($request);
        $request->validate([
            'username' => ['prohibited'],
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
        ]);

        $staffMember = DB::transaction(function () use ($data): MarketStaff {
            $staffMember = MarketStaff::create($data);
            $staffMember->forceFill([
                'username' => $this->generatedUsername($staffMember),
                'activation_required' => true,
                'activated_at' => null,
            ])->save();

            return $staffMember;
        });

        $deliveryStatus = $staffMember->status === 'Active'
            ? $activation->queueForApproval($staffMember)
            : null;

        AuditLogger::record(
            $request,
            'staff_registered',
            'Market Staff Management',
            'Registered a Market Staff account.',
            $staffMember->staff_id
        );

        $message = "Market Staff {$staffMember->full_name} registered. Login username: {$staffMember->username}.";
        if ($staffMember->status === 'Active') {
            $deliveryMessage = $this->activationDeliveryMessage($deliveryStatus);
            if ($this->activationDeliveryFailed($deliveryStatus)) {
                return redirect()
                    ->route('admin.market-staff.index')
                    ->with('success', $message)
                    ->with('warning', $deliveryMessage);
            }

            $message .= ' '.$deliveryMessage;
        } else {
            $message .= ' Activate the staff account to send the activation email.';
        }

        return redirect()
            ->route('admin.market-staff.index')
            ->with('success', $message);
    }

    // SHOW EDIT FORM
    public function edit(MarketStaff $marketStaff)
    {
        return view('admin.market-staff.form', [
            'staffMember' => $marketStaff,
        ]);
    }

    // UPDATE STAFF INFORMATION
    public function update(
        Request $request,
        MarketStaff $marketStaff,
        MarketStaffActivationService $activation,
        MarketStaffResponsibilityPreviewService $responsibilityPreview
    ) {
        $data = $this->validated($request, $marketStaff);
        $credentials = $this->validatedCredentials($request, $marketStaff);

        $wasConfigured = $marketStaff->hasLoginCredentials();
        $setInitialCredentials = ! $wasConfigured && filled($credentials['username'] ?? null);
        $resetPassword = $wasConfigured && filled($credentials['password'] ?? null);

        $changes = DB::transaction(function () use (
            $marketStaff,
            $data,
            $credentials,
            $setInitialCredentials,
            $resetPassword,
            $activation,
            $responsibilityPreview,
            $request
        ): array {
            $lockedStaff = MarketStaff::query()
                ->whereKey($marketStaff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            $previousStatus = $lockedStaff->status;
            $newEmail = array_key_exists('email', $data)
                ? $data['email']
                : $lockedStaff->email;
            $emailChanged = $lockedStaff->email !== $newEmail;
            $statusChanged = $previousStatus !== $data['status'];
            $reactivated = $statusChanged && $data['status'] === 'Active';

            if ($statusChanged && $data['status'] === 'Inactive') {
                $preview = $responsibilityPreview->preview($lockedStaff, true);
                if (! $preview['can_deactivate_directly']) {
                    return [
                        'deactivation_blocked' => true,
                        'blocker_message' => $responsibilityPreview
                            ->deactivationBlockerMessage($preview),
                    ];
                }

                if (! $activation->invalidateForDeactivation($lockedStaff)) {
                    return [
                        'deactivation_blocked' => true,
                        'blocker_message' => 'This staff member’s activation email is still being delivered. Try deactivating the account after delivery completes.',
                    ];
                }
            }

            if ($emailChanged) {
                $activation->invalidateForEmailChange($lockedStaff, $newEmail);
            }

            $lockedStaff->update($data);

            if ($setInitialCredentials) {
                $this->storeCredentials(
                    $lockedStaff,
                    $credentials['username'],
                    $credentials['password']
                );
            } elseif ($resetPassword) {
                $this->resetPassword($lockedStaff, $credentials['password']);
            }

            if ($statusChanged) {
                $this->recordStatusAudit(
                    $request,
                    $lockedStaff,
                    $previousStatus,
                    $lockedStaff->status
                );
            }

            return [
                'deactivation_blocked' => false,
                'blocker_message' => null,
                'email_changed' => $emailChanged,
                'reactivated' => $reactivated,
            ];
        });

        if ($changes['deactivation_blocked']) {
            return back()
                ->withInput()
                ->with('error', $changes['blocker_message']);
        }

        $marketStaff->refresh();

        if ($setInitialCredentials) {
            AuditLogger::record(
                $request,
                'credentials_configured',
                'Market Staff Management',
                'Configured initial login credentials for a Market Staff account.',
                $marketStaff->staff_id
            );
        } elseif ($resetPassword) {
            AuditLogger::record(
                $request,
                'password_reset',
                'Market Staff Management',
                'Reset the password for a Market Staff account.',
                $marketStaff->staff_id
            );
        }

        $activationDeliveryStatus = null;
        if (
            $marketStaff->activation_required
            && $marketStaff->status === 'Active'
            && ($changes['email_changed'] || $changes['reactivated'])
        ) {
            $activationDeliveryStatus = $changes['email_changed']
                ? $activation->refreshAfterEmailChange($marketStaff)
                : $activation->retry($marketStaff);
        }

        $response = redirect()
            ->route('admin.market-staff.index');

        if ($activationDeliveryStatus === null) {
            return $response->with('success', 'Market Staff information updated successfully.');
        }

        $deliveryMessage = $this->activationDeliveryMessage($activationDeliveryStatus);
        if ($this->activationDeliveryFailed($activationDeliveryStatus)) {
            return $response
                ->with('success', 'Market Staff information updated successfully.')
                ->with('warning', $deliveryMessage);
        }

        return $response->with(
            'success',
            'Market Staff information updated successfully. '.$deliveryMessage
        );
    }

    // VIEW STAFF DETAILS AND ASSIGNED VENDORS
    public function show(
        MarketStaff $marketStaff,
        MarketStaffResponsibilityPreviewService $responsibilityPreview
    )
    {
        $relations = [
            'vendors' => function ($query) {
                $query->orderBy('last_name')
                    ->orderBy('first_name');
            },
            'stalls',
            'reservations',
            'payments',
        ];

        if ($marketStaff->activation_required) {
            $relations[] = 'activationToken';
        }

        $marketStaff->load($relations);

        $activeStaff = MarketStaff::query()
            ->eligibleForResponsibilities()
            ->where('staff_id', '!=', $marketStaff->staff_id)
            ->orderBy('first_name')
            ->get();

        $responsibilityPreviewData = $responsibilityPreview->preview($marketStaff);
        $assignedBlocks = $responsibilityPreviewData['blocks']->pluck('block_number');
        $transferHistory = AuditLog::query()
            ->whereIn('module', [
                'Market Staff Management',
                'Market Staff Responsibility Transfer',
            ])
            ->whereIn('action', [
                'staff_activated',
                'staff_deactivated',
                'market_staff_responsibilities_transferred',
                'market_staff_selected_block_responsibilities_transferred',
            ])
            ->where(function ($query) use ($marketStaff): void {
                $query->where('affected_record_id', (string) $marketStaff->staff_id)
                    ->orWhere(
                        'description',
                        'like',
                        '%Replacement Market Staff: % (ID #'.$marketStaff->staff_id.').%'
                    );
            })
            ->orderByDesc('created_at')
            ->orderByDesc('audit_id')
            ->limit(20)
            ->get();

        return view('admin.market-staff.show', [
            'staffMember' => $marketStaff,
            'activeStaff' => $activeStaff,
            'assignedBlocks' => $assignedBlocks,
            'responsibilityPreview' => $responsibilityPreviewData,
            'transferHistory' => $transferHistory,
            'pendingRequestResponsibilityCount' => $responsibilityPreviewData['counts']['pending_request_responsibilities'],
            'unfinalizedReservationResponsibilityCount' => $responsibilityPreviewData['counts']['unfinalized_reservation_responsibilities'],
        ]);
    }

    // ACTIVATE OR DEACTIVATE STAFF
    public function toggleStatus(
        Request $request,
        MarketStaff $marketStaff,
        MarketStaffActivationService $activation,
        MarketStaffResponsibilityPreviewService $responsibilityPreview
    ) {
        $shouldDeactivate = $marketStaff->status === 'Active';
        $result = DB::transaction(function () use (
            $request,
            $marketStaff,
            $shouldDeactivate,
            $activation,
            $responsibilityPreview
        ): array {
            $lockedStaff = MarketStaff::query()
                ->where('staff_id', $marketStaff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($shouldDeactivate) {
                if ($lockedStaff->status !== 'Active') {
                    return ['action' => 'already_inactive', 'staff' => $lockedStaff];
                }

                $preview = $responsibilityPreview->preview($lockedStaff, true);
                if (! $preview['can_deactivate_directly']) {
                    return [
                        'action' => 'blocked',
                        'staff' => $lockedStaff,
                        'message' => $responsibilityPreview
                            ->deactivationBlockerMessage($preview),
                    ];
                }

                if (! $activation->invalidateForDeactivation($lockedStaff)) {
                    return [
                        'action' => 'activation_email_in_progress',
                        'staff' => $lockedStaff,
                    ];
                }

                $lockedStaff->update(['status' => 'Inactive']);
                $this->recordStatusAudit(
                    $request,
                    $lockedStaff,
                    'Active',
                    'Inactive'
                );

                return ['action' => 'deactivated', 'staff' => $lockedStaff];
            }

            if ($lockedStaff->status !== 'Inactive') {
                return ['action' => 'already_active', 'staff' => $lockedStaff];
            }

            $lockedStaff->update(['status' => 'Active']);
            $this->recordStatusAudit(
                $request,
                $lockedStaff,
                'Inactive',
                'Active'
            );

            return ['action' => 'activated', 'staff' => $lockedStaff];
        }, 3);

        $staffMember = $result['staff'];

        if ($result['action'] === 'blocked') {
            return redirect()
                ->route('admin.market-staff.show', $staffMember)
                ->with('error', $result['message']);
        }

        if ($result['action'] === 'activation_email_in_progress') {
            return redirect()
                ->route('admin.market-staff.show', $staffMember)
                ->with(
                    'error',
                    'This staff member’s activation email is still being delivered. Try deactivating the account after delivery completes.'
                );
        }

        if ($result['action'] === 'deactivated') {
            return redirect()
                ->route('admin.market-staff.index')
                ->with('success', "{$staffMember->full_name} is now Inactive.");
        }

        if ($result['action'] === 'already_inactive') {
            return redirect()
                ->route('admin.market-staff.index')
                ->with('success', "{$staffMember->full_name} is already Inactive.");
        }

        if ($result['action'] === 'already_active') {
            return back()->with('success', "{$staffMember->full_name} is already Active.");
        }

        if ($staffMember->activation_required) {
            $deliveryStatus = $activation->retry($staffMember);

            return back()->with(
                $this->activationDeliveryFailed($deliveryStatus) ? 'warning' : 'success',
                "{$staffMember->full_name} is now Active. ".$this->activationDeliveryMessage($deliveryStatus)
            );
        }

        return back()->with(
            'success',
            "{$staffMember->full_name} is now Active."
        );
    }

    public function resendActivation(
        MarketStaff $marketStaff,
        MarketStaffActivationService $activation
    ) {
        try {
            $deliveryStatus = $activation->retry($marketStaff);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with(
            $this->activationDeliveryFailed($deliveryStatus) ? 'warning' : 'success',
            $this->activationDeliveryMessage($deliveryStatus)
                .' Previously issued links are no longer valid.'
        );
    }

    private function activationDeliveryMessage(string $status): string
    {
        return match ($status) {
            'sent' => 'The activation email was accepted by the configured mail transport.',
            'queued' => 'The activation email is queued for delivery; delivery is not yet confirmed.',
            'processing', 'sending', 'in_progress' => 'Activation email delivery is in progress; delivery is not yet confirmed.',
            'expired' => 'The activation link expired before delivery. Send a new activation email to continue.',
            'invalidated' => 'This activation link is no longer valid. Send a new activation email to continue.',
            'unconfirmed' => 'The mail transport outcome is unknown. Resend activation to issue a fresh link.',
            'failed' => config('queue.default') === 'sync'
                ? 'Synchronous activation email sending failed or could not be confirmed. Retry from the Staff details page.'
                : 'Activation email delivery failed or could not be confirmed. Retry from the Staff details page.',
            default => 'The activation email was not sent or queued. Check its status and retry from the Staff details page.',
        };
    }

    private function activationDeliveryFailed(string $status): bool
    {
        return in_array($status, ['failed', 'expired', 'invalidated', 'unconfirmed', 'not_queued'], true);
    }

    // DISABLED: INDIVIDUAL VENDOR REASSIGNMENT
    public function reassignVendor(Request $request, Vendor $vendor)
    {
        return back()->with(
            'error',
            'Individual vendor reassignment is disabled. Use the staff responsibility transfer feature instead.'
        );
    }

    // VALIDATE STAFF INFORMATION
    private function validated(
        Request $request,
        ?MarketStaff $marketStaff = null
    ): array {
        $emailRequired = ! $marketStaff || $marketStaff->activation_required;

        return $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],

            'email' => [
                $emailRequired ? 'required' : 'nullable',
                'email',
                'max:100',
                Rule::unique('market_staff', 'email')
                    ->ignore($marketStaff?->staff_id, 'staff_id'),
            ],

            'contact_number' => [
                'nullable',
                'string',
                'regex:/^[0-9]{11}$/',
            ],

            'status' => [
                'required',
                Rule::in(['Active', 'Inactive']),
            ],
        ], [
            'email.unique' => 'This email address is already registered to another staff member.',
            'contact_number.regex' => 'The contact number must contain exactly 11 digits.',
        ]);
    }

    private function validatedCredentials(
        Request $request,
        ?MarketStaff $marketStaff = null
    ): array {
        if ($marketStaff?->activation_required) {
            return $request->validate([
                'username' => ['prohibited'],
                'password' => ['prohibited'],
                'password_confirmation' => ['prohibited'],
            ]);
        }

        if ($request->has('username')) {
            $request->merge([
                'username' => mb_strtolower(trim((string) $request->input('username'))),
            ]);
        }

        $passwordRules = [
            'nullable',
            'string',
            'confirmed',
            'max:255',
            new PasswordByteLimit,
            Password::min(app(SystemSettings::class)->minimumPasswordLength())
                ->mixedCase()
                ->numbers()
                ->symbols(),
        ];

        if ($marketStaff?->hasLoginCredentials()) {
            return $request->validate([
                'username' => ['prohibited'],
                'password' => $passwordRules,
            ]);
        }

        return $request->validate([
            'username' => [
                'nullable',
                'required_with:password',
                'string',
                'min:3',
                'max:50',
                'regex:/\A[a-zA-Z0-9._-]+\z/',
                Rule::unique('market_staff', 'username')
                    ->ignore($marketStaff?->staff_id, 'staff_id'),
            ],
            'password' => [
                ...$passwordRules,
                'required_with:username',
            ],
        ]);
    }

    private function generatedUsername(MarketStaff $staff): string
    {
        $base = 'marketstaff_'.str_pad((string) $staff->staff_id, 4, '0', STR_PAD_LEFT);
        $username = $base;
        $suffix = 1;

        while (MarketStaff::query()->where('username', $username)->exists()) {
            $username = $base.'_'.$suffix;
            $suffix++;
        }

        return $username;
    }

    private function storeCredentials(
        MarketStaff $marketStaff,
        string $username,
        string $password
    ): void {
        $marketStaff->forceFill([
            'username' => mb_strtolower(trim($username)),
            'password_hash' => Hash::make($password),
            'must_change_password' => true,
        ])->save();
    }

    private function resetPassword(
        MarketStaff $marketStaff,
        string $password
    ): void {
        $marketStaff->forceFill([
            'password_hash' => Hash::make($password),
            'must_change_password' => true,
        ])->save();
    }

    // TRANSFER SELECTED BLOCKS, STALLS, AND AFFECTED VENDORS
    public function transferSelectedBlocks(
        Request $request,
        MarketStaff $marketStaff,
        MarketStaffAssignmentNotifier $assignmentNotifier,
        MarketStaffResponsibilityPreviewService $responsibilityPreview,
        MarketStaffResponsibilityTransferService $responsibilityTransfer
    ) {
        $data = $request->validate([
            'replacement_staff_id' => [
                'required',
                'integer',
                'exists:market_staff,staff_id',
            ],

            'selected_blocks' => [
                'required',
                'array',
                'min:1',
            ],

            'selected_blocks.*' => [
                'required',
                'integer',
                'distinct',
                'between:1,255',
            ],
        ]);

        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        try {
            DB::transaction(function () use (
                $data,
                $marketStaff,
                $assignmentNotifier,
                $responsibilityPreview,
                $responsibilityTransfer,
                $request,
                $administrator
            ): void {

                $lockedStaff = $responsibilityTransfer->lockStaffAccounts([
                    (int) $marketStaff->staff_id,
                    (int) $data['replacement_staff_id'],
                ]);
                $originalStaff = $lockedStaff->get((int) $marketStaff->staff_id);
                $replacementStaff = $lockedStaff->get((int) $data['replacement_staff_id']);

                if (! $originalStaff || ! $replacementStaff) {
                    throw new \RuntimeException('The outgoing or replacement Staff account no longer exists.');
                }
                $previousStaffId = (int) $originalStaff->staff_id;
                $replacementStaffId = (int) $replacementStaff->staff_id;

                $selectedBlocks = array_map(
                    'intval',
                    $data['selected_blocks']
                );

                if ($originalStaff->status !== 'Active') {
                    throw new \Exception(
                        'Only Active staff members can transfer selected blocks.'
                    );
                }

                if (! $replacementStaff->isEligibleForResponsibilities()) {
                    throw new \Exception(
                        'The destination Staff member must be Active and complete account activation.'
                    );
                }

                if ($originalStaff->staff_id == $replacementStaff->staff_id) {
                    throw new \Exception(
                        'Please select a different destination staff member.'
                    );
                }

                $preflight = $responsibilityPreview->preview($originalStaff, true);

                // VERIFY SELECTED BLOCK ASSIGNMENTS.
                $blockAssignments = DB::table('market_staff_blocks')
                    ->where('staff_id', $originalStaff->staff_id)
                    ->whereIn('block_number', $selectedBlocks)
                    ->lockForUpdate()
                    ->get(['id', 'block_number']);
                $assignedBlocks = $blockAssignments
                    ->pluck('block_number')
                    ->map(fn ($number) => (int) $number)
                    ->all();

                if (count($assignedBlocks) !== count($selectedBlocks)) {
                    throw new \Exception(
                        'One or more selected blocks are not assigned to this staff member.'
                    );
                }

                // FIND REGISTERED STALLS IN THE SELECTED BLOCKS.
                // Map IDs use two-digit block numbers (01, 02, ..., 09).
                // Pad selected block numbers so they match the stored Map IDs.
                $paddedBlocks = array_map(
                    fn ($block) => str_pad((string) $block, 2, '0', STR_PAD_LEFT),
                    $selectedBlocks
                );

                $blockPattern = '^GF-BLOCK-('
                    .implode('|', $paddedBlocks)
                    .')-STALL-[0-9]+$';

                $candidateStallIds = Stall::query()
                    ->where('map_id', 'REGEXP', $blockPattern)
                    ->orderBy('stall_id')
                    ->pluck('stall_id')
                    ->map(fn ($stallId): int => (int) $stallId)
                    ->all();

                $selectedStallIds = $candidateStallIds;
                $selectedConflicts = $preflight['conflicts']
                    ->filter(fn (array $conflict): bool => in_array(
                        (int) $conflict['stall_id'],
                        $selectedStallIds,
                        true
                    ));
                if ($selectedConflicts->isNotEmpty()) {
                    throw new \RuntimeException(
                        $selectedConflicts->first()['reason']
                            .' Review the selected block responsibilities before transferring.'
                    );
                }

                $pendingRequests = ReservationRequest::query()
                    ->where('request_status', ReservationRequest::STATUS_PENDING)
                    ->whereHas('stallResponsibilities', function ($query) use (
                        $selectedStallIds,
                        $originalStaff
                    ): void {
                        $query->whereIn('stall_id', $selectedStallIds)
                            ->where('responsible_staff_id', $originalStaff->staff_id);
                    })
                    ->orderBy('request_id')
                    ->lockForUpdate()
                    ->get(['request_id', 'staff_id']);
                $requestResponsibilities = ReservationRequestStall::query()
                    ->whereIn('request_id', $pendingRequests->pluck('request_id'))
                    ->whereIn('stall_id', $selectedStallIds)
                    ->where('responsible_staff_id', $originalStaff->staff_id)
                    ->orderBy('request_id')
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get();
                $requestResponsibilities->load('request');

                $unfinalizedReservations = Reservation::query()
                    ->where(function ($query): void {
                        $query->whereNull('contract_finalization_status')
                            ->orWhere(
                                'contract_finalization_status',
                                '!=',
                                Reservation::CONTRACT_FINALIZED
                            );
                    })
                    ->whereHas('stallResponsibilities', function ($query) use (
                        $selectedStallIds,
                        $originalStaff
                    ): void {
                        $query->whereIn('stall_id', $selectedStallIds)
                            ->where('responsible_staff_id', $originalStaff->staff_id);
                    })
                    ->orderBy('reservation_id')
                    ->lockForUpdate()
                    ->get(['reservation_id']);
                $reservationResponsibilities = ReservationStall::query()
                    ->whereIn(
                        'reservation_id',
                        $unfinalizedReservations->pluck('reservation_id')
                    )
                    ->whereIn('stall_id', $selectedStallIds)
                    ->where('responsible_staff_id', $originalStaff->staff_id)
                    ->orderBy('reservation_id')
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get();
                $hasSelectedOutgoingResponsibility = function ($query) use (
                    $selectedStallIds,
                    $previousStaffId
                ): void {
                    $query->whereIn('stall_id', $selectedStallIds)
                        ->where('responsible_staff_id', $previousStaffId);
                };
                $delinquencyCases = DelinquencyCase::query()
                    ->where('case_status', '!=', 'Resolved')
                    ->where('operational_staff_id', $previousStaffId)
                    ->where(function ($query) use (
                        $hasSelectedOutgoingResponsibility
                    ): void {
                        $query->whereHas(
                            'reservation.stallResponsibilities',
                            $hasSelectedOutgoingResponsibility
                        )->orWhereHas(
                            'installment.schedule.reservation.stallResponsibilities',
                            $hasSelectedOutgoingResponsibility
                        );
                    })
                    ->orderBy('case_id')
                    ->lockForUpdate()
                    ->get();

                $installmentIds = $delinquencyCases
                    ->pluck('installment_id')
                    ->filter()
                    ->map(fn ($installmentId): int => (int) $installmentId)
                    ->unique()
                    ->values();
                $installmentItems = $installmentIds->isEmpty()
                    ? collect()
                    : DB::table('installment_schedule_items')
                        ->whereIn('installment_id', $installmentIds)
                        ->orderBy('installment_id')
                        ->lockForUpdate()
                        ->get(['installment_id', 'schedule_id'])
                        ->keyBy('installment_id');
                $scheduleIds = $installmentItems
                    ->pluck('schedule_id')
                    ->unique()
                    ->values();
                $installmentSchedules = $scheduleIds->isEmpty()
                    ? collect()
                    : DB::table('installment_schedule')
                        ->whereIn('schedule_id', $scheduleIds)
                        ->orderBy('schedule_id')
                        ->lockForUpdate()
                        ->get(['schedule_id', 'reservation_id'])
                        ->keyBy('schedule_id');

                foreach ($delinquencyCases as $case) {
                    if ($case->installment_id === null) {
                        continue;
                    }

                    $installment = $installmentItems->get((int) $case->installment_id);
                    $schedule = $installment
                        ? $installmentSchedules->get((int) $installment->schedule_id)
                        : null;

                    if (
                        ! $schedule
                        || (int) $schedule->reservation_id !== (int) $case->reservation_id
                    ) {
                        throw new \RuntimeException(
                            "Delinquency case {$case->code} has inconsistent reservation and installment links. Resolve it before transferring selected blocks."
                        );
                    }
                }

                $caseReservationIds = $delinquencyCases
                    ->pluck('reservation_id')
                    ->map(fn ($reservationId): int => (int) $reservationId)
                    ->unique()
                    ->values();
                $caseStallResponsibilities = $caseReservationIds->isEmpty()
                    ? collect()
                    : ReservationStall::query()
                        ->whereIn('reservation_id', $caseReservationIds)
                        ->orderBy('reservation_id')
                        ->orderBy('stall_id')
                        ->lockForUpdate()
                        ->get()
                        ->groupBy('reservation_id');

                foreach ($delinquencyCases as $case) {
                    $caseResponsibilities = $caseStallResponsibilities->get(
                        (int) $case->reservation_id,
                        collect()
                    );
                    $hasSelectedResponsibility = $caseResponsibilities->contains(
                        fn (ReservationStall $row): bool =>
                            (int) $row->responsible_staff_id === $previousStaffId
                            && in_array((int) $row->stall_id, $selectedStallIds, true)
                    );

                    if (! $hasSelectedResponsibility) {
                        throw new \RuntimeException(
                            "Delinquency case {$case->code} changed during transfer. Refresh the page and retry."
                        );
                    }

                    $hasUnselectedResponsibility = $caseResponsibilities->contains(
                        fn (ReservationStall $row): bool =>
                            ! in_array((int) $row->stall_id, $selectedStallIds, true)
                    );
                    if ($hasUnselectedResponsibility) {
                        throw new \RuntimeException(
                            "Delinquency case {$case->code} spans selected and unselected reservation-stall responsibilities. Select all related blocks together or resolve the case assignment separately before retrying."
                        );
                    }
                }

                $selectedStalls = Stall::query()
                    ->whereIn('stall_id', $candidateStallIds)
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get();
                $currentStallIds = Stall::query()
                    ->where('map_id', 'REGEXP', $blockPattern)
                    ->orderBy('stall_id')
                    ->pluck('stall_id')
                    ->map(fn ($stallId): int => (int) $stallId)
                    ->all();

                if ($candidateStallIds !== $currentStallIds) {
                    throw new \RuntimeException(
                        'Selected stalls changed during transfer. Refresh the page and retry.'
                    );
                }

                $currentPendingRequestIds = ReservationRequest::query()
                    ->where('request_status', ReservationRequest::STATUS_PENDING)
                    ->whereHas('stallResponsibilities', function ($query) use (
                        $currentStallIds,
                        $originalStaff
                    ): void {
                        $query->whereIn('stall_id', $currentStallIds)
                            ->where('responsible_staff_id', $originalStaff->staff_id);
                    })
                    ->orderBy('request_id')
                    ->pluck('request_id')
                    ->map(fn ($requestId): int => (int) $requestId)
                    ->all();
                $lockedPendingRequestIds = $pendingRequests
                    ->pluck('request_id')
                    ->map(fn ($requestId): int => (int) $requestId)
                    ->all();
                $currentUnfinalizedReservationIds = Reservation::query()
                    ->where(function ($query): void {
                        $query->whereNull('contract_finalization_status')
                            ->orWhere(
                                'contract_finalization_status',
                                '!=',
                                Reservation::CONTRACT_FINALIZED
                            );
                    })
                    ->whereHas('stallResponsibilities', function ($query) use (
                        $currentStallIds,
                        $originalStaff
                    ): void {
                        $query->whereIn('stall_id', $currentStallIds)
                            ->where('responsible_staff_id', $originalStaff->staff_id);
                    })
                    ->orderBy('reservation_id')
                    ->pluck('reservation_id')
                    ->map(fn ($reservationId): int => (int) $reservationId)
                    ->all();
                $lockedUnfinalizedReservationIds = $unfinalizedReservations
                    ->pluck('reservation_id')
                    ->map(fn ($reservationId): int => (int) $reservationId)
                    ->all();

                if (
                    $lockedPendingRequestIds !== $currentPendingRequestIds
                    || $lockedUnfinalizedReservationIds !== $currentUnfinalizedReservationIds
                ) {
                    throw new \RuntimeException(
                        'Reservation responsibilities changed during transfer. Refresh the page and retry.'
                    );
                }

                // VERIFY THAT EVERY SELECTED STALL BELONGS TO ORIGINAL STAFF.
                foreach ($selectedStalls as $stall) {

                    if ($stall->staff_id != $originalStaff->staff_id) {
                        throw new \Exception(
                            "Stall {$stall->stall_number} has an inconsistent staff assignment. Please review it before transferring."
                        );
                    }
                }

                // FIND AFFECTED VENDORS THROUGH THEIR RESERVATIONS.
                $affectedVendorIds = [];

                if (! empty($selectedStallIds)) {

                    $affectedVendorIds = DB::table('reservation')
                        ->join(
                            'reservation_stall',
                            'reservation.reservation_id',
                            '=',
                            'reservation_stall.reservation_id'
                        )
                        ->whereIn(
                            'reservation_stall.stall_id',
                            $selectedStallIds
                        )
                        ->distinct()
                        ->pluck('reservation.vendor_id')
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();
                }

                $lockedAffectedVendors = collect();
                $vendorIdsToTransfer = [];

                foreach ($affectedVendorIds as $vendorId) {
                    $vendor = Vendor::query()
                        ->where('vendor_id', $vendorId)
                        ->lockForUpdate()
                        ->first();

                    if (! $vendor) {
                        continue;
                    }

                    $lockedAffectedVendors->push($vendor);

                    if ((int) $vendor->staff_id !== $previousStaffId) {
                        continue;
                    }

                    $vendorStalls = DB::table('reservation_stall')
                        ->join(
                            'reservation',
                            'reservation_stall.reservation_id',
                            '=',
                            'reservation.reservation_id'
                        )
                        ->join(
                            'stall',
                            'reservation_stall.stall_id',
                            '=',
                            'stall.stall_id'
                        )
                        ->where('reservation.vendor_id', $vendorId)
                        ->select(
                            'stall.stall_id',
                            'stall.stall_number',
                            'stall.map_id',
                            'stall.staff_id'
                        )
                        ->distinct()
                        ->get();
                    $canTransferVendor = true;

                    foreach ($vendorStalls as $vendorStall) {
                        if (! preg_match(
                            '/^GF-BLOCK-(\d+)-STALL-\d+$/',
                            $vendorStall->map_id,
                            $matches
                        )) {
                            $canTransferVendor = false;
                            break;
                        }

                        $vendorBlock = (int) $matches[1];

                        if (
                            (int) $vendorStall->staff_id !== $previousStaffId
                            || ! in_array($vendorBlock, $selectedBlocks, true)
                        ) {
                            $canTransferVendor = false;
                            break;
                        }
                    }

                    if ($canTransferVendor) {
                        $vendorIdsToTransfer[] = (int) $vendor->vendor_id;
                    }
                }

                // TRANSFER REGISTERED STALLS.
                $stallCount = 0;
                if (! empty($selectedStallIds)) {
                    $stallCount = Stall::query()
                        ->whereIn('stall_id', $selectedStallIds)
                        ->where('staff_id', $originalStaff->staff_id)
                        ->update([
                            'staff_id' => $replacementStaff->staff_id,
                        ]);
                }
                if ($stallCount !== $selectedStalls->count()) {
                    throw new \RuntimeException(
                        'Stall assignments changed during transfer. Refresh the page and retry.'
                    );
                }

                // TRANSFER AFFECTED VENDORS.
                if ($vendorIdsToTransfer !== []) {
                    $hasPendingVendorUpdate = DB::table('vendor_approval_requests')
                        ->whereIn('vendor_id', $vendorIdsToTransfer)
                        ->where('request_type', 'update')
                        ->where('status', 'Pending')
                        ->exists();
                    if ($hasPendingVendorUpdate) {
                        throw new \RuntimeException(
                            'Resolve pending vendor profile update requests before transferring their vendor assignment.'
                        );
                    }
                }

                $vendorCount = 0;
                if ($vendorIdsToTransfer !== []) {
                    $vendorCount = Vendor::query()
                        ->whereIn('vendor_id', $vendorIdsToTransfer)
                        ->where('staff_id', $originalStaff->staff_id)
                        ->update([
                            'staff_id' => $replacementStaff->staff_id,
                        ]);
                }
                if ($vendorCount !== count($vendorIdsToTransfer)) {
                    throw new \RuntimeException(
                        'Vendor assignments changed during transfer. Refresh the page and retry.'
                    );
                }
                $retainedVendorCount = $lockedAffectedVendors->count()
                    - count($vendorIdsToTransfer);

                // TRANSFER ONLY SELECTED BLOCK ASSIGNMENTS.
                $blockCount = DB::table('market_staff_blocks')
                    ->whereIn('id', $blockAssignments->pluck('id'))
                    ->where('staff_id', $previousStaffId)
                    ->update([
                        'staff_id' => $replacementStaffId,
                        'updated_at' => now(),
                    ]);
                if ($blockCount !== count($selectedBlocks)) {
                    throw new \RuntimeException(
                        'Block assignments changed during transfer. Refresh the page and retry.'
                    );
                }

                $transferredAt = now();
                foreach ($vendorIdsToTransfer as $vendorId) {
                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'vendor_assignment_transferred',
                        sprintf(
                            'Vendor #%d: assigned Market Staff changed from %s (ID #%d) to %s (ID #%d).',
                            $vendorId,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId
                        ),
                        $vendorId,
                        $transferredAt
                    );
                }

                foreach ($selectedStalls as $stall) {
                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'registered_stall_assignment_transferred',
                        sprintf(
                            'Registered stall #%d (%s): assigned Market Staff changed from %s (ID #%d) to %s (ID #%d).',
                            $stall->stall_id,
                            $stall->stall_number,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId
                        ),
                        (int) $stall->stall_id,
                        $transferredAt
                    );
                }

                foreach ($blockAssignments as $block) {
                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'market_staff_block_assignment_transferred',
                        sprintf(
                            'Block #%d (assignment #%d): assigned Market Staff changed from %s (ID #%d) to %s (ID #%d).',
                            $block->block_number,
                            $block->id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId
                        ),
                        (int) $block->id,
                        $transferredAt
                    );
                }

                foreach ($requestResponsibilities as $responsibility) {
                    $responsibilityTransfer->transferRequestStallResponsibility(
                        $request,
                        $administrator,
                        $responsibility,
                        $originalStaff,
                        $replacementStaff,
                        $transferredAt,
                        'A pending request responsibility changed during transfer.'
                    );
                }

                foreach ($reservationResponsibilities as $responsibility) {
                    $responsibilityTransfer->transferReservationStallResponsibility(
                        $request,
                        $administrator,
                        $responsibility,
                        $originalStaff,
                        $replacementStaff,
                        $transferredAt,
                        'A reservation responsibility changed during transfer.'
                    );
                }

                foreach ($delinquencyCases as $case) {
                    $updated = DB::table('delinquency_cases')
                        ->where('case_id', $case->case_id)
                        ->where('case_status', '!=', 'Resolved')
                        ->where('operational_staff_id', $previousStaffId)
                        ->update(['operational_staff_id' => $replacementStaffId]);
                    if ($updated !== 1) {
                        throw new \RuntimeException(
                            "Delinquency case {$case->code} changed during transfer."
                        );
                    }

                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'delinquency_operational_assignment_transferred',
                        "{$case->code} operational Market Staff assignment changed from "
                            ."{$originalStaff->full_name} (ID #{$previousStaffId}) to "
                            ."{$replacementStaff->full_name} (ID #{$replacementStaffId}). "
                            .'Finalized reservation responsibility and case history were unchanged.',
                        (int) $case->case_id,
                        now()
                    );
                }

                sort($selectedBlocks);
                $blockSummary = implode(', ', $selectedBlocks);
                $summary = sprintf(
                    'Blocks %s; %d stall(s) and %d vendor(s) transferred; %d affected vendor assignment(s) retained; %d pending request-stall responsibility(ies), %d unfinalized reservation-stall responsibility(ies), and %d delinquency case(s) assigned.',
                    $blockSummary,
                    $stallCount,
                    $vendorCount,
                    $retainedVendorCount,
                    $requestResponsibilities->count(),
                    $reservationResponsibilities->count(),
                    $delinquencyCases->count()
                );
                $responsibilityTransfer->recordTransferAudit(
                    $request,
                    $administrator,
                    'market_staff_selected_block_responsibilities_transferred',
                    sprintf(
                        'Selected block responsibility transfer completed at %s. Outgoing Market Staff: %s (ID #%d). Replacement Market Staff: %s (ID #%d). Affected vendor IDs: [%s]. Transferred vendor IDs: [%s]. Stall IDs: [%s]. Block IDs: [%s]. Pending request/stall pairs: [%s]. Unfinalized reservation/stall pairs: [%s]. %s',
                        $transferredAt->format('Y-m-d H:i:s'),
                        $originalStaff->full_name,
                        $previousStaffId,
                        $replacementStaff->full_name,
                        $replacementStaffId,
                        implode(', ', $affectedVendorIds),
                        implode(', ', $vendorIdsToTransfer),
                        implode(', ', $selectedStallIds),
                        $blockAssignments->pluck('id')->implode(', '),
                        $requestResponsibilities
                            ->map(fn (ReservationRequestStall $responsibility): string => "{$responsibility->request_id}/{$responsibility->stall_id}")
                            ->implode(', '),
                        $reservationResponsibilities
                            ->map(fn (ReservationStall $responsibility): string => "{$responsibility->reservation_id}/{$responsibility->stall_id}")
                            ->implode(', '),
                        $summary
                    ),
                    $previousStaffId,
                    $transferredAt
                );

                $assignmentNotifier->afterCommit([
                    [
                        'staff_id' => $previousStaffId,
                        'notification' => new MarketStaffNotification(
                            eventType: 'assignment.selected_blocks.transferred_away',
                            title: 'Selected block assignments transferred',
                            message: "You transferred {$summary} The assignments were received by {$replacementStaff->full_name}.",
                            displayReference: 'Selected block transfer',
                        ),
                    ],
                    [
                        'staff_id' => $replacementStaffId,
                        'notification' => new MarketStaffNotification(
                            eventType: 'assignment.selected_blocks.received',
                            title: 'Selected block assignments received',
                            message: "You received {$summary} The assignments were transferred by {$originalStaff->full_name}.",
                            displayReference: 'Selected block transfer',
                        ),
                    ],
                ]);

                // Both staff members remain Active.
            }, 3);

        } catch (\Exception $e) {
            return back()
                ->withInput()
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.market-staff.show', $marketStaff)
            ->with(
                'success',
                'Selected blocks, their registered stalls, and their affected vendors have been transferred successfully. Both staff members remain Active.'
            );
    }

    // TRANSFER ALL RESPONSIBILITIES AND DEACTIVATE ORIGINAL STAFF
    public function transferResponsibilities(
        Request $request,
        MarketStaff $marketStaff,
        MarketStaffAssignmentNotifier $assignmentNotifier,
        MarketStaffActivationService $activation,
        MarketStaffResponsibilityPreviewService $responsibilityPreview,
        MarketStaffResponsibilityTransferService $responsibilityTransfer
    ) {
        $data = $request->validate([
            'replacement_staff_id' => [
                'required',
                'integer',
                'exists:market_staff,staff_id',
            ],
            'block_replacements' => ['sometimes', 'array'],
            'block_replacements.*' => [
                'nullable',
                'integer',
                'exists:market_staff,staff_id',
            ],
            'delinquency_replacements' => ['sometimes', 'array'],
            'delinquency_replacements.*' => [
                'nullable',
                'integer',
                'exists:market_staff,staff_id',
            ],
        ]);

        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        try {
            $summary = DB::transaction(function () use (
                $request,
                $data,
                $marketStaff,
                $administrator,
                $assignmentNotifier,
                $activation,
                $responsibilityPreview,
                $responsibilityTransfer
            ): string {
                $replacementIds = collect([
                    $data['replacement_staff_id'],
                    ...array_values($data['block_replacements'] ?? []),
                    ...array_values($data['delinquency_replacements'] ?? []),
                ])->filter(fn ($id): bool => $id !== null && $id !== '')
                    ->map(fn ($id): int => (int) $id)
                    ->unique()
                    ->sort()
                    ->values();
                $lockedStaff = $responsibilityTransfer->lockStaffAccounts(
                    [...$replacementIds->all(), (int) $marketStaff->staff_id]
                );
                $originalStaff = $lockedStaff->get((int) $marketStaff->staff_id);
                $replacementStaffId = (int) $data['replacement_staff_id'];
                $replacementStaff = $lockedStaff->get($replacementStaffId);
                $replacementStaffById = $lockedStaff->filter(
                    fn (MarketStaff $candidate): bool =>
                        (int) $candidate->staff_id !== (int) $marketStaff->staff_id
                );

                if (! $originalStaff || ! $replacementStaff) {
                    throw new \RuntimeException('The outgoing or replacement Staff account no longer exists.');
                }

                if ($originalStaff->status !== 'Active') {
                    throw new \RuntimeException(
                        'Only active staff members can transfer responsibilities.'
                    );
                }
                if ($replacementStaffId === (int) $marketStaff->staff_id) {
                    throw new \RuntimeException(
                        'Please select a different replacement staff member.'
                    );
                }

                foreach ($replacementStaffById as $candidate) {
                    if (! $candidate->isEligibleForResponsibilities()) {
                        throw new \RuntimeException(
                            'Every replacement Staff member must be Active and complete account activation.'
                        );
                    }
                }

                $previousStaffId = (int) $originalStaff->staff_id;
                $replacementStaffId = (int) $replacementStaff->staff_id;

                $registeredStallIds = Stall::query()
                    ->where('staff_id', $previousStaffId)
                    ->orderBy('stall_id')
                    ->pluck('stall_id')
                    ->map(fn ($stallId): int => (int) $stallId);

                $blocks = DB::table('market_staff_blocks')
                    ->where('staff_id', $previousStaffId)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id', 'block_number']);
                $assignedBlockNumbers = $blocks
                    ->pluck('block_number')
                    ->map(fn ($block): int => (int) $block)
                    ->all();
                $requestedBlockNumbers = array_map(
                    'intval',
                    array_keys($data['block_replacements'] ?? [])
                );
                if (array_diff($requestedBlockNumbers, $assignedBlockNumbers) !== []) {
                    throw new \RuntimeException(
                        'A replacement was selected for a block that is not assigned to this staff member.'
                    );
                }
                $blockReplacementIds = [];
                foreach ($blocks as $block) {
                    $blockNumber = (int) $block->block_number;
                    $selectedReplacementId = $data['block_replacements'][(string) $blockNumber]
                        ?? $data['block_replacements'][$blockNumber]
                        ?? $replacementStaffId;
                    if ($selectedReplacementId === null || $selectedReplacementId === '') {
                        $selectedReplacementId = $replacementStaffId;
                    }
                    $selectedReplacementId = (int) $selectedReplacementId;
                    if (
                        ! $lockedStaff->get($selectedReplacementId)
                        || $selectedReplacementId === $previousStaffId
                    ) {
                        throw new \RuntimeException(
                            "Block #{$blockNumber} must be assigned to an eligible replacement staff member."
                        );
                    }
                    $blockReplacementIds[$blockNumber] = $selectedReplacementId;
                }

                $preview = $responsibilityPreview->preview($originalStaff, true);
                if ($preview['pending_vendor_approval_requests']->isNotEmpty()) {
                    throw new \RuntimeException(
                        'Resolve all pending vendor approval requests through the Market Admin approval workflow before full staff deactivation.'
                    );
                }
                if ($preview['conflicts']->isNotEmpty()) {
                    throw new \RuntimeException(
                        $preview['conflicts']->first()['reason']
                            .' Review the assignment before transferring responsibilities.'
                    );
                }
                if (! $activation->invalidateForDeactivation($originalStaff)) {
                    throw new \RuntimeException(
                        'This staff member’s activation email is still being delivered. Try transferring responsibilities after delivery completes.'
                    );
                }

                $pendingRequests = ReservationRequest::query()
                    ->where('request_status', ReservationRequest::STATUS_PENDING)
                    ->whereHas(
                        'stallResponsibilities',
                        fn ($query) => $query->where(
                            'responsible_staff_id',
                            $previousStaffId
                        )
                    )
                    ->orderBy('request_id')
                    ->lockForUpdate()
                    ->get(['request_id', 'staff_id']);
                $pendingRequestIds = $pendingRequests->pluck('request_id');
                $requestResponsibilities = ReservationRequestStall::query()
                    ->whereIn('request_id', $pendingRequestIds)
                    ->where('responsible_staff_id', $previousStaffId)
                    ->orderBy('request_id')
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get();
                $requestResponsibilities->load('request');

                $unfinalizedReservations = Reservation::query()
                    ->where(function ($query): void {
                        $query->whereNull('contract_finalization_status')
                            ->orWhere(
                                'contract_finalization_status',
                                '!=',
                                Reservation::CONTRACT_FINALIZED
                            );
                    })
                    ->whereHas(
                        'stallResponsibilities',
                        fn ($query) => $query->where(
                            'responsible_staff_id',
                            $previousStaffId
                        )
                    )
                    ->orderBy('reservation_id')
                    ->lockForUpdate()
                    ->get(['reservation_id']);
                $unfinalizedReservationIds = $unfinalizedReservations
                    ->pluck('reservation_id');
                $reservationResponsibilities = ReservationStall::query()
                    ->whereIn('reservation_id', $unfinalizedReservationIds)
                    ->where('responsible_staff_id', $previousStaffId)
                    ->orderBy('reservation_id')
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get();

                $vendors = Vendor::query()
                    ->where('staff_id', $previousStaffId)
                    ->orderBy('vendor_id')
                    ->lockForUpdate()
                    ->get(['vendor_id', 'staff_id']);
                $responsibilityStallIds = $requestResponsibilities
                    ->pluck('stall_id')
                    ->merge($reservationResponsibilities->pluck('stall_id'))
                    ->unique();
                $lockedStalls = Stall::query()
                    ->whereIn(
                        'stall_id',
                        $registeredStallIds
                            ->merge($responsibilityStallIds)
                            ->unique()
                    )
                    ->orderBy('stall_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('stall_id');

                foreach ($responsibilityStallIds as $stallId) {
                    $stall = $lockedStalls->get((int) $stallId);

                    if (
                        ! $stall
                        || ! in_array(
                            (int) $stall->staff_id,
                            array_merge([$previousStaffId], $replacementStaffById->keys()->map('intval')->all()),
                            true
                        )
                    ) {
                        throw new \RuntimeException(
                            "Stall #{$stallId} has a conflicting Market Staff assignment. No responsibilities were transferred."
                        );
                    }
                }

                $vendorRecipientIds = [];
                foreach ($vendors as $vendor) {
                    $vendorStallIds = DB::table('reservation_stall')
                        ->join(
                            'reservation',
                            'reservation.reservation_id',
                            '=',
                            'reservation_stall.reservation_id'
                        )
                        ->join('stall', 'stall.stall_id', '=', 'reservation_stall.stall_id')
                        ->where('reservation.vendor_id', $vendor->vendor_id)
                        ->where('stall.staff_id', $previousStaffId)
                        ->distinct()
                        ->pluck('stall.stall_id');
                    $targets = $vendorStallIds
                        ->map(fn ($stallId): int => $this->replacementForStall(
                            $lockedStalls->get((int) $stallId),
                            $blockReplacementIds,
                            $replacementStaffId
                        ))
                        ->unique()
                        ->values();

                    if ($targets->count() > 1) {
                        throw new \RuntimeException(
                            "Vendor #{$vendor->vendor_id} has stalls allocated to multiple replacements. Keep all of one vendor’s stalls with one replacement."
                        );
                    }
                    $vendorRecipientIds[(int) $vendor->vendor_id] = (int) ($targets->first() ?? $replacementStaffId);
                }

                $vendorCount = 0;
                foreach ($vendors as $vendor) {
                    $targetId = $vendorRecipientIds[(int) $vendor->vendor_id];
                    $updated = Vendor::query()
                        ->where('vendor_id', $vendor->vendor_id)
                        ->where('staff_id', $previousStaffId)
                        ->update(['staff_id' => $targetId]);
                    if ($updated !== 1) {
                        throw new \RuntimeException('Vendor assignments changed during transfer. No responsibilities were transferred.');
                    }
                    $vendorCount += $updated;
                }

                $stallIdsToTransfer = $lockedStalls
                    ->where('staff_id', $previousStaffId)
                    ->pluck('stall_id');
                $stallCount = 0;
                foreach ($stallIdsToTransfer as $stallId) {
                    $stall = $lockedStalls->get((int) $stallId);
                    $targetId = $this->replacementForStall(
                        $stall,
                        $blockReplacementIds,
                        $replacementStaffId
                    );
                    $updated = Stall::query()
                        ->where('stall_id', $stallId)
                        ->where('staff_id', $previousStaffId)
                        ->update(['staff_id' => $targetId]);
                    if ($updated !== 1) {
                        throw new \RuntimeException('Stall assignments changed during transfer. No responsibilities were transferred.');
                    }
                    $stallCount += $updated;
                }

                $blockCount = 0;
                foreach ($blocks as $block) {
                    $targetId = $blockReplacementIds[(int) $block->block_number];
                    $updated = DB::table('market_staff_blocks')
                        ->where('id', $block->id)
                        ->where('staff_id', $previousStaffId)
                        ->update([
                            'staff_id' => $targetId,
                            'updated_at' => now(),
                        ]);
                    if ($updated !== 1) {
                        throw new \RuntimeException('Block assignments changed during transfer. No responsibilities were transferred.');
                    }
                    $blockCount += $updated;
                }

                $transferredAt = now();
                foreach ($vendors as $vendor) {
                    $target = $lockedStaff->get(
                        $vendorRecipientIds[(int) $vendor->vendor_id]
                    );
                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'vendor_assignment_transferred',
                        sprintf(
                            'Vendor #%d: assigned Market Staff changed from %s (ID #%d) to %s (ID #%d).',
                            $vendor->vendor_id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $target->full_name,
                            $target->staff_id
                        ),
                        (int) $vendor->vendor_id,
                        $transferredAt
                    );
                }

                foreach ($stallIdsToTransfer as $stallId) {
                    $stall = $lockedStalls->get((int) $stallId);
                    $target = $lockedStaff->get($this->replacementForStall(
                        $stall,
                        $blockReplacementIds,
                        $replacementStaffId
                    ));
                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'registered_stall_assignment_transferred',
                        sprintf(
                            'Registered stall #%d (%s): assigned Market Staff changed from %s (ID #%d) to %s (ID #%d).',
                            $stall->stall_id,
                            $stall->stall_number,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $target->full_name,
                            $target->staff_id
                        ),
                        (int) $stall->stall_id,
                        $transferredAt
                    );
                }

                foreach ($blocks as $block) {
                    $target = $lockedStaff->get(
                        $blockReplacementIds[(int) $block->block_number]
                    );
                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'market_staff_block_assignment_transferred',
                        sprintf(
                            'Block #%d (assignment #%d): assigned Market Staff changed from %s (ID #%d) to %s (ID #%d).',
                            $block->block_number,
                            $block->id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $target->full_name,
                            $target->staff_id
                        ),
                        (int) $block->id,
                        $transferredAt
                    );
                }

                foreach ($requestResponsibilities as $responsibility) {
                    $targetId = $this->replacementForStall(
                        $lockedStalls->get((int) $responsibility->stall_id),
                        $blockReplacementIds,
                        $replacementStaffId
                    );
                    $target = $lockedStaff->get($targetId);
                    $stall = $lockedStalls->get((int) $responsibility->stall_id);
                    if (
                        ! $stall
                        || ! in_array((int) $stall->staff_id, [$previousStaffId, $targetId], true)
                    ) {
                        throw new \RuntimeException(
                            "Pending request #{$responsibility->request_id} has a conflicting stall allocation."
                        );
                    }
                    $responsibilityTransfer->transferRequestStallResponsibility(
                        $request,
                        $administrator,
                        $responsibility,
                        $originalStaff,
                        $target,
                        $transferredAt,
                        'A pending request responsibility changed during transfer. No responsibilities were transferred.'
                    );
                }

                foreach ($reservationResponsibilities as $responsibility) {
                    $targetId = $this->replacementForStall(
                        $lockedStalls->get((int) $responsibility->stall_id),
                        $blockReplacementIds,
                        $replacementStaffId
                    );
                    $target = $lockedStaff->get($targetId);
                    $stall = $lockedStalls->get((int) $responsibility->stall_id);
                    if (
                        ! $stall
                        || ! in_array((int) $stall->staff_id, [$previousStaffId, $targetId], true)
                    ) {
                        throw new \RuntimeException(
                            "Reservation #{$responsibility->reservation_id} has a conflicting stall allocation."
                        );
                    }
                    $responsibilityTransfer->transferReservationStallResponsibility(
                        $request,
                        $administrator,
                        $responsibility,
                        $originalStaff,
                        $target,
                        $transferredAt,
                        'A reservation responsibility changed during transfer. No responsibilities were transferred.'
                    );
                }

                $caseReplacementIds = $data['delinquency_replacements'] ?? [];
                $casesToReassign = $preview['unresolved_delinquency_cases'];
                $availableCaseIds = $casesToReassign
                    ->pluck('case_id')
                    ->map(fn ($caseId): string => (string) $caseId)
                    ->all();
                foreach (array_keys($caseReplacementIds) as $caseId) {
                    if (! in_array((string) $caseId, $availableCaseIds, true)) {
                        throw new \RuntimeException(
                            'A delinquency case assignment was submitted for a case that is not currently assigned to this staff member.'
                        );
                    }
                }

                $caseRecipientIds = [];
                foreach ($casesToReassign as $case) {
                    $caseId = (int) $case->case_id;
                    $submittedTarget = $caseReplacementIds[(string) $caseId]
                        ?? $caseReplacementIds[$caseId]
                        ?? null;
                    if ($submittedTarget !== null && $submittedTarget !== '') {
                        $targetId = (int) $submittedTarget;
                    } else {
                        $stallTargets = $case->reservation?->stallResponsibilities
                            ->filter(fn (ReservationStall $row): bool =>
                                (int) $row->responsible_staff_id === $previousStaffId
                            )
                            ->map(fn (ReservationStall $row): int => $this->replacementForStall(
                                $lockedStalls->get((int) $row->stall_id),
                                $blockReplacementIds,
                                $replacementStaffId
                            ))
                            ->unique()
                            ->values() ?? collect();
                        if ($stallTargets->count() > 1) {
                            throw new \RuntimeException(
                                "Delinquency case {$case->code} spans multiple replacement assignments. Select one operational assignee for the case."
                            );
                        }
                        $targetId = (int) ($stallTargets->first() ?? $replacementStaffId);
                    }

                    if (
                        ! $lockedStaff->get($targetId)
                        || $targetId === $previousStaffId
                    ) {
                        throw new \RuntimeException(
                            "Delinquency case {$case->code} must be assigned to an eligible replacement staff member."
                        );
                    }

                    $updated = DB::table('delinquency_cases')
                        ->where('case_id', $caseId)
                        ->where('case_status', '!=', 'Resolved')
                        ->where(function ($query) use ($previousStaffId): void {
                            $query->where('operational_staff_id', $previousStaffId)
                                ->orWhereNull('operational_staff_id');
                        })
                        ->update(['operational_staff_id' => $targetId]);
                    if ($updated !== 1) {
                        throw new \RuntimeException(
                            "Delinquency case {$case->code} changed during transfer. No responsibilities were transferred."
                        );
                    }

                    $caseRecipientIds[$caseId] = $targetId;
                    $target = $lockedStaff->get($targetId);
                    $responsibilityTransfer->recordTransferAudit(
                        $request,
                        $administrator,
                        'delinquency_operational_assignment_transferred',
                        sprintf(
                            '%s operational Market Staff assignment changed from %s (ID #%d) to %s (ID #%d). Finalized reservation responsibility and case history were unchanged.',
                            $case->code,
                            $case->operationalStaff?->full_name ?? $originalStaff->full_name,
                            $case->operational_staff_id ?? $previousStaffId,
                            $target->full_name,
                            $targetId
                        ),
                        $caseId,
                        $transferredAt
                    );
                }

                $summary = sprintf(
                    '%d vendor(s), %d stall(s), and %d block(s) transferred; %d pending request stall responsibility(ies), %d unfinalized reservation stall responsibility(ies), and %d delinquency case(s) assigned.',
                    $vendorCount,
                    $stallCount,
                    $blockCount,
                    $requestResponsibilities->count(),
                    $reservationResponsibilities->count(),
                    count($caseRecipientIds)
                );
                $replacementSummary = 'Replacement Market Staff: '
                    .$replacementStaffById
                        ->map(fn (MarketStaff $candidate): string => "{$candidate->full_name} (ID #{$candidate->staff_id}).")
                        ->implode(' Replacement Market Staff: ');
                $responsibilityTransfer->recordTransferAudit(
                    $request,
                    $administrator,
                    'market_staff_responsibilities_transferred',
                    sprintf(
                        'Responsibility transfer completed at %s. Outgoing Market Staff: %s (ID #%d). %s %s',
                        $transferredAt->format('Y-m-d H:i:s'),
                        $originalStaff->full_name,
                        $previousStaffId,
                        $summary,
                        $replacementSummary
                    ),
                    $previousStaffId,
                    $transferredAt
                );

                $originalStaff->update(['status' => 'Inactive']);
                $this->recordStatusAudit(
                    $request,
                    $originalStaff,
                    'Active',
                    'Inactive'
                );

                $notifications = [[
                    'staff_id' => $previousStaffId,
                    'notification' => new MarketStaffNotification(
                        eventType: 'assignment.full_transfer.transferred_away',
                        title: 'All responsibilities transferred',
                        message: "You transferred all responsibilities to {$replacementStaff->full_name}. {$summary}",
                        displayReference: 'Full responsibility transfer',
                    ),
                ]];
                foreach ($replacementStaffById as $targetId => $target) {
                    $notifications[] = [
                        'staff_id' => (int) $targetId,
                        'notification' => new MarketStaffNotification(
                            eventType: 'assignment.full_transfer.received',
                            title: 'All responsibilities received',
                            message: "You received responsibilities from {$originalStaff->full_name}. {$summary}",
                            displayReference: 'Full responsibility transfer',
                        ),
                    ];
                }
                $assignmentNotifier->afterCommit($notifications);

                return $summary;
            }, 3);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.market-staff.show', $marketStaff)
            ->with('success', $summary.' The previous staff member is now Inactive.');
    }

    private function recordStatusAudit(
        Request $request,
        MarketStaff $staff,
        string $previousStatus,
        string $newStatus
    ): void {
        $administrator = $request->attributes->get('administrator');
        abort_unless($administrator instanceof Administrator, 403);

        AuditLog::query()->create([
            'actor_type' => 'admin',
            'actor_id' => $administrator->admin_id,
            'actor_name' => trim($administrator->first_name.' '.$administrator->last_name),
            'action' => $newStatus === 'Active' ? 'staff_activated' : 'staff_deactivated',
            'module' => 'Market Staff Management',
            'description' => sprintf(
                'Changed Market Staff %s (ID #%d) from %s to %s.',
                $staff->full_name,
                $staff->staff_id,
                $previousStatus,
                $newStatus
            ),
            'affected_record_id' => (string) $staff->staff_id,
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);
    }

    /**
     * Resolve the operational recipient from the stall's existing block relationship.
     */
    private function replacementForStall(
        ?Stall $stall,
        array $blockReplacementIds,
        int $defaultReplacementId
    ): int {
        $blockNumber = $stall?->block_number;

        return $blockNumber !== null
            ? (int) ($blockReplacementIds[$blockNumber] ?? $defaultReplacementId)
            : $defaultReplacementId;
    }
}
