<?php

namespace App\Services;

use App\Models\Configuration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

class SmtpConfigService
{
    public static function encryptPassword(?string $plain): ?string
    {
        $trimmed = trim((string) $plain);
        if ($trimmed === '') {
            return null;
        }

        return Crypt::encryptString($trimmed);
    }

    public static function decryptPassword(?string $stored): ?string
    {
        if (empty($stored)) {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (\Throwable $e) {
            // Fallback in case a raw value was stored manually in DB
            return $stored;
        }
    }

    public static function applyFromConfiguration(?Configuration $config = null, bool $purgeMailer = false): bool
    {
        try {
            $config = $config ?? ConfigurationService::getConfig();
            if (!$config || empty($config->smtp_enabled)) {
                return false;
            }

            $host = trim((string) ($config->smtp_host ?? ''));
            $username = trim((string) ($config->smtp_username ?? ''));
            $password = self::decryptPassword($config->smtp_password ?? null);

            if ($host === '' || $username === '' || empty($password)) {
                return false;
            }

            $port = (int) ($config->smtp_port ?: 587);
            $encryption = trim((string) ($config->smtp_encryption ?? 'tls'));
            if ($encryption === '' || strtolower($encryption) === 'none' || strtolower($encryption) === 'null') {
                $encryption = null;
            }

            $fromAddress = trim((string) ($config->smtp_from_address ?? '')) ?: $username;
            $fromName = trim((string) ($config->smtp_from_name ?? '')) ?: config('mail.from.name', config('app.name', 'JSPOS'));

            self::applyRuntimeConfig([
                'host' => $host,
                'port' => $port,
                'encryption' => $encryption,
                'username' => $username,
                'password' => $password,
                'from_address' => $fromAddress,
                'from_name' => $fromName,
            ], $purgeMailer);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function applyRuntimeConfig(array $settings, bool $purgeMailer = true): void
    {
        $encryption = $settings['encryption'] ?? 'tls';
        if (is_string($encryption) && in_array(strtolower(trim($encryption)), ['', 'none', 'null'], true)) {
            $encryption = null;
        }

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => trim((string) ($settings['host'] ?? '')),
            'mail.mailers.smtp.port' => (int) ($settings['port'] ?? 587),
            'mail.mailers.smtp.encryption' => $encryption,
            'mail.mailers.smtp.username' => trim((string) ($settings['username'] ?? '')),
            'mail.mailers.smtp.password' => (string) ($settings['password'] ?? ''),
            'mail.from.address' => trim((string) ($settings['from_address'] ?? $settings['username'] ?? '')),
            'mail.from.name' => trim((string) ($settings['from_name'] ?? config('mail.from.name', 'JSPOS'))),
        ]);

        if ($purgeMailer) {
            try {
                Mail::purge('smtp');
            } catch (\Throwable $e) {
                // Ignore if mailer wasn't resolved yet
            }
        }
    }
}
