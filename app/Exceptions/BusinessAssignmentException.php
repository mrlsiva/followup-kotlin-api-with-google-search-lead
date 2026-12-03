<?php

namespace App\Exceptions;

use RuntimeException;

/** A business could not be assigned / saved / moved (message is shown to the user). */
class BusinessAssignmentException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
