<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\InventoryBalance;
use App\Models\SalesOrderItem;

class SalesOrderItemObserver
{
    public function created(SalesOrderItem $item): void
    {
        $balance = InventoryBalance::firstOrCreate(
            ['product_id' => $item->product_id],
            ['quantity' => 0],
        );

        $balance->increment('quantity', $item->quantity);
    }
}
