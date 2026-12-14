<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use SmileCore\Exception\SmileException;

final class Stubs
{
    public function __construct(private readonly string $path)
    {
    }

    public static function default(): self
    {
        return new self(dirname(__DIR__) . '/stubs');
    }

    /**
     * @param array<string, string> $replacements
     */
    public function render(string $name, array $replacements): string
    {
        $path = rtrim($this->path, '/') . '/' . $name . '.stub';

        if (!is_file($path)) {
            throw new SmileException(sprintf('Stub Bake "%s" tidak ditemukan.', $name));
        }

        return strtr((string) file_get_contents($path), $replacements);
    }
}
