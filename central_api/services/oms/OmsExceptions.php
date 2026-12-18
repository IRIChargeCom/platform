<?php
/**
 * Domain exceptions for the Pachin OMS/WMS Core.
 * Each carries an HTTP status code and machine-readable error code.
 */

class OmsDomainException extends \RuntimeException
{
    private int $httpStatus;
    private string $errorCode;
    private array $context;

    public function __construct(
        string $message,
        int $httpStatus = 409,
        string $errorCode = 'OMS_DOMAIN_ERROR',
        array $context = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
        $this->context = $context;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getContext(): array
    {
        return $this->context;
    }
}

class OmsValidationException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 400, 'VALIDATION_ERROR', $context);
    }
}

class UnauthorizedManagerActionException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 403, 'UNAUTHORIZED_MANAGER_ACTION', $context);
    }
}

class OmsNotFoundException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 404, 'NOT_FOUND', $context);
    }
}

class InsufficientStockException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 409, 'INSUFFICIENT_STOCK', $context);
    }
}

class InvalidStateTransitionException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 409, 'INVALID_STATE_TRANSITION', $context);
    }
}

class SubstitutionForbiddenInNormalException extends OmsDomainException
{
    public function __construct(string $message = 'Size/SKU substitution is strictly forbidden for NORMAL SnappShop orders.', array $context = [])
    {
        parent::__construct($message, 409, 'SUBSTITUTION_FORBIDDEN_IN_NORMAL', $context);
    }
}

class SubstitutionNotAllowedException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 409, 'SUBSTITUTION_NOT_ALLOWED', $context);
    }
}

class InvalidReservationOperationException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 409, 'INVALID_RESERVATION_OPERATION', $context);
    }
}

class DuplicateLabelException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 409, 'DUPLICATE_ACTIVE_LABEL', $context);
    }
}

class ReturnSkuMismatchException extends OmsDomainException
{
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message, 409, 'RETURN_SKU_MISMATCH', $context);
    }
}
