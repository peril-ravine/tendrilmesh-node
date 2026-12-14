<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response as ResponseFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use TendrilMesh\Node\Bootstrap;
use TendrilMesh\Node\Http\ProxyIdentity;
use TendrilMesh\Node\Http\Response as NodeResponse;

/**
 * Bridges Laravel HTTP requests into the TendrilMesh node kernel.
 *
 * The node's domain logic (site definitions, content, auth, dashboard,
 * gossip, observability APIs) lives in the framework-agnostic
 * TendrilMesh\Node\* services; this controller adapts Laravel requests to the
 * kernel's signature and converts its Response back to a Symfony one.
 * Laravel itself provides Reverb broadcasting, queues, and the artisan
 * toolchain around it.
 */
final class NodeBridgeController
{
    public function __invoke(Request $request, ?string $any = null)
    {
        // PHP's SAPI advertises its version in X-Powered-By — free recon.
        header_remove('X-Powered-By');

        $app = app(Bootstrap::class);
        $kernel = $app->kernel;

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
        // trusted when TENDRILMESH_VILLAGE_PROXY_SECRET is configured and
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
        return ProxyIdentity::verify(
            $request->headers->get('x-village-actor'),
            $request->headers->get('x-village-sig'),
            (string) ($app->config->proxySecret ?? ''),
        );
    }

    private function toSymfony(NodeResponse $response): mixed
    {
        $headers = ['Content-Type' => $response->contentType]
            + $response->headers;

        // Stealth sites mark every response noindex — the kernel sets
        // this as a static because it applies regardless of response
        // type (HTML shell, JSON API, static file).
        if (($robots = NodeResponse::robotsTag()) !== null) {
            $headers['X-Robots-Tag'] = $robots;
        }

        if ($response->filePath !== null) {
            return new BinaryFileResponse($response->filePath, $response->status, $headers);
        }

        return ResponseFactory::make($response->body ?? '', $response->status, $headers);
    }
}
