<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use SmileCore\Exception\SmileException;

/**
 * Reads field definitions written by a developer in `database/schema/<table>.php`.
 */
final class SchemaFile
{
    public function __construct(private readonly string $basePath)
    {
    }

    public function path(string $table): string
    {
        return rtrim($this->basePath, '/') . '/database/schema/' . $table . '.php';
    }

    public function exists(string $table): bool
    {
        return is_file($this->path($table));
    }

    public function load(string $table): ?FieldSet
    {
        $path = $this->path($table);

        if (!is_file($path)) {
            return null;
        }

        $definition = (static function (string $file): mixed {
            return require $file;
        })($path);

        if (!is_array($definition)) {
            throw new SmileException(sprintf('File schema "%s" harus mengembalikan array.', $path));
        }

        return FieldSet::fromArray($definition);
    }
}
