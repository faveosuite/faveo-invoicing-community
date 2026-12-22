<?php

declare(strict_types=1);

namespace App\Services\Helpdesk;

use RuntimeException;

/**
 * A Helpdesk action that cannot be carried out, with the machine-readable code and HTTP status
 * the API answers with (422 "not actionable" by default).
 */
final class HelpdeskActionException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $data = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
