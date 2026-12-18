<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Support;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;

class EnvironmentFileManager
{
    /**
     * Update only the provided keys, preserving unrelated .env entries.
     *
     * @param  array<string, scalar>  $values
     */
    public function write(string $path, array $values): void
    {
        foreach ($values as $key => $value) {
            if (! preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $key)) {
                throw new InvalidArgumentException("Invalid environment variable name: {$key}");
            }

            if (! is_scalar($value) || preg_match('/[\r\n]/', (string) $value)) {
                throw new InvalidArgumentException("Invalid value for environment variable: {$key}");
            }
        }

        if (! File::exists($path)) {
            File::put($path, '');
        }

        $contents = File::get($path);

        foreach ($values as $key => $value) {
            $line = $key.'='.$this->quote((string) $value);
            $pattern = '/^(?:export\s+)?'.preg_quote((string) $key, '/').'=.*/m';

            if (preg_match($pattern, $contents) === 1) {
                $contents = (string) preg_replace_callback(
                    $pattern,
                    static fn (): string => $line,
                    $contents,
                    1,
                );
            } else {
                $contents = rtrim($contents, "\r\n");

                if ($contents !== '') {
                    $contents .= PHP_EOL;
                }

                $contents .= $line.PHP_EOL;
            }
        }

        File::put($path, $contents);
    }

    private function quote(string $value): string
    {
        return '"'.str_replace(
            ['\\', '"'],
            ['\\\\', '\\"'],
            $value,
        ).'"';
    }
}
