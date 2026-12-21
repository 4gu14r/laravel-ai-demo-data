<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Collects bounded, sanitized method excerpts referenced by the local AST graph.
 *
 * Source is treated as untrusted evidence, never as instructions. This class
 * does not execute or autoload any application code.
 */
class ApplicationCodeEvidenceCollector
{
    private const DEFAULT_MAX_METHODS = 32;
    private const DEFAULT_MAX_METHOD_CHARS = 2400;
    private const DEFAULT_MAX_TOTAL_CHARS = 36000;
    private const MAX_SCANNED_METHODS = 15000;
    private const MAX_COLLECTION_SECONDS = 8;

    /**
     * @param array<string, mixed> $graph
     * @return array{
     *   schema_version: int,
     *   scanned_methods: int,
     *   included_methods: int,
     *   truncated: bool,
     *   evidence: array<int, array<string, mixed>>,
     *   warnings: array<int, string>
     * }
     */
    public function collect(array $graph, array $allowedTokens = []): array
    {
        $root = $graph['source_root'] ?? base_path();
        $root = is_string($root) ? realpath($root) : false;

        $maxMethods = max(1, min(100, (int) config('demo-data.analysis.max_evidence_methods', self::DEFAULT_MAX_METHODS)));
        $maxMethodChars = max(300, min(8000, (int) config('demo-data.analysis.max_method_chars', self::DEFAULT_MAX_METHOD_CHARS)));
        $maxTotalChars = max($maxMethodChars, min(100000, (int) config('demo-data.analysis.max_total_chars', self::DEFAULT_MAX_TOTAL_CHARS)));

        $allowedTokens = array_values(array_unique(array_filter(
            $allowedTokens,
            static fn (mixed $token): bool => is_string($token)
                && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $token) === 1
                && preg_match('/(password|secret|token|credential|api[_-]?key|private[_-]?key|authorization)/i', $token) !== 1,
        )));

        $candidates = [];
        $warnings = [];
        $scannedMethods = 0;
        $deadline = microtime(true) + self::MAX_COLLECTION_SECONDS;
        $analysisTruncated = false;

        if ($root === false || ! is_dir($root)) {
            return $this->result(0, [], ['The application source root could not be resolved.']);
        }

