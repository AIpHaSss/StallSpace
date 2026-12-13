<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\AuditLog;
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
use App\Support\AuditLogger;
use App\Support\MarketStaffAssignmentNotifier;
use App\Support\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
        MarketStaffActivationService $activation
    ) {
        $data = $this->validated($request, $marketStaff);
        $credentials = $this->validatedCredentials($request, $marketStaff);

        if (
            $marketStaff->status === 'Active' &&
            $data['status'] === 'Inactive'
        ) {
            return back()
                ->withInput()
                ->with(
                    'error',
                    'You must transfer this staff member’s responsibilities before deactivation.'
                );
        }

        $wasConfigured = $marketStaff->hasLoginCredentials();
        $setInitialCredentials = ! $wasConfigured && filled($credentials['username'] ?? null);
        $resetPassword = $wasConfigured && filled($credentials['password'] ?? null);

        $changes = DB::transaction(function () use (
            $marketStaff,
            $data,
            $credentials,
            $setInitialCredentials,
            $resetPassword,
            $activation
        ): array {
            $lockedStaff = MarketStaff::query()
                ->whereKey($marketStaff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedStaff->status === 'Active' && $data['status'] === 'Inactive') {
                return ['deactivation_blocked' => true];
            }

            $newEmail = array_key_exists('email', $data)
                ? $data['email']
                : $lockedStaff->email;
            $emailChanged = $lockedStaff->email !== $newEmail;
            $reactivated = $lockedStaff->status !== 'Active'
                && $data['status'] === 'Active';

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

            return [
                'deactivation_blocked' => false,
                'email_changed' => $emailChanged,
                'reactivated' => $reactivated,
            ];
        });

        if ($changes['deactivation_blocked']) {
            return back()
                ->withInput()
                ->with(
                    'error',
                    'You must transfer this staff member’s responsibilities before deactivation.'
                );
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
    public function show(MarketStaff $marketStaff)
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

        $assignedBlocks = DB::table('market_staff_blocks')
            ->where('staff_id', $marketStaff->staff_id)
            ->orderBy('block_number')
            ->pluck('block_number');

        $pendingRequestResponsibilityCount = DB::table('reservation_request_stall as request_stalls')
            ->join(
                'reservation_requests as requests',
                'requests.request_id',
                '=',
                'request_stalls.request_id'
            )
            ->where('request_stalls.responsible_staff_id', $marketStaff->staff_id)
            ->where('requests.request_status', ReservationRequest::STATUS_PENDING)
            ->count();

        $unfinalizedReservationResponsibilityCount = DB::table('reservation_stall as reservation_stalls')
            ->join(
                'reservation as reservations',
                'reservations.reservation_id',
                '=',
                'reservation_stalls.reservation_id'
            )
            ->where('reservation_stalls.responsible_staff_id', $marketStaff->staff_id)
            ->where(function ($query): void {
                $query->whereNull('reservations.contract_finalization_status')
                    ->orWhere(
                        'reservations.contract_finalization_status',
                        '!=',
                        Reservation::CONTRACT_FINALIZED
                    );
            })
            ->count();

        return view('admin.market-staff.show', [
            'staffMember' => $marketStaff,
            'activeStaff' => $activeStaff,
            'assignedBlocks' => $assignedBlocks,
            'pendingRequestResponsibilityCount' => $pendingRequestResponsibilityCount,
            'unfinalizedReservationResponsibilityCount' => $unfinalizedReservationResponsibilityCount,
        ]);
    }

    // ACTIVATE OR DEACTIVATE STAFF
    public function toggleStatus(
        MarketStaff $marketStaff,
        MarketStaffActivationService $activation
    ) {
        $shouldDeactivate = $marketStaff->status === 'Active';
        $result = DB::transaction(function () use (
            $marketStaff,
            $shouldDeactivate,
            $activation
        ): array {
            $lockedStaff = MarketStaff::query()
                ->where('staff_id', $marketStaff->staff_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($shouldDeactivate) {
                if ($lockedStaff->status !== 'Active') {
                    return ['action' => 'already_inactive', 'staff' => $lockedStaff];
                }

                $hasResponsibilities = $lockedStaff->vendors()->exists()
                    || $lockedStaff->stalls()->exists()
                    || DB::table('market_staff_blocks')
                        ->where('staff_id', $lockedStaff->staff_id)
                        ->exists()
                    || DB::table('reservation_request_stall as request_stalls')
                        ->join(
                            'reservation_requests as requests',
                            'requests.request_id',
                            '=',
                            'request_stalls.request_id'
                        )
                        ->where('request_stalls.responsible_staff_id', $lockedStaff->staff_id)
                        ->where('requests.request_status', ReservationRequest::STATUS_PENDING)
                        ->exists()
                    || DB::table('reservation_stall as reservation_stalls')
                        ->join(
                            'reservation as reservations',
                            'reservations.reservation_id',
                            '=',
                            'reservation_stalls.reservation_id'
                        )
                        ->where('reservation_stalls.responsible_staff_id', $lockedStaff->staff_id)
                        ->where(function ($query): void {
                            $query->whereNull('reservations.contract_finalization_status')
                                ->orWhere(
                                    'reservations.contract_finalization_status',
                                    '!=',
                                    Reservation::CONTRACT_FINALIZED
                                );
                        })
                        ->exists();

                if ($hasResponsibilities) {
                    return ['action' => 'blocked', 'staff' => $lockedStaff];
                }

                if (! $activation->invalidateForDeactivation($lockedStaff)) {
                    return ['action' => 'activation_email_in_progress', 'staff' => $lockedStaff];
                }

                $lockedStaff->update(['status' => 'Inactive']);

                return ['action' => 'deactivated', 'staff' => $lockedStaff];
            }

            if ($lockedStaff->status !== 'Inactive') {
                return ['action' => 'already_active', 'staff' => $lockedStaff];
            }

            $lockedStaff->update(['status' => 'Active']);

            return ['action' => 'activated', 'staff' => $lockedStaff];
        }, 3);

        $staffMember = $result['staff'];

        if ($result['action'] === 'blocked') {
            return redirect()
                ->route('admin.market-staff.show', $staffMember)
                ->with(
                    'error',
                    'Transfer this staff member’s vendors, stalls, blocks, pending reservation-request responsibilities, and unfinalized reservation responsibilities to an active replacement before deactivation.'
                );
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
        MarketStaffAssignmentNotifier $assignmentNotifier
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
                $request,
                $administrator
            ): void {

                $lockedStaff = MarketStaff::query()
                    ->whereIn('staff_id', [
                        (int) $marketStaff->staff_id,
                        (int) $data['replacement_staff_id'],
                    ])
                    ->orderBy('staff_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('staff_id');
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
                    $this->recordTransferAudit(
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
                    $this->recordTransferAudit(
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
                    $this->recordTransferAudit(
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
                    $updated = DB::table('reservation_request_stall')
                        ->where('request_id', $responsibility->request_id)
                        ->where('stall_id', $responsibility->stall_id)
                        ->where('responsible_staff_id', $previousStaffId)
                        ->update(['responsible_staff_id' => $replacementStaffId]);

                    if ($updated !== 1) {
                        throw new \RuntimeException(
                            'A pending request responsibility changed during transfer.'
                        );
                    }

                    $coordinatorId = $responsibility->request?->staff_id;
                    $this->recordTransferAudit(
                        $request,
                        $administrator,
                        'reservation_request_stall_responsibility_transferred',
                        sprintf(
                            'Pending request #%d, stall #%d: responsible Market Staff changed from %s (ID #%d) to %s (ID #%d). Original request coordinator remains %s.',
                            $responsibility->request_id,
                            $responsibility->stall_id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId,
                            $coordinatorId === null
                                ? 'unavailable'
                                : "Market Staff ID #{$coordinatorId}"
                        ),
                        (int) $responsibility->request_id,
                        $transferredAt
                    );
                }

                foreach ($reservationResponsibilities as $responsibility) {
                    $previousVerification = [
                        'status' => $responsibility->staff_verification_status,
                        'verified_by_id' => $responsibility->staff_verified_by_id,
                        'verified_by_name' => $responsibility->staff_verified_by_name,
                        'verified_at' => $responsibility->staff_verified_at,
                        'remarks' => $responsibility->staff_verification_remarks,
                    ];
                    $updated = DB::table('reservation_stall')
                        ->where('reservation_id', $responsibility->reservation_id)
                        ->where('stall_id', $responsibility->stall_id)
                        ->where('responsible_staff_id', $previousStaffId)
                        ->update([
                            'responsible_staff_id' => $replacementStaffId,
                            'staff_verification_status' => ReservationStall::VERIFICATION_PENDING,
                            'staff_verified_by_id' => null,
                            'staff_verified_by_name' => null,
                            'staff_verified_at' => null,
                            'staff_verification_remarks' => null,
                        ]);

                    if ($updated !== 1) {
                        throw new \RuntimeException(
                            'A reservation responsibility changed during transfer.'
                        );
                    }

                    $verificationSnapshot = json_encode(
                        $previousVerification,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    );
                    $this->recordTransferAudit(
                        $request,
                        $administrator,
                        'reservation_stall_responsibility_transferred',
                        sprintf(
                            'Reservation #%d, stall #%d: responsible Market Staff changed from %s (ID #%d) to %s (ID #%d). Previous verification snapshot: %s. Live verification reset to Pending.',
                            $responsibility->reservation_id,
                            $responsibility->stall_id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId,
                            $verificationSnapshot
                        ),
                        (int) $responsibility->reservation_id,
                        $transferredAt
                    );
                }

                sort($selectedBlocks);
                $blockSummary = implode(', ', $selectedBlocks);
                $summary = sprintf(
                    'Blocks %s; %d stall(s) and %d vendor(s) transferred; %d affected vendor assignment(s) retained; %d pending request-stall responsibility(ies) and %d unfinalized reservation-stall responsibility(ies) transferred.',
                    $blockSummary,
                    $stallCount,
                    $vendorCount,
                    $retainedVendorCount,
                    $requestResponsibilities->count(),
                    $reservationResponsibilities->count()
                );
                $this->recordTransferAudit(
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
        MarketStaffActivationService $activation
    ) {
        $data = $request->validate([
            'replacement_staff_id' => [
                'required',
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
                $activation
            ): string {
                $lockedStaff = MarketStaff::query()
                    ->whereIn('staff_id', [
                        (int) $marketStaff->staff_id,
                        (int) $data['replacement_staff_id'],
                    ])
                    ->orderBy('staff_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('staff_id');
                $originalStaff = $lockedStaff->get((int) $marketStaff->staff_id);
                $replacementStaff = $lockedStaff->get((int) $data['replacement_staff_id']);

                if (! $originalStaff || ! $replacementStaff) {
                    throw new \RuntimeException('The outgoing or replacement Staff account no longer exists.');
                }

                if ($originalStaff->status !== 'Active') {
                    throw new \RuntimeException(
                        'Only active staff members can transfer responsibilities.'
                    );
                }

                if (! $replacementStaff->isEligibleForResponsibilities()) {
                    throw new \RuntimeException(
                        'The replacement Staff member must be Active and complete account activation.'
                    );
                }

                if ((int) $originalStaff->staff_id === (int) $replacementStaff->staff_id) {
                    throw new \RuntimeException(
                        'Please select a different replacement staff member.'
                    );
                }

                if (! $activation->invalidateForDeactivation($originalStaff)) {
                    throw new \RuntimeException(
                        'This staff member’s activation email is still being delivered. Try transferring responsibilities after delivery completes.'
                    );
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
                            [$previousStaffId, $replacementStaffId],
                            true
                        )
                    ) {
                        throw new \RuntimeException(
                            "Stall #{$stallId} has a conflicting Market Staff assignment. No responsibilities were transferred."
                        );
                    }
                }

                $vendorIds = $vendors->pluck('vendor_id');
                $vendorCount = $vendorIds->isEmpty()
                    ? 0
                    : Vendor::query()
                        ->whereIn('vendor_id', $vendorIds)
                        ->where('staff_id', $previousStaffId)
                        ->update(['staff_id' => $replacementStaffId]);
                if ($vendorCount !== $vendors->count()) {
                    throw new \RuntimeException('Vendor assignments changed during transfer. No responsibilities were transferred.');
                }

                $stallIdsToTransfer = $lockedStalls
                    ->where('staff_id', $previousStaffId)
                    ->pluck('stall_id');
                $stallCount = $stallIdsToTransfer->isEmpty()
                    ? 0
                    : Stall::query()
                        ->whereIn('stall_id', $stallIdsToTransfer)
                        ->where('staff_id', $previousStaffId)
                        ->update(['staff_id' => $replacementStaffId]);
                if ($stallCount !== $stallIdsToTransfer->count()) {
                    throw new \RuntimeException('Stall assignments changed during transfer. No responsibilities were transferred.');
                }

                $blockCount = $blocks->isEmpty()
                    ? 0
                    : DB::table('market_staff_blocks')
                        ->whereIn('id', $blocks->pluck('id'))
                        ->where('staff_id', $previousStaffId)
                        ->update([
                            'staff_id' => $replacementStaffId,
                            'updated_at' => now(),
                        ]);
                if ($blockCount !== $blocks->count()) {
                    throw new \RuntimeException('Block assignments changed during transfer. No responsibilities were transferred.');
                }

                $transferredAt = now();
                foreach ($vendors as $vendor) {
                    $this->recordTransferAudit(
                        $request,
                        $administrator,
                        'vendor_assignment_transferred',
                        sprintf(
                            'Vendor #%d: assigned Market Staff changed from %s (ID #%d) to %s (ID #%d).',
                            $vendor->vendor_id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId
                        ),
                        (int) $vendor->vendor_id,
                        $transferredAt
                    );
                }

                foreach ($stallIdsToTransfer as $stallId) {
                    $stall = $lockedStalls->get((int) $stallId);
                    $this->recordTransferAudit(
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

                foreach ($blocks as $block) {
                    $this->recordTransferAudit(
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
                    $updated = DB::table('reservation_request_stall')
                        ->where('request_id', $responsibility->request_id)
                        ->where('stall_id', $responsibility->stall_id)
                        ->where('responsible_staff_id', $previousStaffId)
                        ->update(['responsible_staff_id' => $replacementStaffId]);

                    if ($updated !== 1) {
                        throw new \RuntimeException('A pending request responsibility changed during transfer. No responsibilities were transferred.');
                    }

                    $requestCoordinatorId = $responsibility->request?->staff_id;
                    $this->recordTransferAudit(
                        $request,
                        $administrator,
                        'reservation_request_stall_responsibility_transferred',
                        sprintf(
                            'Pending request #%d, stall #%d: responsible Market Staff changed from %s (ID #%d) to %s (ID #%d). Original request coordinator remains %s.',
                            $responsibility->request_id,
                            $responsibility->stall_id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId,
                            $requestCoordinatorId === null
                                ? 'unavailable'
                                : "Market Staff ID #{$requestCoordinatorId}"
                        ),
                        (int) $responsibility->request_id,
                        $transferredAt
                    );
                }

                foreach ($reservationResponsibilities as $responsibility) {
                    $previousVerification = [
                        'status' => $responsibility->staff_verification_status,
                        'verified_by_id' => $responsibility->staff_verified_by_id,
                        'verified_by_name' => $responsibility->staff_verified_by_name,
                        'verified_at' => $responsibility->staff_verified_at,
                        'remarks' => $responsibility->staff_verification_remarks,
                    ];
                    $updated = DB::table('reservation_stall')
                        ->where('reservation_id', $responsibility->reservation_id)
                        ->where('stall_id', $responsibility->stall_id)
                        ->where('responsible_staff_id', $previousStaffId)
                        ->update([
                            'responsible_staff_id' => $replacementStaffId,
                            'staff_verification_status' => ReservationStall::VERIFICATION_PENDING,
                            'staff_verified_by_id' => null,
                            'staff_verified_by_name' => null,
                            'staff_verified_at' => null,
                            'staff_verification_remarks' => null,
                        ]);

                    if ($updated !== 1) {
                        throw new \RuntimeException('A reservation responsibility changed during transfer. No responsibilities were transferred.');
                    }

                    $verificationSnapshot = json_encode(
                        $previousVerification,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    );
                    $this->recordTransferAudit(
                        $request,
                        $administrator,
                        'reservation_stall_responsibility_transferred',
                        sprintf(
                            'Reservation #%d, stall #%d: responsible Market Staff changed from %s (ID #%d) to %s (ID #%d). Previous verification snapshot: %s. Live verification reset to Pending.',
                            $responsibility->reservation_id,
                            $responsibility->stall_id,
                            $originalStaff->full_name,
                            $previousStaffId,
                            $replacementStaff->full_name,
                            $replacementStaffId,
                            $verificationSnapshot
                        ),
                        (int) $responsibility->reservation_id,
                        $transferredAt
                    );
                }

                $summary = sprintf(
                    '%d vendor(s), %d stall(s), and %d block(s) transferred; %d pending request stall responsibility(ies) and %d unfinalized reservation stall responsibility(ies) transferred.',
                    $vendorCount,
                    $stallCount,
                    $blockCount,
                    $requestResponsibilities->count(),
                    $reservationResponsibilities->count()
                );
                $this->recordTransferAudit(
                    $request,
                    $administrator,
                    'market_staff_responsibilities_transferred',
                    sprintf(
                        'Responsibility transfer completed at %s. Outgoing Market Staff: %s (ID #%d). Replacement Market Staff: %s (ID #%d). %s',
                        $transferredAt->format('Y-m-d H:i:s'),
                        $originalStaff->full_name,
                        $previousStaffId,
                        $replacementStaff->full_name,
                        $replacementStaffId,
                        $summary
                    ),
                    $previousStaffId,
                    $transferredAt
                );

                $originalStaff->update(['status' => 'Inactive']);

                $assignmentNotifier->afterCommit([
                    [
                        'staff_id' => $previousStaffId,
                        'notification' => new MarketStaffNotification(
                            eventType: 'assignment.full_transfer.transferred_away',
                            title: 'All responsibilities transferred',
                            message: "You transferred all responsibilities to {$replacementStaff->full_name}. {$summary}",
                            displayReference: 'Full responsibility transfer',
                        ),
                    ],
                    [
                        'staff_id' => $replacementStaffId,
                        'notification' => new MarketStaffNotification(
                            eventType: 'assignment.full_transfer.received',
                            title: 'All responsibilities received',
                            message: "You received all responsibilities from {$originalStaff->full_name}. {$summary}",
                            displayReference: 'Full responsibility transfer',
                        ),
                    ],
                ]);

                return $summary;
            }, 3);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.market-staff.show', $marketStaff)
            ->with('success', $summary.' The previous staff member is now Inactive.');
    }

    private function recordTransferAudit(
        Request $request,
        Administrator $administrator,
        string $action,
        string $description,
        int|string $affectedRecordId,
        Carbon $createdAt
    ): void {
        AuditLog::query()->create([
            'actor_type' => 'admin',
            'actor_id' => $administrator->admin_id,
            'actor_name' => trim($administrator->first_name.' '.$administrator->last_name),
            'action' => $action,
            'module' => 'Market Staff Responsibility Transfer',
            'description' => $description,
            'affected_record_id' => (string) $affectedRecordId,
            'ip_address' => $request->ip(),
            'created_at' => $createdAt,
        ]);
    }
}
