<?php

namespace App\Exceptions;

use RuntimeException;

class MeterReplacementException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $field,
        public readonly string $userMessage,
    ) {
        parent::__construct($message);
    }
}
