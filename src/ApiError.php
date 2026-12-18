<?php

declare(strict_types=1);

namespace Sooquna;

/** The API refused a request, or couldn't be reached (status 0). */
class ApiError extends \RuntimeException
{
    /**
     * @param list<array{field?: string, code?: string, message?: string}> $errors what's wrong with each field
     * @param array<string, mixed>|null $data what a GraphQL answer still had
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $errors = [],
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }

    /** Too many requests: slow down. */
    public function throttled(): bool
    {
        return $this->status === 429 || $this->errorCode === 'THROTTLED';
    }
}
