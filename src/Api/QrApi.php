<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\EpsWriter;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\SvgWriter;
use TendrilMesh\Node\Content\ContentStore;

/**
 * QR generation — admin-only PNG endpoint for printable codes
 * (merch, subscriptions, links in physical media).
 *
 * Routes:
 *   GET /api/admin/qr?text=...&size=...&dark=...&light=...&format=...
 *     → svg (default, vector — best for print) | png | eps
 *     (size 64–1024px, default 256; colors as RRGGBB hex)
 */
final class QrApi
{
    public function __construct(
        private readonly ContentStore $store,
    ) {}

    /** @return array{status: int, body: mixed}|array{bytes: string, contentType: string}|null */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
    ): ?array {
        if ($path !== '/api/admin/qr') {
            return null;
        }
        if ($method !== 'GET') {
            return ['status' => 405, 'body' => ['error' => 'Method not allowed']];
        }
        $role = $actor['role'] ?? '';
        if (! in_array($role, ['admin', 'superAdmin'], true)) {
            return ['status' => 403, 'body' => ['error' => 'Admin only']];
        }

        $text = trim((string) ($query['text'] ?? ''));
        if ($text === '' || strlen($text) > 2000) {
            return ['status' => 422, 'body' => ['error' => 'text (1–2000 chars) is required']];
        }

        $size = max(64, min(1024, (int) ($query['size'] ?? 256)));
        $dark = $this->hexColor($query['dark'] ?? '000000');
        $light = $this->hexColor($query['light'] ?? 'FFFFFF');

        $qr = new QrCode(
            data: $text,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $size,
            margin: max(0, (int) ($query['margin'] ?? 10)),
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            foregroundColor: $dark,
            backgroundColor: $light,
        );

        $format = strtolower((string) ($query['format'] ?? 'svg'));
        $writer = match ($format) {
            'png' => new PngWriter,
            'eps' => new EpsWriter,
            default => new SvgWriter,
        };
        $contentType = match ($format) {
            'png' => 'image/png',
            'eps' => 'application/postscript',
            default => 'image/svg+xml',
        };

        try {
            $bytes = $writer->write($qr)->getString();
        } catch (\Throwable $e) {
            return ['status' => 422, 'body' => ['error' => 'QR render failed: '.$e->getMessage()]];
        }

        return ['bytes' => $bytes, 'contentType' => $contentType];
    }

    private function hexColor(mixed $value): Color
    {
        $hex = preg_replace('/[^0-9a-fA-F]/', '', (string) $value) ?? '';
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (strlen($hex) !== 6) {
            $hex = '000000';
        }

        return new Color(
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2)),
        );
    }
}
