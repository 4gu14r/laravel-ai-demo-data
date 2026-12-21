<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Product\StoreProductRequest;
use App\Models\Product;

class ProductController
{
    public static bool $called = false;

    public function store(StoreProductRequest $request): Product
    {
        self::$called = true;

        return Product::query()->create($request->validated());
    }
}
