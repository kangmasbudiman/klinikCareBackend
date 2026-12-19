<?php

namespace App\Services\SatuSehat;

use RuntimeException;

/** Kegagalan memanggil SATUSEHAT, dengan pesan yang bisa ditampilkan ke admin. */
class SatuSehatException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $statusCode = null)
    {
        parent::__construct($message);
    }
}
