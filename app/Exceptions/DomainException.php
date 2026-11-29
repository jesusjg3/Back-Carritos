<?php

namespace App\Exceptions;

use Exception;

/**
 * A business-rule failure whose message is safe to show to API clients.
 * Any other exception is rendered as a generic 500 so SQL or stack details never leak.
 */
class DomainException extends Exception
{
    public const BAD_REQUEST = 400;
    public const UNAUTHENTICATED = 401;
    public const FORBIDDEN = 403;
    public const NOT_FOUND = 404;
    public const CONFLICT = 409;
    public const UNPROCESSABLE = 422;
    public const SERVICE_UNAVAILABLE = 503;

    public const GENERIC_SERVER_ERROR_MESSAGE = 'Ocurrió un error interno. Inténtalo de nuevo más tarde.';
    public const RESOURCE_NOT_FOUND_MESSAGE = 'Recurso no encontrado.';

    public function __construct(string $message, private readonly int $httpStatus = self::BAD_REQUEST)
    {
        parent::__construct($message, $httpStatus);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}
