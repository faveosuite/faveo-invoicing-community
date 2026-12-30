<?php

namespace App\License\tests\Backend\Services;

use App\License\Services\VersionService;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class VersionServiceTest extends LicenseTestCase
{
    private VersionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new VersionService;
    }

    #[Test]
    #[Group('license-service')]
    public function version_by_number_returns_the_matching_record(): void
    {
        $product = $this->createProduct();
        $older = $this->createVersion($product, ['version' => '1.0.0', 'status' => 1]);
        $this->createVersion($product, ['version' => '2.0.0', 'status' => 1]);

        $this->assertSame($older->id, $this->service->getVersionByNumber($product->id, '1.0.0')->id);
    }
}
