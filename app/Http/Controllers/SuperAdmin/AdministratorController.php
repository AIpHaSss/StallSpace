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
use App\Support\TemporaryPasswordGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AdministratorController extends Controller
{
    private const STATUS_MIGRATION_MESSAGE = 'Run php artisan migrate to enable administrator account status and temporary-password management.';

    private const GENERATED_USERNAME_PREFIX = 'marketadmin';

    private const USERNAME_GENERATION_ATTEMPTS = 5;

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
        if (! $this->hasRequiredCreationColumns()) {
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
        if (! $this->hasRequiredCreationColumns()) {
            return redirect()
                ->route('super-admin.administrators.index')
                ->with('error', self::STATUS_MIGRATION_MESSAGE);
        }

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
        ]);

        $minimumPasswordLength = app(SystemSettings::class)->minimumPasswordLength();
        $temporaryPassword = app(TemporaryPasswordGenerator::class)->generate($minimumPasswordLength);
        Validator::make(['password' => $temporaryPassword], [
            'password' => [
                'required',
                'string',
                'max:255',
                new PasswordByteLimit,
                Password::min($minimumPasswordLength)
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ],
        ])->validate();

        $administrator = $this->createAdministrator(
            $data,
            Hash::make($temporaryPassword)
        );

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

        return response()
            ->view('super-admin.administrators.created', [
                'credentials' => [
                    'administrator_id' => $administrator->admin_id,
                    'full_name' => "{$administrator->first_name} {$administrator->last_name}",
                    'login_id' => $administrator->loginId(),
                    'username' => $administrator->username,
                    'temporary_password' => $temporaryPassword,
                ],
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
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

    private function hasRequiredCreationColumns(): bool
    {
        return $this->hasStatusColumn()
            && Schema::hasColumn('administrator', 'must_change_password');
    }

    private function createAdministrator(array $profile, string $passwordHash): Administrator
    {
        for ($attempt = 0; $attempt < self::USERNAME_GENERATION_ATTEMPTS; $attempt++) {
            try {
                return DB::transaction(function () use ($profile, $passwordHash): Administrator {
                    $administrator = new Administrator;
                    $administrator->first_name = $profile['first_name'];
                    $administrator->last_name = $profile['last_name'];
                    $administrator->username = $this->nextGeneratedUsername();
                    $administrator->password_hash = $passwordHash;
                    $administrator->is_active = true;
                    $administrator->must_change_password = true;
                    $administrator->save();

                    return $administrator;
                });
            } catch (UniqueConstraintViolationException) {
                if ($attempt === self::USERNAME_GENERATION_ATTEMPTS - 1) {
                    throw ValidationException::withMessages([
                        'account' => 'A unique generated username could not be allocated. Please try again.',
                    ]);
                }
            }
        }

        throw new \LogicException('Username generation attempts were exhausted.');
    }

    private function nextGeneratedUsername(): string
    {
        $highestSuffix = 0;
        $existingUsernames = Administrator::query()
            ->where('username', 'like', self::GENERATED_USERNAME_PREFIX.'%')
            ->pluck('username');

        foreach ($existingUsernames as $username) {
            if (
                preg_match(
                    '/^'.preg_quote(self::GENERATED_USERNAME_PREFIX, '/').'([0-9]+)$/iD',
                    $username,
                    $matches
                ) !== 1
            ) {
                continue;
            }

            $suffix = ltrim($matches[1], '0');
            $maximum = (string) PHP_INT_MAX;

            if (
                $suffix === ''
                || strlen($suffix) > strlen($maximum)
                || (strlen($suffix) === strlen($maximum) && strcmp($suffix, $maximum) > 0)
            ) {
                continue;
            }

            $highestSuffix = max($highestSuffix, (int) $suffix);
        }

        do {
            $highestSuffix++;
            $username = self::GENERATED_USERNAME_PREFIX
                .str_pad((string) $highestSuffix, 4, '0', STR_PAD_LEFT);
        } while (Administrator::query()->where('username', $username)->exists());

        return $username;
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
