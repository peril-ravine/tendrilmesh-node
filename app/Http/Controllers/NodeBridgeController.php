<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response as ResponseFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Trellis\Node\Bootstrap;
use Trellis\Node\Http\Response as NodeResponse;

/**
 * Bridges Laravel HTTP requests into the Trellis node kernel.
 *
 * The node's domain logic (site definitions, content, auth, dashboard,
 * gossip, observability APIs) lives in the framework-agnostic
 * Trellis\Node\* services; this controller adapts Laravel requests to the
 * kernel's signature and converts its Response back to a Symfony one.
 * Laravel itself provides Reverb broadcasting, queues, and the artisan
 * toolchain around it.
 */
final class NodeBridgeController
{
    public function __invoke(Request $request, ?string $any = null)
    {
        $kernel = app(Bootstrap::class)->kernel;

        $path = '/'.ltrim($request->path(), '/');
        if ($path === '/') {
            $path = '/';
        }

        $authorization = $request->headers->get('authorization')
            ?? ($request->bearerToken() ? 'Bearer '.$request->bearerToken() : null);

        // Kernel expects $_FILES-shaped arrays; Symfony gives UploadedFile objects.
        $files = [];
        foreach ($request->files->all() as $key => $file) {
            $files[$key] = [
                'name' => $file->getClientOriginalName(),
                'type' => $file->getClientMimeType(),
                'tmp_name' => $file->getPathname(),
                'size' => $file->getSize(),
                'error' => $file->getError(),
            ];
        }

        // Control-plane proxy identity: the control app asserts the
        // caller's identity with an HMAC signature so dashboard users
        // can act in the village (membership, roles, vitals). Only
        // trusted when TRELLIS_VILLAGE_PROXY_SECRET is configured and
        // the signature verifies.
        $proxyActor = $this->proxyActor($request);

        $response = $kernel->handle(
            $request->method(),
            $path,
            $request->getContent(),
            $request->headers->get('host'),
            $request->query->all(),
            $request->headers->get('referer'),
            $authorization,
            $files,
            $request->ip(),
            $proxyActor,
        );

        return $this->toSymfony($response);
    }

    /**
     * Verify X-Village-Actor / X-Village-Sig headers from the control
     * proxy and return the claimed identity, or null.
     *
     * @return array{email?: string, name?: string, role?: string}|null
     */
    private function proxyActor(Request $request): ?array
    {
        $secret = (string) env('TRELLIS_VILLAGE_PROXY_SECRET', '');
        $encoded = $request->headers->get('x-village-actor');
        $sig = $request->headers->get('x-village-sig');
        if ($secret === '' || ! is_string($encoded) || ! is_string($sig)) {
            return null;
        }
        $expected = hash_hmac('sha256', $encoded, $secret);
        if (! hash_equals($expected, $sig)) {
            return null;
        }
        $claims = json_decode((string) base64_decode($encoded, true), true);

        return is_array($claims) ? $claims : null;
    }

    private function toSymfony(NodeResponse $response): mixed
    {
        $headers = ['Content-Type' => $response->contentType];

        if ($response->filePath !== null) {
            return new BinaryFileResponse($response->filePath, $response->status, $headers);
        }

        return ResponseFactory::make($response->body ?? '', $response->status, $headers);
    }
}