        foreach (($graph['symbols'] ?? []) as $class => $symbol) {
            if ($analysisTruncated || microtime(true) >= $deadline) {
                $analysisTruncated = true;
                break;
            }

            if (! is_string($class) || ! is_array($symbol)) {
                continue;
            }

            $relativeFile = str_replace('\\', '/', (string) ($symbol['file'] ?? ''));
            $allowedSourceDirectories = ['app/', 'routes/', 'bootstrap/', 'database/', 'tests/', 'config/'];
            $isAllowedSource = false;
            foreach ($allowedSourceDirectories as $prefix) {
                if (str_starts_with($relativeFile, $prefix)) {
                    $isAllowedSource = true;
                    break;
                }
            }

            if (! $isAllowedSource) {
                continue;
            }

            $absoluteFile = realpath($root.DIRECTORY_SEPARATOR.$relativeFile);
            if ($absoluteFile === false
                || ! str_starts_with($absoluteFile, $root.DIRECTORY_SEPARATOR)
                || ! is_file($absoluteFile)) {
                $warnings[] = "Source file could not be safely resolved: {$relativeFile}";
                continue;
            }

            try {
                $lines = file($absoluteFile, FILE_IGNORE_NEW_LINES);
            } catch (Throwable) {
                $warnings[] = "Source file could not be read: {$relativeFile}";
                continue;
            }

            if (! is_array($lines)) {
                $warnings[] = "Source file could not be read: {$relativeFile}";
                continue;
            }

            foreach (($symbol['methods'] ?? []) as $methodName => $method) {
                if ($scannedMethods >= self::MAX_SCANNED_METHODS || microtime(true) >= $deadline) {
                    $analysisTruncated = true;
                    break 2;
                }

                if (! is_string($methodName) || ! is_array($method)) {
                    continue;
                }

                $scannedMethods++;
                $start = max(1, (int) ($method['line'] ?? 0));
                $end = min(count($lines), (int) ($method['end_line'] ?? 0));

                if ($start < 1 || $end < $start) {
                    continue;
                }

                $raw = implode("\n", array_slice($lines, $start - 1, $end - $start + 1));
                if (trim($raw) === '') {
                    continue;
                }

                $excerpt = $this->sanitizeSource($raw, $allowedTokens);
                if ($excerpt === '') {
                    continue;
                }

                if (mb_strlen($excerpt) > $maxMethodChars) {
                    $excerpt = mb_substr($excerpt, 0, $maxMethodChars)."\n/* excerpt truncated */";
                }

                $calls = array_values(array_filter(
                    (array) ($method['calls'] ?? []),
                    static fn (mixed $call): bool => is_array($call),
                ));

                $evidenceId = 'ev_'.substr(hash('sha256', $class.'::'.$methodName.'|'.$relativeFile.'|'.$start), 0, 14);

                $candidates[] = [
                    'id' => $evidenceId,
                    'symbol' => $class.'::'.$methodName,
                    'class' => $class,
                    'method' => $methodName,
                    'file' => $relativeFile,
                    'source_layer' => $this->sourceLayer($relativeFile),
                    'start_line' => $start,
                    'end_line' => $end,
                    'source_hash' => (string) ($method['source_hash'] ?? ''),
                    'visibility' => (string) ($method['visibility'] ?? 'unknown'),
                    'parameters' => array_values((array) ($method['parameters'] ?? [])),
                    'return_type' => $method['return_type'] ?? null,
                    'calls' => array_map(static fn (array $call): array => [
                        'to' => $call['to'] ?? null,
                        'kind' => $call['kind'] ?? 'unknown',
                        'confidence' => $call['confidence'] ?? 'unresolved',
                        'line' => $call['line'] ?? null,
                    ], $calls),
                    'excerpt' => $excerpt,
                    '_score' => $this->score($relativeFile, $class, $methodName, $method, $symbol),
                ];
            }
        }

        if ($analysisTruncated) {
            $warnings[] = 'Source evidence collection reached its 15,000-method or 8-second processing limit. Lower-priority source methods were not inspected.';
        }

        // Safe literal business constants are evidence too. They are extracted
        // from parsed AST nodes, not scraped from arbitrary string literals.
        // Their evidence IDs let Gemini cite the exact discovered allowed values.
        foreach (($graph['symbols'] ?? []) as $class => $symbol) {
            if (! is_string($class) || ! is_array($symbol)) {
                continue;
            }

            $relativeFile = str_replace('\\', '/', (string) ($symbol['file'] ?? ''));
            $absoluteFile = realpath($root.DIRECTORY_SEPARATOR.$relativeFile);
            if ($absoluteFile === false
                || ! str_starts_with($absoluteFile, $root.DIRECTORY_SEPARATOR)
                || ! is_file($absoluteFile)) {
                continue;
            }

            foreach ((array) ($symbol['literal_constants'] ?? []) as $constantName => $values) {
                if (! is_string($constantName) || ! is_array($values) || $values === []) {
                    continue;
                }

                $safeValues = array_values(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== ''));
                if ($safeValues === []) {
                    continue;
                }

                $excerpt = 'Static literal constant '.$constantName.' = '
                    .json_encode($safeValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $evidenceId = 'ev_'.substr(hash('sha256', $class.'::'.$constantName.'|'.$relativeFile), 0, 14);
                $candidates[] = [
                    'id' => $evidenceId,
                    'symbol' => $class.'::'.$constantName,
                    'class' => $class,
                    'method' => '__constant__',
                    'file' => $relativeFile,
                    'source_layer' => $this->sourceLayer($relativeFile),
                    'start_line' => (int) ($symbol['line'] ?? 1),
                    'end_line' => (int) ($symbol['line'] ?? 1),
                    'source_hash' => hash('sha256', $excerpt),
                    'visibility' => 'constant',
                    'parameters' => [],
                    'return_type' => null,
                    'calls' => [],
                    'excerpt' => $excerpt,
                    '_score' => 18,
                ];
            }
        }

