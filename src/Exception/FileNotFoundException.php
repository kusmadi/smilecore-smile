<?php

declare(strict_types=1);

namespace SmileCore\Smile\Exception;

use SmileCore\Exception\SmileException;

final class FileNotFoundException extends SmileException
{
    public static function forPath(string $path): self
    {
        return new self(sprintf('File "%s" tidak ditemukan. Jalankan generator yang membuatnya lebih dulu.', $path));
    }
}
