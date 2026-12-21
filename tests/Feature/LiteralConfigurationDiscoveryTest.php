<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\LiteralConfigurationDiscovery;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class LiteralConfigurationDiscoveryTest extends TestCase
{
    public function test_it_reads_only_literal_product_configuration_and_omits_sensitive_keys(): void
    {
        $root = sys_get_temp_dir().'/demo-data-literal-config-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($root.'/config');

        File::put($root.'/config/pack_conversions.php', <<<'PHP'
<?php

return [
    'categories' => ['Cerveja', 'Bebida Gaseificada'],
    'brands' => ['Heineken', 'Budweiser', 'Amstel'],
    'units_per_pack' => [
        'Heineken 350ml' => 12,
        'Budweiser 350ml' => 15,
    ],
    'api_key' => 'must-not-be-included',
];
PHP);

        File::put($root.'/config/products.php', <<<'PHP'
<?php

return [
    'default_category' => env('PRODUCT_CATEGORY', 'General'),
];
PHP);

        try {
            $result = app(LiteralConfigurationDiscovery::class)->discover($root);

            $this->assertSame(['config/pack_conversions.php'], $result['sources']);
            $config = $result['files']['config/pack_conversions.php'];
            $this->assertSame(['Cerveja', 'Bebida Gaseificada'], $config['categories']);
            $this->assertSame(12, $config['units_per_pack']['Heineken 350ml']);
            $this->assertArrayNotHasKey('api_key', $config);
            $encoded = json_encode($result['files'], JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('must-not-be-included', $encoded);
            $this->assertArrayNotHasKey('config/products.php', $result['files']);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
