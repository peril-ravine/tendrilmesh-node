<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Stripe;

use RuntimeException;

/** Stripe API or transport failure with the upstream status preserved. */
final class StripeApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
