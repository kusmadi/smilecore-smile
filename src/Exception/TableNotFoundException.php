<?php

declare(strict_types=1);

namespace SmileCore\Smile\Exception;

use SmileCore\Exception\SmileException;

final class TableNotFoundException extends SmileException
{
    public static function forTable(string $table): self
    {
        return new self(sprintf('Tabel "%s" tidak ditemukan di database.', $table));
    }
}
