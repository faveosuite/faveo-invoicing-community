<?php

namespace Tests\Unit\Backend\Model\Product;

use App\Facades\Attach;
use App\Model\Product\Product;
use Tests\TestCase;

class ProductImageTest extends TestCase
{
    public function test_image_url_is_null_without_a_real_file_so_pages_can_fall_back(): void
    {
        Attach::shouldReceive('exists')->with('common/images/logo.png')->andReturn(true);
        Attach::shouldReceive('exists')->with('common/images/gone.png')->andReturn(false);
        Attach::shouldReceive('getUrlPath')->with('common/images/logo.png')->andReturn('https://cdn.test/logo.png');

        $this->assertSame('https://cdn.test/logo.png', Product::imageUrl('logo.png'));
        $this->assertNull(Product::imageUrl('gone.png'));
        $this->assertNull(Product::imageUrl(null));
        $this->assertSame(asset('images/image.png'), (new Product(['image' => 'gone.png']))->image); // the attribute keeps its placeholder
    }
}