        // Route files and bootstrap registration are often procedural rather
        // than class methods. Include their bounded structure as file-level
        // evidence so HTTP entry points are not invisible to the analysis.
        foreach ((array) ($graph['files'] ?? []) as $relativeFile) {
            if ($analysisTruncated || microtime(true) >= $deadline) {
                $analysisTruncated = true;
                break;
            }

            if (! is_string($relativeFile)
                || (! str_starts_with($relativeFile, 'routes/') && ! str_starts_with($relativeFile, 'bootstrap/'))) {
                continue;
            }

            $absoluteFile = realpath($root.DIRECTORY_SEPARATOR.$relativeFile);
            if ($absoluteFile === false
                || ! str_starts_with($absoluteFile, $root.DIRECTORY_SEPARATOR)
                || ! is_file($absoluteFile)) {
                continue;
            }

            try {
                $raw = file_get_contents($absoluteFile);
            } catch (Throwable) {
                continue;
            }

            if (! is_string($raw) || trim($raw) === '') {
                continue;
            }

            $raw = preg_replace('/^\\s*<\\?php/', '', $raw, 1) ?? $raw;
            $excerpt = $this->sanitizeSource($raw, $allowedTokens);
            if ($excerpt === '') {
                continue;
            }

            if (mb_strlen($excerpt) > 1800) {
                $excerpt = mb_substr($excerpt, 0, 1800)."\n/* excerpt truncated */";
            }

            $lines = substr_count($raw, "\n") + 1;
            $evidenceId = 'ev_'.substr(hash('sha256', $relativeFile.'|file-entrypoint'), 0, 14);
            $candidates[] = [
                'id' => $evidenceId,
                'symbol' => $relativeFile.'::<file entry points>',
                'class' => null,
                'method' => '__file__',
                'file' => $relativeFile,
                'source_layer' => str_starts_with($relativeFile, 'routes/') ? 'routes' : 'bootstrap',
                'start_line' => 1,
                'end_line' => $lines,
                'source_hash' => hash('sha256', $raw),
                'visibility' => 'file',
                'parameters' => [],
                'return_type' => null,
                'calls' => [],
                'excerpt' => $excerpt,
                '_score' => 40,
            ];
        }

        usort($candidates, static fn (array $a, array $b): int => [
            -(int) $a['_score'],
            $a['file'],
            (int) $a['start_line'],
            $a['symbol'],
        ] <=> [
            -(int) $b['_score'],
            $b['file'],
            (int) $b['start_line'],
            $b['symbol'],
        ]);

        $selected = [];
        $usedChars = 0;
        $truncated = $analysisTruncated;

        foreach ($candidates as $candidate) {
            $size = mb_strlen((string) $candidate['excerpt']);

            if (count($selected) >= $maxMethods || $usedChars + $size > $maxTotalChars) {
                $truncated = true;
                continue;
            }

            unset($candidate['_score']);
            $selected[] = $candidate;
            $usedChars += $size;
        }

