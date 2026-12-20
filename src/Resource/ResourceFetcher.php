<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Resource;

use TendrilMesh\Node\Gossip\GossipClient;

/**
 * W.6.1 replica-side fetch: pull a resource manifest + chunks from
 * a peer into the local ResourceStore. Every chunk is hash-verified
 * against the manifest before its blob is stored; completion
 * re-verifies the assembled whole-file hash. Resumable by
 * construction — chunks already 'have' locally are skipped, so a
 * re-run continues where an interrupted fetch left off.
 */
final class ResourceFetcher
{
    public function __construct(
        private readonly GossipClient $gossip,
        private readonly ResourceStore $store,
    ) {}

    /**
     * @param  array{claims: array<string, mixed>, issuer: string, sig: string}|null  $grant
     *                                                                                        W.7.3 read grant for non-public resources — attached to
     *                                                                                        every manifest/chunk probe.
     * @return array{ok: bool, resource_id?: string, status?: string, chunks_fetched?: int, chunks_total?: int, error?: string}
     */
    public function fetch(string $peerUrl, string $resourceId, ?array $grant = null): array
    {
        $probe = $this->gossip->requestResourceManifest($peerUrl, $resourceId, $grant);
        if (! $probe['ok']) {
            return ['ok' => false, 'error' => 'manifest:'.$probe['error']];
        }
        $manifest = $probe['manifest'];

        try {
            $id = $this->store->ingestManifest($manifest);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => 'manifest:'.$e->getMessage()];
        }
        if ($id !== $resourceId) {
            return ['ok' => false, 'error' => 'manifest:id_mismatch'];
        }

        $chunks = $manifest['chunks'] ?? [];
        $fetched = 0;
        foreach ($chunks as $want) {
            $index = (int) ($want['index'] ?? -1);
            // Resume: a verified local chunk needs no re-download.
            if ($this->store->chunkState($id, $index) === 'have') {
                continue;
            }
            $res = $this->gossip->requestResourceChunk($peerUrl, $id, $index, $grant);
            if (! $res['ok']) {
                return [
                    'ok' => false,
                    'resource_id' => $id,
                    'error' => "chunk {$index}:".$res['error'],
                    'chunks_fetched' => $fetched,
                    'chunks_total' => count($chunks),
                ];
            }
            $data = base64_decode((string) ($res['chunk']['data'] ?? ''), true);
            if ($data === false || ! $this->store->ingestChunk($id, $index, $data)) {
                return [
                    'ok' => false,
                    'resource_id' => $id,
                    'error' => "chunk {$index}:hash_mismatch",
                    'chunks_fetched' => $fetched,
                    'chunks_total' => count($chunks),
                ];
            }
            $fetched++;
        }

        $status = $this->store->completeIfReady($id);

        return [
            'ok' => $status === 'complete',
            'resource_id' => $id,
            'status' => $status,
            'chunks_fetched' => $fetched,
            'chunks_total' => count($chunks),
            'error' => $status === 'complete' ? null : 'incomplete_or_corrupt',
        ];
    }
}
