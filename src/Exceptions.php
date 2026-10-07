<?php

declare(strict_types=1);

namespace Cpfhub;

/**
 * Base error. getStatus() is the HTTP status (0 for timeouts and network errors).
 */
class CpfhubException extends \RuntimeException
{
    private int $status;
    private ?int $retryAfter;
    /** @var mixed */
    private $responseBody;

    /** @param mixed $responseBody */
    public function __construct(string $message, int $status = 0, ?int $retryAfter = null, $responseBody = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
        $this->status = $status;
        $this->retryAfter = $retryAfter;
        $this->responseBody = $responseBody;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** Seconds to wait, from the Retry-After header (429). */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    /** @return mixed Parsed response body, when there is one. */
    public function getResponseBody()
    {
        return $this->responseBody;
    }

    /** @param mixed $body */
    public static function fromStatus(int $status, string $message, ?int $retryAfter, $body): self
    {
        switch ($status) {
            case 400: return new BadRequestException($message, $status, $retryAfter, $body);
            case 401: return new AuthenticationException($message, $status, $retryAfter, $body);
            case 403: return new ForbiddenException($message, $status, $retryAfter, $body);
            case 404: return new NotFoundException($message, $status, $retryAfter, $body);
            case 422: return new UnprocessableEntityException($message, $status, $retryAfter, $body);
            case 429: return new RateLimitException($message, $status, $retryAfter, $body);
        }
        return $status >= 500
            ? new ServerException($message, $status, $retryAfter, $body)
            : new self($message, $status, $retryAfter, $body);
    }
}

/** 400: invalid input. */
class BadRequestException extends CpfhubException {}

/** 401: missing, invalid or inactive API key. */
class AuthenticationException extends CpfhubException {}

/** 403: out of credits on a plan without overage (e.g. Free), or account inactive. */
class ForbiddenException extends CpfhubException {}

/** 404: CPF (or bulk job) not found. Not billed. */
class NotFoundException extends CpfhubException {}

/** 422: wrong check digit, or Receita Federal refused the real-time lookup (e.g. birth date mismatch). Not billed. */
class UnprocessableEntityException extends CpfhubException {}

/** 429: rate limit. Wait getRetryAfter() seconds. Not billed. */
class RateLimitException extends CpfhubException {}

/** 5xx: temporary failure. Not billed. */
class ServerException extends CpfhubException {}

/** Timeout. On a real-time lookup the call may have completed and been billed: do not retry blindly. */
class TimeoutException extends CpfhubException {}

/** Network failure before a response. */
class ConnectionException extends CpfhubException {}
