<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use InvalidArgumentException;
use SmileCore\Exception\SmileException;

/**
 * One file the generator plans to write. `optional` marks files that are never overwritten
 * (schema definitions and existing migrations), even with --force.
 */
final class PlannedFile
{
    public function __construct(
        public readonly string $path,
        public readonly string $contents,
        public readonly bool $optional = false,
    ) {
        if (str_contains($path, '..') || str_starts_with($path, '/')) {
            throw new InvalidArgumentException(sprintf('Path generator tidak valid: "%s".', $path));
        }
    }
}
