<?php

declare(strict_types=1);

namespace MultiFlexi\Llm;

/**
 * SPDX-License-Identifier: MIT
 */
final class Files
{
    /** @param list<string> $paths */
    public static function assertDistinct(array $paths): void
    {
        $resolved = [];
        foreach (array_filter($paths, static fn (string $path): bool => $path !== '') as $path) {
            if (str_contains($path, "\0")) {
                throw new LlmException(_('File paths must not contain null bytes.'), 64);
            }
            $directory = realpath(dirname($path));
            if ($directory === false || in_array(basename($path), ['.', '..'], true)) {
                throw new LlmException(_('File paths must use existing directories and ordinary filenames.'), 64);
            }
            $canonical = realpath($path);
            $canonical = $canonical === false ? $directory.'/'.basename($path) : $canonical;
            if (in_array($canonical, $resolved, true)) {
                throw new LlmException(_('Input, schema, output and report must use different files.'), 64);
            }
            $resolved[] = $canonical;
        }
    }

    public static function read(string $path, int $limit = 1048576): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new LlmException(_('The configured input or schema file is not readable.'), 66);
        }
        $content = file_get_contents($path, false, null, 0, $limit + 1);
        if ($content === false) {
            throw new LlmException(_('Cannot read the configured file.'), 66);
        }
        if (strlen($content) > $limit || trim($content) === '' || preg_match('//u', $content) !== 1) {
            throw new LlmException(_('Input and schema files must contain nonempty UTF-8 data of at most 1 MiB.'), 65);
        }
        return $content;
    }

    public static function write(string $path, string $content): void
    {
        if (is_link($path) || !is_dir(dirname($path)) || !is_writable(dirname($path))) {
            throw new LlmException(_('Output and report directories must be writable; target files must not be symbolic links.'), 73);
        }
        $temporary = tempnam(dirname($path), '.multiflexi-llm-');
        if ($temporary === false) {
            throw new LlmException(_('Cannot create the output file.'), 73);
        }
        try {
            if (file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $path)) {
                throw new LlmException(_('Cannot save the output file.'), 73);
            }
        } finally {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new LlmException(_('Cannot remove the temporary output file.'), 73);
            }
        }
    }

    public static function json(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
        } catch (\JsonException $error) {
            throw new LlmException(_('Cannot encode the JSON output.'), 65);
        }
    }
}
