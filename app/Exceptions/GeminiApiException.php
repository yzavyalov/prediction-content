<?php

namespace App\Exceptions;

use RuntimeException;

class GeminiApiException extends RuntimeException
{
    public function __construct(
        private readonly int $httpStatus,
        private readonly ?int $retryAfter = null,
    ) {
        parent::__construct(
            sprintf(
                'Gemini API request failed with HTTP %d.',
                $httpStatus
            ),
            $httpStatus
        );
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function isBillingError(): bool
    {
        return $this->httpStatus === 402;
    }

    public function isRateLimitError(): bool
    {
        return $this->httpStatus === 429;
    }

    public function isOverloadError(): bool
    {
        return $this->httpStatus === 503;
    }

    public function isAuthenticationError(): bool
    {
        return in_array(
            $this->httpStatus,
            [401, 403],
            true
        );
    }

    public function isNotFound(): bool
    {
        return $this->httpStatus === 404;
    }

    public function isServerError(): bool
    {
        return $this->httpStatus >= 500
            && $this->httpStatus <= 599;
    }

    public function isRetryable(): bool
    {
        return in_array(
                $this->httpStatus,
                [408, 429],
                true
            ) || $this->isServerError();
    }
}
