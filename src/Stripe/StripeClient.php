<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Stripe;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Thin read-only Stripe REST client (I.9 S1).
 *
 * Talks to api.stripe.com directly with a restricted key — no SDK
 * dependency. Pinned API version so response shapes can't drift under
 * us; cursor pagination (`starting_after`) is handled by all()/each().
 *
 * The client holds no key material of its own beyond what it's given
 * per construction; callers resolve the stored secret via
 * StripeApi/FieldEncryptor.
 */
final class StripeClient
{
    private const API_BASE = 'https://api.stripe.com';

    /**
     * Pinned Stripe API version. Bump deliberately — response shapes
     * (current_period_end vs items[].current_period_end etc.) change
     * between versions and the sync mappers depend on them.
     */
    private const API_VERSION = '2025-08-27.basil';

    public function __construct(
        private readonly Client $http,
        private readonly string $apiKey,
    ) {}

    /**
     * Raw request. GET params go in the query string; Stripe treats
     * form-encoded bodies and query params identically for reads.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws StripeApiException on transport or API errors
     */
    public function request(string $method, string $path, array $params = []): array
    {
        try {
            $options = [
                RequestOptions::HEADERS => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Stripe-Version' => self::API_VERSION,
                ],
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::TIMEOUT => 20,
            ];
            if (strtoupper($method) === 'GET') {
                $options[RequestOptions::QUERY] = $params;
            } else {
                $options[RequestOptions::FORM_PARAMS] = $params;
            }
            $response = $this->http->request($method, self::API_BASE.$path, $options);
        } catch (GuzzleException $e) {
            throw new StripeApiException('Stripe request failed: '.$e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($body)
                ? (string) ($body['error']['message'] ?? 'HTTP '.$status)
                : 'HTTP '.$status;
            throw new StripeApiException($message, $status);
        }

        return is_array($body) ? $body : [];
    }

    /**
     * One page of a list endpoint.
     *
     * @param  array<string, mixed>  $params
     * @return array{data: array<int, array<string, mixed>>, has_more: bool, next_cursor: ?string}
     */
    public function list(string $resource, array $params = [], ?string $startingAfter = null): array
    {
        if ($startingAfter !== null) {
            $params['starting_after'] = $startingAfter;
        }
        $params['limit'] = min(100, max(1, (int) ($params['limit'] ?? 100)));
        $body = $this->request('GET', '/v1/'.$resource, $params);
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $hasMore = (bool) ($body['has_more'] ?? false);
        $last = $data === [] ? null : end($data);

        return [
            'data' => array_values(array_filter($data, 'is_array')),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore && is_array($last) && isset($last['id'])
                ? (string) $last['id']
                : null,
        ];
    }

    /** Retrieve a single object (customers/{id}, prices/{id}, …). */
    public function retrieve(string $resource, string $id): array
    {
        return $this->request('GET', '/v1/'.$resource.'/'.rawurlencode($id));
    }

    /**
     * Iterate every item of a list endpoint across cursor pages.
     *
     * @param  array<string, mixed>  $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function all(string $resource, array $params = []): \Generator
    {
        $cursor = null;
        do {
            $page = $this->list($resource, $params, $cursor);
            foreach ($page['data'] as $item) {
                yield $item;
            }
            $cursor = $page['next_cursor'];
        } while ($page['has_more'] && $cursor !== null);
    }
}
