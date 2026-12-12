<?php

namespace App\Services\Billing;

use RuntimeException;

class BillingException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
