<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Content\ContentStore;

/**
 * Shared asset library — board/team file storage backed by the
 * `library` content collection plus real files under
 * storage/wasm/library (served at /wasm/library/*).
 *
 * Unlike per-user dashboard assets, library items are shared: any
 * authenticated member can upload, everyone can read via the public
 * content API, and deletes go through the collection slug route.
 *
 * Routes:
 *   POST /api/library/upload   multipart {file, title?, tags?, description?}
 *   GET  /api/library/assets   list library items (alias for the
 *                              public /api/content/library collection)
 */
final class LibraryApi
{
    use ApiResponses;

    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/markdown' => 'md',
        'application/zip' => 'zip',
        'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav',
        'audio/ogg' => 'ogg',
        'video/mp4' => 'mp4',
    ];

    private const KIND_BY_PREFIX = [
        'image/' => 'image',
        'audio/' => 'audio',
        'video/' => 'video',
    ];

    /** Uploads above this size are rejected before touching disk. */
    private const MAX_UPLOAD_BYTES = 64 * 1024 * 1024;

    public function __construct(
        private readonly ContentStore $store,
        private readonly string $storagePath,
    ) {}

    /** @return array{status: int, body: mixed}|null */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
        array $files = [],
    ): ?array {
        $rest = substr($path, strlen('/api/library'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/upload' && $method === 'POST') {
            return $this->upload($actor, $input, $files);
        }
        if ($rest === '/assets' && $method === 'GET') {
            return ['status' => 200, 'body' => ['assets' => $this->store->published('library')]];
        }

        return null;
    }

    /** @param  array<string, mixed>|null  $actor */
    private function upload(?array $actor, array $input, array $files): array
    {
        if ($actor === null) {
            return ['status' => 401, 'body' => ['error' => 'Authentication required.']];
        }

        $file = $files['file'] ?? null;
        if (! is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || empty($file['tmp_name']) || ! is_uploaded_file((string) $file['tmp_name'])) {
            return ['status' => 422, 'body' => ['error' => 'A valid file upload is required.']];
        }
        $tmp = (string) $file['tmp_name'];
        if ((int) ($file['size'] ?? 0) > self::MAX_UPLOAD_BYTES || filesize($tmp) > self::MAX_UPLOAD_BYTES) {
            return ['status' => 422, 'body' => ['error' => 'File too large — 64 MB maximum.']];
        }

        // Verify against the real bytes — the client-declared type is
        // attacker-controlled.
        $realMime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $mime = is_string($realMime) && $realMime !== '' ? $realMime : '';
        $ext = self::ALLOWED_MIMES[$mime] ?? null;
        if ($ext === null) {
            return ['status' => 422, 'body' => ['error' => 'Unsupported file type — images, audio, video, PDF, text and zip only.']];
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = pathinfo((string) ($file['name'] ?? 'upload'), PATHINFO_FILENAME);
        }

        $kind = 'document';
        foreach (self::KIND_BY_PREFIX as $prefix => $k) {
            if (str_starts_with($mime, $prefix)) {
                $kind = $k;
                break;
            }
        }

        $dir = rtrim($this->storagePath, '/').'/wasm/library';
        is_dir($dir) or mkdir($dir, 0755, true);

        $filename = 'lib-'.bin2hex(random_bytes(6)).'.'.$ext;
        $relPath = 'library/'.$filename;
        if (! move_uploaded_file((string) $file['tmp_name'], "{$dir}/{$filename}")) {
            return ['status' => 500, 'body' => ['error' => 'Could not store the file.']];
        }

        $tags = $input['tags'] ?? '';
        $item = [
            'title' => $title,
            'path' => '/wasm/'.$relPath,
            'filename' => (string) ($file['name'] ?? $filename),
            'kind' => $kind,
            'mime' => $mime,
            'size' => (int) ($file['size'] ?? 0),
            'tags' => is_array($tags) ? array_values($tags) : array_values(array_filter(array_map('trim', explode(',', (string) $tags)))),
            'description' => trim((string) ($input['description'] ?? '')),
            'status' => 'published',
            'by' => (int) ($actor['user_id'] ?? 0),
            'uploaded_at' => gmdate('c'),
        ];

        // Unique slug so repeat uploads of the same title don't collide.
        $slug = $this->slugify($title).'-'.substr(bin2hex(random_bytes(3)), 0, 6);
        $this->store->upsert('library', $item, $slug);
        $item['slug'] = $slug;

        return ['status' => 201, 'body' => ['asset' => $item]];
    }

    private function slugify(string $text): string
    {
        $slug = strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

        return trim($slug, '-') ?: 'asset';
    }
}
