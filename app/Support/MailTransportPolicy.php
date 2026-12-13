<?php

namespace App\Support;

use Illuminate\Support\Env;
use RuntimeException;

final class MailTransportPolicy
{
    private const EXAMPLE_GMAIL_ADDRESS = 'your-stallspace-gmail-address@gmail.com';

    private const EXAMPLE_APP_PASSWORD = 'your-google-app-password';

    public function assertProductionConfiguration(?string $selectedMailer = null): void
    {
        if (! $this->isProductionDeployment()) {
            return;
        }

        if ($selectedMailer === null) {
            $selectedMailer = (string) config('mail.default');
            $this->assertDefaultSmtpMailer($selectedMailer);
            return;
        }

        if (
            $selectedMailer === ''
            || trim($selectedMailer) !== $selectedMailer
        ) {
            throw new RuntimeException(
                'Production mail requires a valid selected mailer identifier.'
            );
        }

        $this->assertSelectedMailer($selectedMailer);
    }

    private function assertDefaultSmtpMailer(string $mailer): void
    {
        if ($mailer !== 'smtp') {
            throw new RuntimeException(
                'Production mail must use configured Gmail SMTP with required STARTTLS on port 587.'
            );
        }

        $smtp = config('mail.mailers.smtp', []);
        $this->assertSmtpMailer($smtp);
    }

    private function assertSelectedMailer(string $mailer, array $path = []): void
    {
        if (in_array($mailer, $path, true)) {
            throw new RuntimeException(
                'Production mail configuration contains an invalid mailer cycle.'
            );
        }

        $path[] = $mailer;
        $configuration = config("mail.mailers.{$mailer}");
        if (! is_array($configuration)) {
            throw new RuntimeException(
                'Production mail requires a known selected mailer configuration.'
            );
        }

        $transport = $configuration['transport'] ?? null;
        if ($transport === 'smtp') {
            $this->assertSmtpMailer($configuration);
            return;
        }

        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $nested = $configuration['mailers'] ?? null;
            if (! is_array($nested) || $nested === []) {
                throw new RuntimeException(
                    'Production mail requires a valid nested mailer configuration.'
                );
            }

            foreach ($nested as $nestedMailer) {
                if (
                    ! is_string($nestedMailer)
                    || $nestedMailer === ''
                    || trim($nestedMailer) !== $nestedMailer
                ) {
                    throw new RuntimeException(
                        'Production mail requires valid nested mailer identifiers.'
                    );
                }

                $this->assertSelectedMailer($nestedMailer, $path);
            }

            return;
        }

