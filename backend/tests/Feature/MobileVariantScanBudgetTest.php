<?php

namespace Tests\Feature;

use App\Services\MobileVariantScanBudget;
use Tests\TestCase;

class MobileVariantScanBudgetTest extends TestCase
{
    public function test_tiktok_catalog_can_use_extended_budget_without_extending_other_accounts(): void
    {
        $shopee = new MobileVariantScanBudget();
        $tiktok = new MobileVariantScanBudget(360);
        $this->travel(181)->seconds();

        $this->assertTrue($shopee->expired());
        $this->assertFalse($tiktok->expired());

        $this->travel(180)->seconds();
        $this->assertTrue($tiktok->expired());
    }
}
