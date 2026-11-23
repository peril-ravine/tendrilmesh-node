<?php

declare(strict_types=1);

namespace Trellis\Node\Http;

/**
 * Tiny value object for an HTTP response — either a JSON body or a file stream.
 */
final class Response
{
    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly int $status,
        public readonly string $contentType,
        public readonly ?string $body,
        public readonly ?string $filePath,
        public readonly bool $headOnly = false,
        public readonly array $headers = [],
    ) {}

    /**
     * @param  mixed  $data  Any json_encode-able value (arrays, stdClass trees)
     */
    public static function json(mixed $data, int $status = 200, bool $headOnly = false): self
    {
        return new self($status, 'application/json', json_encode($data, JSON_THROW_ON_ERROR), null, $headOnly);
    }

    /**
     * Raw binary body (generated images, archives) — not JSON, not a file.
     */
    public static function bytes(string $body, string $contentType, bool $headOnly = false): self
    {
        return new self(200, $contentType, $body, null, $headOnly);
    }

    public static function file(string $path, string $contentType, bool $headOnly = false): self
    {
        return new self(200, $contentType, null, $path, $headOnly);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function html(string $html, int $status = 200, bool $headOnly = false, array $headers = []): self
    {
        return new self($status, 'text/html; charset=utf-8', $html, null, $headOnly, $headers);
    }

    public function send(): void
    {
        // HTTP Range support (P11): progressive media playback/seeking.
        // Returns [start, end] inclusive byte offsets, false on
        // unsatisfiable range, null when no Range header.
        $range = null;
        $fileSize = $this->filePath !== null ? filesize($this->filePath) : 0;
        if ($this->filePath !== null && $fileSize > 0 && $this->status === 200
            && preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m) === 1
            && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                // Suffix range: last N bytes
                $n = (int) $m[2];
                $range = $n <= 0 ? false : [max(0, $fileSize - $n), $fileSize - 1];
            } else {
                $start = (int) $m[1];
                $end = $m[2] !== '' ? min((int) $m[2], $fileSize - 1) : $fileSize - 1;
                $range = $start > $end || $start >= $fileSize ? false : [$start, $end];
            }
        }

        http_response_code($range === false ? 416 : ($range !== null ? 206 : $this->status));
        header("Content-Type: {$this->contentType}");
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        $this->sendCorsHeaders();

        if ($this->filePath !== null) {
            if ($range === false) {
                header("Content-Range: bytes */{$fileSize}");
                header('Content-Length: 0');

                return;
            }
            if ($range !== null) {
                [$start, $end] = $range;
                header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
                header('Content-Length: '.($end - $start + 1));
                if (! $this->headOnly) {
                    $fp = fopen($this->filePath, 'rb');
                    if ($fp !== false) {
                        fseek($fp, $start);
                        $remaining = $end - $start + 1;
                        while ($remaining > 0 && ! feof($fp)) {
                            $chunk = fread($fp, min(65536, $remaining));
                            if ($chunk === false || $chunk === '') {
                                break;
                            }
                            echo $chunk;
                            $remaining -= strlen($chunk);
                        }
                        fclose($fp);
                    }
                }

                return;
            }
            header('Content-Length: '.$fileSize);
            if (! $this->headOnly) {
                readfile($this->filePath);
            }

            return;
        }

        if (! $this->headOnly) {
            echo $this->body;
        }
    }

    /**
     * The WASM frontend may be served from a different origin (e.g. a
     * preview proxy or a separate static host), so every response — including
     * errors — carries permissive CORS headers.
     */
    private function sendCorsHeaders(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-CSRF-TOKEN, Accept');
        header('Access-Control-Max-Age: 86400');
    }
}