        throw new RuntimeException(
            'Production mail requires an SMTP or valid Gmail SMTP mailer chain.'
        );
    }

    private function assertSmtpMailer(mixed $smtp): void
    {
        if (! is_array($smtp)) {
            throw new RuntimeException(
                'Production mail SMTP configuration is invalid.'
            );
        }

        $this->assertSmtpTimeout($smtp);

        $username = $smtp['username'] ?? null;
        $password = $smtp['password'] ?? null;
        $fromAddress = config('mail.from.address');
        $fromName = config('mail.from.name');

        if (
            ($smtp['transport'] ?? null) !== 'smtp'
            || $this->isFilled($smtp['url'] ?? null)
            || strtolower(trim((string) ($smtp['scheme'] ?? ''))) !== 'smtp'
            || strtolower(trim((string) ($smtp['host'] ?? ''))) !== 'smtp.gmail.com'
            || (int) ($smtp['port'] ?? 0) !== 587
            || ($smtp['require_tls'] ?? false) !== true
            || ! $this->isFilled($username)
            || filter_var($username, FILTER_VALIDATE_EMAIL) === false
            || $this->isExampleGmailAddress($username)
            || ! $this->isFilled($password)
            || $this->isExampleAppPassword($password)
            || ! is_string($fromAddress)
            || filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false
            || $this->isExampleGmailAddress($fromAddress)
            || strtolower($fromAddress) === 'hello@example.com'
            || ! is_string($fromName)
            || trim($fromName) === ''
        ) {
            throw new RuntimeException(
                'Production mail must use configured Gmail SMTP with required STARTTLS on port 587 and a valid sender address.'
            );
        }
    }

    public function assertMailerCanDeliverExternally(string $mailer): void
    {
        if ($this->usesNonDeliveringTransport($mailer)) {
            throw new RuntimeException('Email delivery cannot use the log or array mail transport.');
        }

        if ($this->isProductionDeployment()) {
            $this->assertMailerSmtpTimeouts($mailer);
        }
    }

    private function usesNonDeliveringTransport(string $mailer, array $visited = []): bool
    {
        if (in_array($mailer, $visited, true)) {
            throw new RuntimeException(
                'Production mail configuration contains an invalid mailer cycle.'
            );
        }

        $visited[] = $mailer;
        $configuration = config("mail.mailers.{$mailer}");

        if (! is_array($configuration) || ! is_string($configuration['transport'] ?? null)) {
            return true;
        }

        $transport = $configuration['transport'];
        if (in_array($transport, ['log', 'array'], true)) {
            return true;
        }

        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $nestedMailers = $configuration['mailers'] ?? [];
            if (! is_array($nestedMailers) || $nestedMailers === []) {
                return true;
            }

            foreach ($nestedMailers as $nestedMailer) {
                if (! is_string($nestedMailer) || $this->usesNonDeliveringTransport($nestedMailer, $visited)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function assertMailerSmtpTimeouts(string $mailer, array $path = []): void
    {
        $this->assertSelectedMailer($mailer, $path);
    }

    private function assertSmtpTimeout(mixed $smtp): void
    {
        if (! is_array($smtp)) {
            throw new RuntimeException('Production SMTP timeout configuration is invalid.');
        }

        $processTimeout = Env::get('MAIL_TIMEOUT');
        $resolvedTimeout = $smtp['timeout'] ?? null;

        $processValue = null;
        if (
            is_int($processTimeout)
            || (
                is_string($processTimeout)
                && preg_match('/\A\d+\z/', $processTimeout) === 1
            )
        ) {
            $processValue = (int) $processTimeout;
        }

        $resolvedValue = null;
        if (
            is_int($resolvedTimeout)
            || (
                is_string($resolvedTimeout)
                && preg_match('/\A\d+\z/', $resolvedTimeout) === 1
            )
        ) {
            $resolvedValue = (int) $resolvedTimeout;
        }

        if (
            $processValue === null
            || $processValue < 1
            || $processValue > 20
        ) {
            throw new RuntimeException(
                'Production mail requires MAIL_TIMEOUT to be a digits-only integer between 1 and 20.'
            );
        }

        if (
            $resolvedValue === null
            || $resolvedValue < 1
            || $resolvedValue > 20
        ) {
            throw new RuntimeException(
                'Production mail requires a valid resolved SMTP timeout between 1 and 20 seconds.'
            );
        }

        if ($processValue !== $resolvedValue) {
            throw new RuntimeException(
                'Production mail MAIL_TIMEOUT must agree with resolved Laravel configuration.'
            );
        }
    }

    private function isProductionDeployment(): bool
    {
        $processEnvironment = Env::get('APP_ENV');
        $processMarker = Env::get('STALLSPACE_PRODUCTION_DEPLOYMENT');

        return (
            is_string($processEnvironment)
            && strtolower(trim($processEnvironment)) === 'production'
        ) || (
            $processMarker === true
            || (is_string($processMarker) && strtolower(trim($processMarker)) === 'true')
        ) || (
            $processMarker !== null
            && $processMarker !== ''
            && $processMarker !== false
            && ! (
                is_string($processMarker)
                && strtolower(trim($processMarker)) === 'false'
            )
        );
    }

    private function isFilled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private function isExampleGmailAddress(mixed $value): bool
    {
        return is_string($value)
            && hash_equals(self::EXAMPLE_GMAIL_ADDRESS, strtolower(trim($value)));
    }

    private function isExampleAppPassword(mixed $value): bool
    {
        return is_string($value)
            && hash_equals(self::EXAMPLE_APP_PASSWORD, trim($value));
    }
}
