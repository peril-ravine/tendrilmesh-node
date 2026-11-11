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
        http_response_code($this->status);
        header("Content-Type: {$this->contentType}");
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        $this->sendCorsHeaders();

        if ($this->filePath !== null) {
            header('Content-Length: '.filesize($this->filePath));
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
