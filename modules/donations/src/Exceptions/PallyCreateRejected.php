<?php

namespace KaevCMS\Modules\Donations\Exceptions;

use RuntimeException;

/** An explicit documented pre-creation rejection, never an ambiguous network error. */
final class PallyCreateRejected extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Pally rejected invoice creation.');
    }
}
