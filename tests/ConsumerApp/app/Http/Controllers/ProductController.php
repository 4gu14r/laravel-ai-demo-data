<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Product\StoreProductRequest;
use App\Models\Product;

class ProductController
{
    public function store(StoreProductRequest $request): Product
    {
        return Product::query()->create($request->validated());
    }
}
