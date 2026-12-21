<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Scalar\DNumber;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;
use Throwable;

/**
 * Reads only config PHP files whose return values are entirely literal arrays.
 * No PHP file is included, evaluated, or executed.
 */
class LiteralConfigurationDiscovery
{
    private const SENSITIVE_KEY_PATTERN = '/(?:password|secret|token|credential|private[_-]?key|api[_-]?key|webhook)/i';

    /**
     * @return array{files: array<string, array<string, mixed>>, sources: array<int, string>}
     */
    public function discover(?string $applicationRoot = null): array
    {
        $root = rtrim($applicationRoot ?? base_path(), DIRECTORY_SEPARATOR);
        $directory = $root.DIRECTORY_SEPARATOR.'config';
        if (! is_dir($directory)) {
            return ['files' => [], 'sources' => []];
        }

        $paths = [];
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: [] as $path) {
            if (! is_file($path) || is_link($path)) {
                continue;
            }

            $basename = strtolower(pathinfo($path, PATHINFO_FILENAME));
            if (preg_match('/(product|catalog|inventory|stock|pack|supplier|category|combo)/', $basename) !== 1) {
                continue;
            }

            $paths[] = $path;
        }
        sort($paths);
        $paths = array_slice($paths, 0, max(1, min(12, (int) config('demo-data.context.max_config_files', 6))));

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $files = [];
        $remaining = max(1000, min(30000, (int) config('demo-data.context.max_config_chars', 12000)));

        foreach ($paths as $path) {
            if ($remaining <= 0) {
                break;
            }

            try {
                $source = file_get_contents($path);
                if (! is_string($source)) {
                    continue;
                }

                $nodes = $parser->parse($source) ?? [];
                $returns = [];
                foreach ($nodes as $node) {
                    if ($node instanceof Return_) {
                        $returns[] = $node;
                    }
                }

                // A config file is accepted only when it has exactly one
                // top-level return expression and that expression is literal.
                if (count($returns) !== 1 || ! $returns[0]->expr instanceof Array_) {
                    continue;
                }

                $value = $this->literalValue($returns[0]->expr);
                if (! is_array($value) || $value === []) {
                    continue;
                }

                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (! is_string($encoded) || $encoded === '' || strlen($encoded) > $remaining) {
                    continue;
                }

                $relative = str_replace(DIRECTORY_SEPARATOR, '/', ltrim(substr($path, strlen($root)), DIRECTORY_SEPARATOR));
                $files[$relative] = $value;
                $remaining -= strlen($encoded);
            } catch (Throwable) {
                // Dynamic, malformed, or otherwise unsupported config is omitted.
                continue;
            }
        }

        return [
            'files' => $files,
            'sources' => array_keys($files),
        ];
    }

    /**
     * @return array<mixed>|scalar|null
     */
    private function literalValue(Node\Expr $expression): array|string|int|float|bool|null
    {
        if ($expression instanceof String_) {
            return $expression->value;
        }

        if ($expression instanceof Int_) {
            return $expression->value;
        }

        if ($expression instanceof DNumber) {
            return $expression->value;
        }

        if ($expression instanceof ConstFetch) {
            return match (strtolower($expression->name->toString())) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => throw new \InvalidArgumentException('Only literal scalar values are supported.'),
            };
        }

        if (! $expression instanceof Array_) {
            throw new \InvalidArgumentException('Dynamic config expressions are not supported.');
        }

        $result = [];
        foreach ($expression->items as $item) {
            if ($item === null) {
                throw new \InvalidArgumentException('Unpacked config arrays are not supported.');
            }

            $key = null;
            if ($item->key instanceof String_) {
                $key = $item->key->value;
            } elseif ($item->key instanceof Int_) {
                $key = $item->key->value;
            } elseif ($item->key !== null) {
                throw new \InvalidArgumentException('Computed config array keys are not supported.');
            }

            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                continue;
            }

            $value = $this->literalValue($item->value);
            if ($key === null) {
                $result[] = $value;
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
