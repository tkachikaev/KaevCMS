<?php

namespace KaevCMS\Modules\Donations\Exceptions;

use RuntimeException;

/** Bounded diagnostic codes only; never expose raw provider responses or credentials. */
final class PrimePaymentsApiException extends RuntimeException
{
    public const UNAVAILABLE = 'unavailable';

    public const INVALID_RESPONSE = 'invalid_response';

    public const REJECTED = 'rejected';

    public const MINIMUM = 'minimum';

    public const MISMATCH = 'mismatch';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('PrimePayments API: '.$reason);
    }

    /** Only the documented minimum-amount rejection proves Create was refused. */
    public function definitelyRejectedCreate(): bool
    {
        return $this->reason === self::MINIMUM;
    }
}
