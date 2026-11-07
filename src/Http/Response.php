<?php

declare(strict_types=1);

namespace Trellis\Node\Http;

/**
 * Tiny value object for an HTTP response — either a JSON body or a file stream.
 */
final class Response
{
    private function __construct(
        public readonly int $status,
        public readonly string $contentType,
        public readonly ?string $body,
        public readonly ?string $filePath,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function json(array $data, int $status = 200): self
    {
        return new self($status, 'application/json', json_encode($data, JSON_THROW_ON_ERROR), null);
    }

    public static function file(string $path, string $contentType): self
    {
        return new self(200, $contentType, null, $path);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, 'text/html; charset=utf-8', $html, null);
    }

    public function send(): void
    {
        http_response_code($this->status);
        header("Content-Type: {$this->contentType}");

        if ($this->filePath !== null) {
            header('Content-Length: '.filesize($this->filePath));
            readfile($this->filePath);

            return;
        }

        echo $this->body;
    }
}
