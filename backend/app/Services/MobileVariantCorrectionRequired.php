<?php

namespace App\Services;

use DomainException;

class MobileVariantCorrectionRequired extends DomainException
{
    public function __construct(public readonly array $fields, string $message)
    {
        parent::__construct($message);
    }
}
