<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\LiteralConfigurationDiscovery;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class LiteralConfigurationDiscoveryTest extends TestCase
{
    public function test_it_reads_only_static_literal_config_and_redacts_sensitive_keys(): void
    {
        $root = sys_get_temp_dir().'/demo-data-literal-config-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($root.'/config');

        File::put($root.'/config/catalog.php', <<<'PHP'
<?php

return [
    'categories' => ['Bebidas', 'Mercearia'],
    'pack_conversions' => [
        'case' => 12,
        'six_pack' => 6,
    ],
    'api_key' => 'must-not-be-included',
    'access_key' => 'also-must-not-be-included',
    'nested' => [
        'password' => 'also-secret',
        'business_rule' => 'A case contains twelve units.',
    ],
];
PHP);

        try {
            $result = app(LiteralConfigurationDiscovery::class)->discover($root);

            $this->assertSame(['config/catalog.php'], $result['sources']);
            $this->assertSame(['Bebidas', 'Mercearia'], $result['files']['config/catalog.php']['categories']);
            $this->assertSame(12, $result['files']['config/catalog.php']['pack_conversions']['case']);
            $this->assertSame('A case contains twelve units.', $result['files']['config/catalog.php']['nested']['business_rule']);
            $encoded = json_encode($result, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('must-not-be-included', $encoded);
            $this->assertStringNotContainsString('also-must-not-be-included', $encoded);
            $this->assertStringNotContainsString('also-secret', $encoded);

            File::put($root.'/config/services.php', "<?php return ['payment_gateway' => 'private endpoint'];");
            $afterUnrelatedFile = app(LiteralConfigurationDiscovery::class)->discover($root);
            $this->assertArrayNotHasKey('config/services.php', $afterUnrelatedFile['files']);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_never_executes_dynamic_config_php(): void
    {
        $root = sys_get_temp_dir().'/demo-data-dynamic-config-'.bin2hex(random_bytes(8));
        $marker = $root.'/config-was-executed';
        File::ensureDirectoryExists($root.'/config');

        File::put($root.'/config/dynamic.php', <<<'PHP'
<?php

file_put_contents(__DIR__.'/../config-was-executed', 'executed');

return [
    'prefix' => env('APP_PREFIX'),
];
PHP);

        try {
            $result = app(LiteralConfigurationDiscovery::class)->discover($root);

            $this->assertSame([], $result['files']);
            $this->assertFileDoesNotExist($marker);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
