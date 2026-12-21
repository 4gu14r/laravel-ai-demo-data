<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Support\Facades\File;

/**
 * Collect a small, privacy-conscious description of the consuming application.
 *
 * Only project identity metadata and selected Markdown documentation are read.
 * Environment files, source code, database records, and factory sample values
 * are deliberately outside this discovery boundary.
 */
class ProjectContextDiscovery
{
    private const DEFAULT_PRIORITY_FILES = [
        'README.md',
        'PROJECT.md',
        'DOMAIN.md',
        'BUSINESS_RULES.md',
        'docs/BUSINESS_RULES.md',
        'docs/DOMAIN.md',
        'docs/PROJECT.md',
        'docs/OVERVIEW.md',
        'docs/PRODUCT.md',
        'docs/ARCHITECTURE.md',
        'docs/README.md',
    ];

    /**
     * @return array{
     *     application_name: string|null,
     *     composer: array<string, mixed>,
     *     documents: array<int, array{path: string, content: string}>,
     *     sources: array<int, string>,
     *     document_count: int
     * }
     */
    public function discover(?string $root = null): array
    {
        $root = rtrim($root ?? base_path(), DIRECTORY_SEPARATOR);
        $maxDocuments = max(1, min(12, (int) config('demo-data.context.max_documents', 8)));
        $maxFileChars = max(1000, min(20000, (int) config('demo-data.context.max_file_chars', 10000)));
        $maxTotalChars = max($maxFileChars, min(50000, (int) config('demo-data.context.max_total_chars', 24000)));
        $remainingChars = $maxTotalChars;
        $documents = [];

        foreach ($this->candidatePaths($root) as $relativePath) {
            if (count($documents) >= $maxDocuments || $remainingChars <= 0) {
                break;
            }

            $absolutePath = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

            if (! is_file($absolutePath) || is_link($absolutePath)) {
                continue;
            }

            $raw = @file_get_contents($absolutePath, false, null, 0, $maxFileChars * 8);
            if (! is_string($raw) || $raw === '') {
                continue;
            }

            $content = $this->sanitize($raw);
            if ($content === '') {
                continue;
            }

            $limit = min($maxFileChars, $remainingChars);
            $content = $this->truncate($content, $limit);
            if ($content === '') {
                continue;
            }

            $documents[] = [
                'path' => $relativePath,
                'content' => $content,
            ];
            $remainingChars -= mb_strlen($content);
        }

        $sources = array_values(array_map(
            static fn (array $document): string => $document['path'],
            $documents,
        ));

        return [
            'application_name' => $this->applicationName(),
            'composer' => $this->composerMetadata($root),
            'documents' => $documents,
            'sources' => $sources,
            'document_count' => count($documents),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function candidatePaths(string $root): array
    {
        $scores = [];

        foreach (self::DEFAULT_PRIORITY_FILES as $index => $path) {
            $scores[$path] = 1000 - ($index * 10);
        }

        foreach (File::allFiles($root) as $file) {
            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            if (str_contains($relative, '/') || strtolower(pathinfo($relative, PATHINFO_EXTENSION)) !== 'md') {
                continue;
            }

            $scores[$relative] ??= 0;
        }

        $docsRoot = $root.DIRECTORY_SEPARATOR.'docs';
        if (is_dir($docsRoot)) {
            foreach (File::allFiles($docsRoot) as $file) {
                $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
                if (strtolower(pathinfo($relative, PATHINFO_EXTENSION)) !== 'md') {
                    continue;
                }

                $normalized = strtolower($relative);
                if (preg_match('~(^|/)(api|postman|releases?|vendor|changelog)(/|$)~', $normalized) === 1
                    || preg_match('~(changelog|release|installation|getting[-_]started|contributing|development|operations|access[-_]control)~', $normalized) === 1) {
                    continue;
                }

                $basename = strtolower(pathinfo($relative, PATHINFO_FILENAME));
                $score = match (true) {
                    str_contains($basename, 'business'), str_contains($basename, 'domain') => 950,
                    str_contains($basename, 'overview'), str_contains($basename, 'project'), str_contains($basename, 'product') => 900,
                    str_contains($basename, 'architecture'), str_contains($basename, 'system') => 850,
                    $basename === 'readme' => 800,
                    str_contains($basename, 'integration') => 650,
                    default => 0,
                };

                if ($score > 0) {
                    $scores[$relative] = max($scores[$relative] ?? 0, $score);
                }
            }
        }

        arsort($scores, SORT_NUMERIC);

        return array_slice(array_keys(array_filter(
            $scores,
            static fn (int $score): bool => $score > 0,
        )), 0, max(1, min(12, (int) config('demo-data.context.max_documents', 8))));
    }

    private function applicationName(): ?string
    {
        $name = trim((string) config('app.name', ''));

        if ($name === '' || in_array(mb_strtolower($name), ['laravel', 'app', 'application'], true)) {
            return null;
        }

        return $this->truncate($name, 120);
    }

    /**
     * Only the small public identity fields of composer.json are considered.
     *
     * @return array<string, mixed>
     */
    private function composerMetadata(string $root): array
    {
        $path = $root.DIRECTORY_SEPARATOR.'composer.json';
        if (! is_file($path) || is_link($path)) {
            return [];
        }

        $contents = @file_get_contents($path, false, null, 0, 128000);
        $composer = is_string($contents) ? json_decode($contents, true) : null;
        if (! is_array($composer)) {
            return [];
        }

        $metadata = [];
        $name = trim((string) ($composer['name'] ?? ''));
        if ($name !== '' && ! in_array(mb_strtolower($name), ['laravel/laravel'], true)) {
            $metadata['name'] = $this->truncate($name, 160);
        }

        $description = trim((string) ($composer['description'] ?? ''));
        if ($description !== '' && stripos($description, 'skeleton application for the laravel framework') === false) {
            $metadata['description'] = $this->truncate($description, 300);
        }

        $keywords = array_values(array_filter(
            (array) ($composer['keywords'] ?? []),
            static fn (mixed $keyword): bool => is_string($keyword)
                && trim($keyword) !== ''
                && ! in_array(mb_strtolower(trim($keyword)), ['laravel', 'framework'], true),
        ));
        if ($keywords !== []) {
            $metadata['keywords'] = array_slice(array_map(
                fn (string $keyword): string => $this->truncate(trim($keyword), 60),
                $keywords,
            ), 0, 12);
        }

        return $metadata;
    }

    private function sanitize(string $contents): string
    {
        $fence = str_repeat(chr(96), 3);
        $contents = preg_replace('/<!--.*?-->/s', ' ', $contents) ?? $contents;
        $contents = preg_replace('/'.$fence.'.*?'.$fence.'/s', ' ', $contents) ?? $contents;
        $contents = preg_replace('/~~~.*?~~~/s', ' ', $contents) ?? $contents;
        $contents = preg_replace('/!\[([^\]]*)\]\([^)]*\)/', ' ', $contents) ?? $contents;
        $contents = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/', '$1', $contents) ?? $contents;
        $contents = strip_tags($contents);

        $lines = preg_split('/\R/u', $contents) ?: [];
        $safeLines = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                $safeLines[] = '';
                continue;
            }

            // Drop assignment-like secrets even if a sample is outside a fenced block.
            if (preg_match('/(?:password|passwd|api[_-]?key|client[_-]?secret|access[_-]?token|refresh[_-]?token|webhook[_-]?secret|private[_-]?key|authorization)\s*[:=]\s*[^\s]+/i', $line) === 1) {
                continue;
            }

            $safeLines[] = $line;
        }

        $text = implode("\n", $safeLines);
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function truncate(string $value, int $characters): string
    {
        if (mb_strlen($value) <= $characters) {
            return trim($value);
        }

        return rtrim(mb_substr($value, 0, $characters))."\n[document truncated]";
    }
}
