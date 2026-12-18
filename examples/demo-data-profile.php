<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Example profile
|--------------------------------------------------------------------------
|
| Adapt model classes, columns, relation names, field types, factory states,
| and descriptions to your application. This template is not intended to
| work unchanged in every Laravel project.
|
*/

return [
    'name' => 'sample-retail-catalog',
    'context' => 'A small retail business. All generated records are fictitious.',
    'models' => [
        App\Models\Category::class => [
            'count' => 8,
            'fields' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'A concise product category name for a Brazilian retail catalog.',
                    'max_length' => 80,
                ],
            ],
            'fixed' => [],
            'factory_states' => [],
            'relationships' => [],
        ],

        App\Models\Product::class => [
            'count' => 40,
            'fields' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'A realistic fictitious product name including brand, package size, and unit where appropriate.',
                    'max_length' => 160,
                ],
                'description' => [
                    'type' => 'string',
                    'description' => 'A short internal demo-catalog product description.',
                    'max_length' => 500,
                    'required' => false,
                ],
                'sale_price' => [
                    'type' => 'number',
                    'description' => 'A plausible fictitious sale price in Brazilian reais.',
                    'minimum' => 1,
                    'maximum' => 500,
                ],
            ],
            'fixed' => [],
            'factory_states' => [],
            'relationships' => [
                'category' => [
                    'type' => 'belongs_to',
                    'model' => App\Models\Category::class,
                    'strategy' => 'generated',
                    'required' => true,
                ],
            ],
        ],
    ],
];
