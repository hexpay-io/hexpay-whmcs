<?php

namespace HexPay\Whmcs\Api;

use RuntimeException;

/** Hex Pay API answered with an error, or the request did not get through. */
final class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        /** HTTP status, 0 for network errors. */
        public readonly int $httpStatus,
        /** Error code from the API envelope, e.g. "unsupported_currency". */
        public readonly string $errorCode = '',
        public readonly string $errorType = '',
        public readonly string $param = '',
    ) {
        parent::__construct($message);
    }

    /** Worth retrying later: network, 5xx, 429, 408. */
    public function isTransient(): bool
    {
        return $this->httpStatus === 0
            || $this->httpStatus === 408
            || $this->httpStatus === 429
            || $this->httpStatus >= 500;
    }

    public function isAuth(): bool
    {
        return $this->httpStatus === 401 || $this->errorType === 'authentication_error';
    }

    public function isNotFound(): bool
    {
        return $this->httpStatus === 404;
    }
}
