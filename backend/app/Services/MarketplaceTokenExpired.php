<?php

namespace App\Services;

/** Fixed diagnostic only; credentials and transport responses never leave the account boundary. */
final class MarketplaceTokenExpired extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Token akun perlu disegarkan sebelum pemeriksaan marketplace.');
    }
}
