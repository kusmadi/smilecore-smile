<?php

declare(strict_types=1);

namespace SmileCore\Smile;

/**
 * Outcome of writing a plan. Paths are relative to the project root.
 */
final class WriteResult
{
    /**
     * @param list<string> $written
     * @param list<string> $skipped
     * @param list<string> $conflicts
     * @param list<string> $backups
     * @param list<string> $notes
     */
    public function __construct(
        public readonly array $written = [],
        public readonly array $skipped = [],
        public readonly array $conflicts = [],
        public readonly array $backups = [],
        public readonly array $notes = [],
    ) {
    }

    public function successful(): bool
    {
        return $this->conflicts === [];
    }
}
