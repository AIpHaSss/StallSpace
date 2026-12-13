<?php

namespace App\Console\Commands;

use App\Models\SuperAdmin;
use App\Rules\PasswordByteLimit;
use App\Support\SystemSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

class CreateSuperAdmin extends Command
{
    protected $signature = 'super-admin:create';

    protected $description = 'Interactively create a Super Administrator account';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('This command requires an interactive terminal.');

            return SymfonyCommand::FAILURE;
        }

        $account = [
            'first_name' => trim((string) $this->ask('First name')),
            'last_name' => trim((string) $this->ask('Last name')),
            'username' => trim((string) $this->ask('Username')),
        ];

        $accountValidator = Validator::make($account, [
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'username' => ['required', 'string', 'max:50', 'unique:super_admins,username'],
        ]);

        if ($accountValidator->fails()) {
            foreach ($accountValidator->errors()->all() as $error) {
                $this->error($error);
            }

            return SymfonyCommand::FAILURE;
        }

        $minimumPasswordLength = app(SystemSettings::class)->minimumPasswordLength();
        $password = $this->secret("Password (minimum {$minimumPasswordLength} characters)");
        $passwordConfirmation = $this->secret('Confirm password');

        if (! is_string($password) || ! is_string($passwordConfirmation)) {
            $this->error('A password and confirmation are required.');

            return SymfonyCommand::FAILURE;
        }

        $passwordValidator = Validator::make(['password' => $password], [
            'password' => [
                'required',
                'string',
                'min:'.$minimumPasswordLength,
                new PasswordByteLimit,
            ],
        ]);

        if ($passwordValidator->fails()) {
            foreach ($passwordValidator->errors()->all() as $error) {
                $this->error($error);
            }

            return SymfonyCommand::FAILURE;
        }

        if (! hash_equals($password, $passwordConfirmation)) {
            $this->error('Password confirmation does not match.');

            return SymfonyCommand::FAILURE;
        }

        $superAdmin = SuperAdmin::create([
            ...$account,
            'password_hash' => Hash::make($password),
            'is_active' => true,
        ]);

        $this->info("Super Administrator account created successfully. Login ID: {$superAdmin->loginId()}");

        return SymfonyCommand::SUCCESS;
    }
}
