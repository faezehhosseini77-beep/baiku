<?php

namespace Tests\Feature\Inventory;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Inventory\StockAdjuster;
use App\Services\Inventory\StockChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockAdjusterTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->variant = Product::factory()->tire()->create()->variants()->firstOrFail();
        $this->variant->update(['stock_quantity' => 5]);
    }

    public function test_it_writes_when_the_stock_is_what_was_seen(): void
    {
        $fresh = app(StockAdjuster::class)->set($this->variant, 5, '12');

        $this->assertSame(12, $fresh->stock_quantity);
        $this->assertSame(12, $this->variant->fresh()->stock_quantity);
    }

    public function test_it_refuses_when_the_stock_moved_meanwhile(): void
    {
        ProductVariant::whereKey($this->variant->id)->decrement('stock_quantity', 2);

        try {
            app(StockAdjuster::class)->set($this->variant, 5, 20);
            $this->fail('expected StockChanged');
        } catch (StockChanged $exception) {
            $this->assertSame(3, $exception->current);
            $this->assertStringContainsString('موجودی فعلی ۳', $exception->getMessage());
        }
        $this->assertSame(3, $this->variant->fresh()->stock_quantity);
    }

    public function test_it_validates_the_new_count(): void
    {
        foreach ([-1, 'x', null, StockAdjuster::MAX + 1, 1.5] as $value) {
            try {
                app(StockAdjuster::class)->set($this->variant, 5, $value);
                $this->fail('expected a validation error for '.var_export($value, true));
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('stock_quantity', $exception->errors());
            }
        }
        $this->assertSame(5, $this->variant->fresh()->stock_quantity);
    }
}
