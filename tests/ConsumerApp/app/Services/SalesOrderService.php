<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SalesOrder;
use App\Models\Product;

class SalesOrderService
{
    public function create(string $reference, int $quantity): SalesOrder
    {
        $product = Product::query()->firstOrFail();
        $order = SalesOrder::query()->create([
            'reference' => $reference,
        ]);

        $order->items()->create([
            'product_id' => $product->getKey(),
            'quantity' => $quantity,
        ]);

        return $order;
    }
}