        return $this->result($scannedMethods, $selected, array_values(array_unique($warnings)), $truncated);
    }

    private function score(string $file, string $class, string $methodName, array $method, array $symbol): int
    {
        $score = 0;
        $calls = (array) ($method['calls'] ?? []);

        if (($method['visibility'] ?? null) === 'public') {
            $score += 3;
        }

        if ($calls !== []) {
            $score += min(8, count($calls) * 2);
        }

        if (($symbol['dependencies'] ?? []) !== []) {
            $score++;
        }

        if (preg_match('/(Service|Action|Builder|Handler|Observer|Listener|Job|Command|Controller)$/', class_basename($class)) === 1) {
            $score += 2;
        }

        if (preg_match('/^(handle|execute|process|run|create|store|save|register|checkout|dispatch|confirm|complete|fulfill|reserve|purchase|sell|transfer|build|make)/i', $methodName) === 1) {
            $score += 2;
        }

        if (str_contains($file, '/Providers/')) {
            $score -= 2;
        }

        // Business-layer implementation is the strongest source. Migrations,
        // factories, seeders, and tests provide supporting evidence but must not
        // override the application code when their examples disagree.
        if (str_starts_with($file, 'app/')) {
            $score += 3;
        } elseif (str_starts_with($file, 'database/factories/')) {
            $score += 2;
        } elseif (str_starts_with($file, 'database/seeders/')) {
            $score += 1;
        } elseif (str_starts_with($file, 'database/migrations/')) {
            $score += 1;
        } elseif (str_starts_with($file, 'tests/')) {
            $score -= 1;
        } elseif (str_starts_with($file, 'config/')) {
            $score += 1;
        }

        return $score;
    }

    /**
     * Preserve PHP structure and enum-like tokens while removing comments and
     * free-form string literals that may contain credentials, personal data,
     * URLs, payloads, or unrelated text.
     */
    private function sanitizeSource(string $source, array $allowedTokens): string
    {
        $output = '';
        $insideHeredoc = false;

        foreach (token_get_all("<?php\n".$source) as $token) {
            if (! is_array($token)) {
                if (! $insideHeredoc) {
                    $output .= $token;
                }

                continue;
            }

            [$type, $text] = $token;

            if ($type === T_OPEN_TAG) {
                continue;
            }

            if ($type === T_START_HEREDOC) {
                $output .= "'[redacted literal]'";
                $insideHeredoc = true;
                continue;
            }

            if ($type === T_END_HEREDOC) {
                $insideHeredoc = false;
                continue;
            }

            if ($insideHeredoc) {
                continue;
            }

            if (in_array($type, [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) {
                continue;
            }

            if ($type === T_CONSTANT_ENCAPSED_STRING) {
                $quote = $text[0] ?? "'";
                $literal = substr($text, 1, -1);
                $literal = stripcslashes($literal);

                if (in_array($literal, $allowedTokens, true)) {
                    $output .= $quote.$literal.$quote;
                } else {
                    $output .= $quote.'[redacted literal]'.$quote;
                }

                continue;
            }

            if ($type === T_ENCAPSED_AND_WHITESPACE) {
                $output .= '[redacted literal]';
                continue;
            }

            if (in_array($type, [T_LNUMBER, T_DNUMBER], true)) {
                $digits = preg_replace('/\\D/', '', $text) ?? '';
                $output .= strlen($digits) >= 7 ? '0' : $text;
                continue;
            }

            $output .= $text;
        }

        return trim(preg_replace('/[ \t]+\n/', "\n", $output) ?? $output);
    }

    private function sourceLayer(string $file): string
    {
        return match (true) {
            str_starts_with($file, 'app/Models/') => 'models',
            str_starts_with($file, 'app/Http/Requests/') => 'validation',
            str_starts_with($file, 'app/Http/Controllers/') => 'controllers',
            str_starts_with($file, 'app/Services/'),
            str_starts_with($file, 'app/Actions/') => 'business_logic',
            str_starts_with($file, 'app/Observers/') => 'observers',
            str_starts_with($file, 'app/Events/'),
            str_starts_with($file, 'app/Listeners/') => 'events',
            str_starts_with($file, 'routes/') => 'routes',
            str_starts_with($file, 'bootstrap/') => 'bootstrap',
            str_starts_with($file, 'database/factories/') => 'factories',
            str_starts_with($file, 'database/seeders/') => 'seeders',
            str_starts_with($file, 'database/migrations/') => 'migrations',
            str_starts_with($file, 'tests/') => 'tests',
            str_starts_with($file, 'config/') => 'configuration',
            default => 'application',
        };
    }

    private function result(int $scanned, array $evidence, array $warnings, bool $truncated = false): array
    {
        return [
            'schema_version' => 1,
            'scanned_methods' => $scanned,
            'included_methods' => count($evidence),
            'truncated' => $truncated,
            'evidence' => $evidence,
            'warnings' => $warnings,
        ];
    }
}
