<?php

namespace App\Services\Studio;

use RuntimeException;

/** Kesalahan OAuth dengan kode standar RFC 6749, misalnya invalid_grant. */
class OauthError extends RuntimeException
{
    public function __construct(public readonly string $error, string $description)
    {
        parent::__construct($description);
    }
}
