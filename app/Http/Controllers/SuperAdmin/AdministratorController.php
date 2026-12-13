<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Administrator;
use App\Models\AuditLog;
use App\Rules\PasswordByteLimit;
use App\Support\AuditLogger;
use App\Support\GeneratedLoginId;
use App\Support\PortalNotificationService;
use App\Support\SystemSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AdministratorController extends Controller
{
    private const STATUS_MIGRATION_MESSAGE = 'Run php artisan migrate to enable administrator account status management.';

    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);
        $statusColumnAvailable = $this->hasStatusColumn();
        $columns = ['admin_id', 'first_name', 'last_name', 'username', 'created_at'];

        if ($statusColumnAvailable) {
            $columns[] = 'is_active';
        }

        $query = Administrator::query()->select($columns);
        $searchTerms = preg_split(
            '/\s+/',
            trim((string) ($filters['q'] ?? '')),
            -1,
            PREG_SPLIT_NO_EMPTY
        ) ?: [];

        foreach ($searchTerms as $term) {
            $query->where(function ($search) use ($term): void {
                $search->where('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%")
                    ->orWhere('username', 'like', "%{$term}%");

                $administratorId = GeneratedLoginId::parse($term, 'ADM');

                if ($administratorId !== null) {
                    $search->orWhere('admin_id', $administratorId);
                }
            });
        }

        if ($statusColumnAvailable && isset($filters['status'])) {
            $query->where('is_active', $filters['status'] === 'active');
        }

        return view('super-admin.administrators.index', [
            'administrators' => $query
                ->orderBy('admin_id')
                ->paginate(15)
                ->withQueryString(),
            'search' => trim((string) ($filters['q'] ?? '')),
            'status' => $statusColumnAvailable ? ($filters['status'] ?? '') : '',
            'statusColumnAvailable' => $statusColumnAvailable,
        ]);
    }

    public function create()
    {
        if (! $this->hasStatusColumn()) {
            return redirect()
                ->route('super-admin.administrators.index')
                ->with('error', self::STATUS_MIGRATION_MESSAGE);
        }

        return view('super-admin.administrators.form', [
            'administrator' => new Administrator,
            'isEditing' => false,
        ]);
    }

    public function store(
        Request $request,
        PortalNotificationService $notifications
    ) {
        if (! $this->hasStatusColumn()) {
            return redirect()
                ->route('super-admin.administrators.index')
                ->with('error', self::STATUS_MIGRATION_MESSAGE);
        }

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'username' => ['required', 'string', 'max:50', Rule::unique('administrator', 'username')],
            'password' => [
                'required',
                'confirmed',
                'max:255',
                new PasswordByteLimit,
                Password::min(app(SystemSettings::class)->minimumPasswordLength())
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ],
        ]);

        $administrator = new Administrator;
        $administrator->first_name = $data['first_name'];
        $administrator->last_name = $data['last_name'];
        $administrator->username = $data['username'];
        $administrator->password_hash = Hash::make($data['password']);
        $administrator->is_active = true;

        try {
            $administrator->save();
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages([
                'username' => 'This username is already in use.',
            ]);
        }

        AuditLogger::record(
            $request,
            'created',
            'Administrator Management',
            "Created Market Administrator account #{$administrator->admin_id}.",
            $administrator->admin_id
        );

        $this->notifySuperAdministrators(
            $notifications,
            $administrator,
            'administrator.account.created',
            'Market Administrator account created',
            "Market Administrator account #{$administrator->admin_id} for {$administrator->first_name} {$administrator->last_name} was created and activated.",
        );

        return redirect()
            ->route('super-admin.administrators.show', $administrator->admin_id)
            ->with('success', "Market Administrator account created successfully. Login ID: {$administrator->loginId()}");
    }

    public function show(int $administrator)
    {
        $statusColumnAvailable = $this->hasStatusColumn();
        $account = $this->findForDisplay($administrator, $statusColumnAvailable);
        $auditActivitiesAvailable = Schema::hasTable('audit_logs');
        $activities = $auditActivitiesAvailable
            ? AuditLog::query()
                ->select([
                    'audit_id',
                    'actor_type',
                    'actor_name',
                    'action',
                    'description',
                    'created_at',
                ])
                ->where(function ($query) use ($account): void {
                    $query->where(function ($management) use ($account): void {
                        $management->where('module', 'Administrator Management')
                            ->where('affected_record_id', (string) $account->admin_id);
                    })->orWhere(function ($authentication) use ($account): void {
                        $authentication->where('module', 'Authentication')
                            ->where('actor_type', 'admin')
                            ->where('actor_id', $account->admin_id);
                    });
                })
                ->orderByDesc('created_at')
                ->orderByDesc('audit_id')
                ->limit(10)
                ->get()
                ->map(static function (AuditLog $activity): array {
                    return [
                        'action' => $activity->action,
                        'actorName' => $activity->actor_name ?: 'Unknown actor',
                        'actorType' => match ($activity->actor_type) {
                            'super_admin' => 'Super Admin',
                            'admin' => 'Market Administrator',
                            'vendor' => 'Vendor',
                            default => 'Other',
                        },
                        'description' => $activity->description,
                        'createdAt' => $activity->created_at,
                    ];
                })
            : collect();

        return view('super-admin.administrators.show', [
            'administrator' => $account,
            'activities' => $activities,
            'auditActivitiesAvailable' => $auditActivitiesAvailable,
            'statusColumnAvailable' => $statusColumnAvailable,
        ]);
    }

    public function edit(int $administrator)
    {
        return view('super-admin.administrators.form', [
            'administrator' => $this->findForDisplay($administrator, false),
            'isEditing' => true,
        ]);
    }

    public function update(Request $request, int $administrator)
    {
        $account = Administrator::query()->findOrFail($administrator);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'username' => [
                'required',
                'string',
                'max:50',
                Rule::unique('administrator', 'username')->ignore($account->admin_id, 'admin_id'),
            ],
        ]);

        $account->first_name = $data['first_name'];
        $account->last_name = $data['last_name'];
        $account->username = $data['username'];

        try {
            $account->save();
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages([
                'username' => 'This username is already in use.',
            ]);
        }

        AuditLogger::record(
            $request,
            'updated',
            'Administrator Management',
            "Updated Market Administrator account #{$account->admin_id}.",
            $account->admin_id
        );

        return redirect()
            ->route('super-admin.administrators.show', $account->admin_id)
            ->with('success', 'Market Administrator profile updated successfully.');
    }

    public function updateStatus(
        Request $request,
        int $administrator,
        PortalNotificationService $notifications
    ) {
        if (! $this->hasStatusColumn()) {
            return redirect()
                ->route('super-admin.administrators.index')
                ->with('error', self::STATUS_MIGRATION_MESSAGE);
        }

        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);
        $account = Administrator::query()->findOrFail($administrator);
        $newStatus = (bool) $data['is_active'];

        if ($account->is_active === $newStatus) {
            return redirect()
                ->route('super-admin.administrators.show', $account->admin_id)
                ->with('success', 'The administrator account already has that status.');
        }

        $account->is_active = $newStatus;
        $account->save();

        $action = $newStatus ? 'activated' : 'deactivated';
        AuditLogger::record(
            $request,
            $action,
            'Administrator Management',
            ucfirst($action)." Market Administrator account #{$account->admin_id}.",
            $account->admin_id
        );

        $this->notifySuperAdministrators(
            $notifications,
            $account,
            'administrator.account.'.$action,
            "Market Administrator account {$action}",
            "Market Administrator account #{$account->admin_id} for {$account->first_name} {$account->last_name} was {$action}.",
        );

        return redirect()
            ->route('super-admin.administrators.show', $account->admin_id)
            ->with('success', "Market Administrator account {$action} successfully.");
    }

    public function editPassword(int $administrator)
    {
        return view('super-admin.administrators.password', [
            'administrator' => $this->findForDisplay($administrator, false),
        ]);
    }

    public function updatePassword(
        Request $request,
        int $administrator,
        PortalNotificationService $notifications
    ) {
        $account = Administrator::query()->findOrFail($administrator);
        $data = $request->validate([
            'password' => [
                'required',
                'confirmed',
                'max:255',
                new PasswordByteLimit,
                Password::min(app(SystemSettings::class)->minimumPasswordLength())
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ],
        ]);

        $account->password_hash = Hash::make($data['password']);
        $account->save();

        AuditLogger::record(
            $request,
            'password_reset',
            'Administrator Management',
            "Reset password for Market Administrator account #{$account->admin_id}.",
            $account->admin_id
        );

        $this->notifySuperAdministrators(
            $notifications,
            $account,
            'administrator.account.password_reset',
            'Market Administrator credentials reset',
            "Credentials were reset for Market Administrator account #{$account->admin_id} ({$account->first_name} {$account->last_name}) through an authorized process.",
        );

        return redirect()
            ->route('super-admin.administrators.show', $account->admin_id)
            ->with('success', 'Administrator password reset successfully.');
    }

    private function hasStatusColumn(): bool
    {
        return Schema::hasColumn('administrator', 'is_active');
    }

    private function findForDisplay(int $administratorId, bool $includeStatus): Administrator
    {
        $columns = ['admin_id', 'first_name', 'last_name', 'username', 'created_at'];

        if ($includeStatus) {
            $columns[] = 'is_active';
        }

        return Administrator::query()
            ->select($columns)
            ->findOrFail($administratorId);
    }

    private function notifySuperAdministrators(
        PortalNotificationService $notifications,
        Administrator $account,
        string $category,
        string $title,
        string $message
    ): void {
        $notifications->sendToActiveSuperAdministratorsAfterCommitSafely(
            category: $category,
            title: $title,
            message: $message,
            relatedRecordType: 'administrator',
            relatedRecordId: (int) $account->admin_id,
            destinationRoute: 'super-admin.administrators.show',
            destinationParameters: ['administrator' => (int) $account->admin_id],
            displayReference: "Administrator #{$account->admin_id}",
        );
    }
}
