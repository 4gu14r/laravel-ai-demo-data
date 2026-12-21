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
 * Discovers bounded static PHP configuration without including or evaluating
 * consumer config files. Dynamic configuration is deliberately skipped.
 */
class LiteralConfigurationDiscovery
{
    private const MAX_FILES = 100;
    private const MAX_FILE_CHARS = 30000;
    private const MAX_TOTAL_CHARS = 40000;
    private const MAX_DEPTH = 8;
    private const MAX_ITEMS = 500;
    private const SENSITIVE_KEY_PATTERN = '/(?:password|secret|token|credential|private[_-]?key|api[_-]?key|access[_-]?key|authorization|webhook|dsn|connection|string|host|username|database)/i';

    /**
     * @return array{files: array<string, array<string, mixed>>, sources: array<int, string>, skipped: array<int, string>}
     */
    public function discover(?string $applicationRoot = null): array
    {
        $root = rtrim($applicationRoot ?? base_path(), DIRECTORY_SEPARATOR);
        $directory = $root.DIRECTORY_SEPARATOR.'config';

        if (! is_dir($directory)) {
            return ['files' => [], 'sources' => [], 'skipped' => []];
        }

        $paths = glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: [];
        sort($paths);
        $paths = array_slice($paths, 0, self::MAX_FILES);

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $files = [];
        $sources = [];
        $skipped = [];
        $remaining = self::MAX_TOTAL_CHARS;

        foreach ($paths as $path) {
            if ($remaining <= 0) {
                break;
            }

            if (! is_file($path) || is_link($path)) {
                continue;
            }

            $relative = 'config/'.basename($path);
            $configName = strtolower(pathinfo($path, PATHINFO_FILENAME));
            if (preg_match('/(product|catalog|inventory|stock|pack|supplier|category|combo|order|sale|purchase|warehouse|pricing|price|tax|shipping|unit|conversion|business|domain|checkout|fulfillment|movement|transaction|component|bundle|menu)/', $configName) !== 1) {
                continue;
            }

            try {
                $source = file_get_contents($path);
                if (! is_string($source) || strlen($source) > self::MAX_FILE_CHARS) {
                    $skipped[] = $relative.': file exceeded the static configuration size limit.';
                    continue;
                }

                $nodes = $parser->parse($source) ?? [];
                $returns = array_values(array_filter($nodes, static fn (Node $node): bool => $node instanceof Return_));

                // Laravel config files must be a single static return array.
                // env(), config(), closures, calls, and computed expressions
                // make the entire file ineligible.
                if (count($returns) !== 1 || ! $returns[0]->expr instanceof Array_) {
                    continue;
                }

                $items = 0;
                $value = $this->literalValue($returns[0]->expr, 0, $items);
                if (! is_array($value)) {
                    continue;
                }

                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (! is_string($encoded) || $encoded === '[]') {
                    continue;
                }

                if (strlen($encoded) > $remaining) {
                    $encoded = substr($encoded, 0, max(0, $remaining - 40));
                    $decoded = json_decode($encoded, true);
                    if (! is_array($decoded)) {
                        $skipped[] = $relative.': static values exceeded the total analysis budget.';
                        continue;
                    }
                    $value = $decoded;
                    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
                }

                if ($encoded === '' || $encoded === '[]') {
                    continue;
                }

                $files[$relative] = $value;
                $sources[] = $relative;
                $remaining -= strlen($encoded);
            } catch (Throwable $exception) {
                $skipped[] = $relative.': '.mb_substr($exception->getMessage(), 0, 180);
            }
        }

        ksort($files);
        sort($sources);
        sort($skipped);

        return ['files' => $files, 'sources' => $sources, 'skipped' => $skipped];
    }

    private function literalValue(Node $node, int $depth, int &$items, ?string $key = null): mixed
    {
        if ($depth > self::MAX_DEPTH || ++$items > self::MAX_ITEMS) {
            throw new \RuntimeException('Static configuration exceeded the nesting or item limit.');
        }

        if ($key !== null && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
            return null;
        }

        if ($node instanceof Array_) {
            $result = [];
            foreach ($node->items as $item) {
                if ($item === null) {
                    continue;
                }

                $itemKey = $item->key === null ? (string) count($result) : $this->literalKey($item->key);
                if ($itemKey === null) {
                    throw new \RuntimeException('Computed configuration array keys are not supported.');
                }

                $itemValue = $this->literalValue($item->value, $depth + 1, $items, (string) $itemKey);
                if ($itemValue !== null) {
                    $result[$itemKey] = $itemValue;
                }
            }

            return $result;
        }

        if ($node instanceof String_) {
            $value = trim($node->value);
            if ($value === '' || mb_strlen($value) > 200
                || preg_match('/(?:https?:\/\/|mailto:|@|-----BEGIN|[A-Za-z0-9+\/=]{48,})/i', $value) === 1
                || preg_match('/^\d{7,}$/', $value) === 1) {
                return null;
            }

            return $value;
        }

        if ($node instanceof Int_) {
            return abs($node->value) > 1000000 ? null : $node->value;
        }

        if ($node instanceof DNumber) {
            return is_finite($node->value) && abs($node->value) <= 1000000 ? $node->value : null;
        }

        if ($node instanceof ConstFetch) {
            return match (strtolower($node->name->toString())) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => throw new \RuntimeException('Only literal boolean/null constants are supported.'),
            };
        }

        throw new \RuntimeException('Dynamic configuration expressions are not supported.');
    }

    private function literalKey(Node $node): string|int|null
    {
        if ($node instanceof String_) {
            return $node->value;
        }

        if ($node instanceof Int_) {
            return $node->value;
        }

        throw new \RuntimeException('Only literal string/integer configuration keys are supported.');
    }
}
