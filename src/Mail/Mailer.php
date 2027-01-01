<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Mail;

use Symfony\Component\Mailer\Message\Email;
use Symfony\Component\Mailer\Transport\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Transactional mailer for node notifications (booking confirmations,
 * intake receipts, appointment reminders).
 *
 * Driver is env-driven so the provider decision stays a config change:
 *   MAIL_MAILER=log    — append rendered messages to storage/logs/mail.log
 *                        (default; safe for dev and tests)
 *   MAIL_MAILER=smtp  — send via SMTP using MAIL_HOST/PORT/USERNAME/
 *                        PASSWORD; any provider or the host's own SMTP
 *                        server works. STARTTLS is negotiated automatically;
 *                        set MAIL_SCHEME=ssl for implicit TLS.
 *   MAIL_MAILER=none  — drop messages (still returns true so callers
 *                        don't need a disabled-check)
 *
 * MAIL_FROM_ADDRESS / MAIL_FROM_NAME set the default sender.
 *
 * Delivery is best-effort: failures are logged, never thrown — a mail
 * outage must not fail a booking.
 */
final class Mailer
{
    private ?TransportInterface $transport = null;

    private bool $transportResolved = false;

    public function __construct(
        private readonly string $storagePath,
        private readonly ?string $fromAddress = null,
        private readonly ?string $fromName = null,
    ) {}

    public static function fromEnv(string $storagePath): self
    {
        $env = static fn (string $key): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: null;

        return new self(
            $storagePath,
            $env('MAIL_FROM_ADDRESS'),
            $env('MAIL_FROM_NAME'),
        );
    }

    private function driver(): string
    {
        $driver = $_ENV['MAIL_MAILER'] ?? $_SERVER['MAIL_MAILER'] ?? getenv('MAIL_MAILER') ?: 'log';

        return strtolower((string) $driver);
    }

    /**
     * Send an HTML email (plain-text alternative optional).
     *
     * @return bool true when the message was accepted by the driver
     */
    public function send(string $toEmail, string $toName, string $subject, string $html, ?string $text = null): bool
    {
        $toEmail = trim($toEmail);
        if ($toEmail === '' || ! filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return match ($this->driver()) {
            'none' => true,
            'smtp' => $this->sendSmtp($toEmail, $toName, $subject, $html, $text),
            default => $this->sendLog($toEmail, $toName, $subject, $html, $text),
        };
    }

    private function sendLog(string $toEmail, string $toName, string $subject, string $html, ?string $text): bool
    {
        $dir = rtrim($this->storagePath, '/').'/logs';
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $record = [
            'at' => gmdate('c'),
            'driver' => 'log',
            'to' => ['email' => $toEmail, 'name' => $toName],
            'subject' => $subject,
            'text' => $text,
            'html' => $html,
        ];
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        return file_put_contents($dir.'/mail.log', $line, FILE_APPEND | LOCK_EX) !== false;
    }

    private function sendSmtp(string $toEmail, string $toName, string $subject, string $html, ?string $text): bool
    {
        $env = static fn (string $key, string $default = ''): string => (string) ($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: $default);

        $host = $env('MAIL_HOST');
        if ($host === '') {
            error_log('Mailer: MAIL_MAILER=smtp but MAIL_HOST is empty — dropping message.');

            return false;
        }

        try {
            $transport = $this->smtpTransport($host, (int) $env('MAIL_PORT', '587'), $env('MAIL_SCHEME'));
            $username = $env('MAIL_USERNAME');
            $password = $env('MAIL_PASSWORD');
            if ($username !== '') {
                $transport->setUsername($username);
                $transport->setPassword($password);
            }

            $email = (new Email)
                ->from($this->fromAddress() ?? 'noreply@localhost', $this->fromName() ?? 'TendrilMesh')
                ->to($toEmail, $toName !== '' ? $toName : $toEmail)
                ->subject($subject)
                ->html($html);
            if ($text !== null && $text !== '') {
                $email->text($text);
            }

            (new \Symfony\Component\Mailer\Mailer($transport))->send($email);

            return true;
        } catch (\Throwable $e) {
            error_log('Mailer: SMTP send failed: '.$e->getMessage());

            return false;
        }
    }

    private function smtpTransport(string $host, int $port, string $scheme): EsmtpTransport
    {
        // EsmtpTransport negotiates STARTTLS automatically when the server
        // advertises it; MAIL_SCHEME=ssl switches to implicit TLS on connect.
        $transport = new EsmtpTransport($host, $port, strtolower($scheme) === 'ssl');
        $transport->setAutoTls(strtolower($scheme) !== 'ssl');

        return $transport;
    }

    private function fromAddress(): ?string
    {
        if ($this->fromAddress !== null && $this->fromAddress !== '') {
            return $this->fromAddress;
        }
        $env = static fn (string $key): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: null;

        return $env('MAIL_FROM_ADDRESS');
    }

    private function fromName(): ?string
    {
        if ($this->fromName !== null && $this->fromName !== '') {
            return $this->fromName;
        }
        $env = static fn (string $key): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: null;

        return $env('MAIL_FROM_NAME');
    }
}
