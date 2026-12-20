<?php

namespace App\Services\Bpjs;

use RuntimeException;

class BpjsException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $metaCode = null)
    {
        parent::__construct($message);
    }
}
