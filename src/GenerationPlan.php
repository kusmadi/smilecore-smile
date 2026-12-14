<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use SmileCore\Exception\SmileException;

/**
 * A complete, validated set of file writes (blueprint §8.1).
 *
 * Nothing is written until every conflict has been checked. Full files are only overwritten
 * when they are unchanged since the last Bake run (hash recorded in `bake.lock`); files
 * marked optional are never overwritten. Route entries are merged through marked blocks, so
 * developer code outside the markers is untouched.
 */
final class GenerationPlan
{
    public const LOCK_FILE = 'bake.lock';

    /**
     * @var array<string, PlannedFile>
     */
    private array $files = [];

    /**
     * @var list<array{path: string, id: string, contents: string, template: string}>
     */
    private array $blocks = [];

    /**
     * @var list<array{path: string, import: string}>
     */
    private array $imports = [];

    /**
     * @var list<string>
     */
    private array $notes = [];

    /**
     * @var list<array{path: string, key: string, value: string}>
     */
    private array $arrayEntries = [];

    public function addFile(string $path, string $contents, bool $optional = false): void
    {
        $this->files[$path] = new PlannedFile($path, $contents, $optional);
    }

    public function addBlock(string $path, string $id, string $contents, string $template): void
    {
        $this->blocks[] = [
            'path' => $path,
            'id' => $id,
            'contents' => $contents,
            'template' => $template,
        ];
    }

    public function addImport(string $path, string $import): void
    {
        $this->imports[] = ['path' => $path, 'import' => $import];
    }

    /**
     * Adds an entry to a PHP array in an existing config file, e.g. a route file in
     * `config/http.php`. Only applied when the array key exists; never rewrites the file.
     */
    public function addArrayEntry(string $path, string $key, string $value): void
    {
        $this->arrayEntries[] = ['path' => $path, 'key' => $key, 'value' => $value];
    }

    public function note(string $note): void
    {
        $this->notes[] = $note;
    }

    /**
     * @return list<PlannedFile>
     */
    public function files(): array
    {
        return array_values($this->files);
    }

    public function isEmpty(): bool
    {
        return $this->files === [] && $this->blocks === [] && $this->imports === [];
    }

    /**
     * @return list<string>
     */
    public function blockPaths(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $block): string => $block['path'],
            $this->blocks,
        )));
    }

    public function write(string $basePath, bool $force = false): WriteResult
    {
        $basePath = rtrim($basePath, '/');
        $lock = $this->readLock($basePath);
        $conflicts = [];
        $skipped = [];

        foreach ($this->files as $file) {
            $absolute = $basePath . '/' . $file->path;

            if (!is_file($absolute)) {
                continue;
            }

            if ($file->optional) {
                $skipped[] = $file->path;

                continue;
            }

            if ($force) {
                continue;
            }

            $hash = hash_file('sha256', $absolute);
            $recorded = $lock[$file->path] ?? null;

            if (!is_string($recorded) || !is_string($hash) || !hash_equals($recorded, $hash)) {
                $conflicts[] = $file->path;
            }
        }

        if ($conflicts !== []) {
            return new WriteResult([], $skipped, $conflicts);
        }

        $written = [];
        $backups = [];
        $notes = [];

        foreach ($this->files as $file) {
            $absolute = $basePath . '/' . $file->path;

            if (is_file($absolute) && $file->optional) {
                continue;
            }

            if (is_file($absolute) && $force) {
                $backup = $absolute . '.bak.' . gmdate('YmdHis');
                copy($absolute, $backup);
                $backups[] = $file->path . '.bak.' . gmdate('YmdHis');
            }

            $this->writeAtomic($absolute, $file->contents);
            $written[] = $file->path;
            $lock[$file->path] = hash('sha256', $file->contents);
        }

        foreach ($this->blocks as $block) {
            $absolute = $basePath . '/' . $block['path'];
            $contents = is_file($absolute) ? (string) file_get_contents($absolute) : $block['template'];

            if (!is_file($absolute)) {
                $notes[] = $block['path'] . ' dibuat';
            }

            $updated = $this->mergeBlock($contents, $block['id'], $block['contents']);
            $this->writeAtomic($absolute, $updated);
            $written[] = $block['path'];
        }

        foreach ($this->imports as $import) {
            $absolute = $basePath . '/' . $import['path'];

            if (!is_file($absolute)) {
                continue;
            }

            $contents = (string) file_get_contents($absolute);
            $updated = $this->mergeImport($contents, $import['import']);

            if ($updated !== $contents) {
                $this->writeAtomic($absolute, $updated);
                $written[] = $import['path'];
            }
        }

        foreach ($this->arrayEntries as $entry) {
            $absolute = $basePath . '/' . $entry['path'];

            if (!is_file($absolute)) {
                continue;
            }

            $contents = (string) file_get_contents($absolute);
            $updated = $this->mergeArrayEntry($contents, $entry['key'], $entry['value']);

            if ($updated === $contents) {
                continue;
            }

            $this->writeAtomic($absolute, $updated);
            $written[] = $entry['path'];
        }

        $this->writeLock($basePath, $lock);

        return new WriteResult(
            array_values(array_unique($written)),
            $skipped,
            [],
            $backups,
            array_merge($notes, $this->notes),
        );
    }

    /**
     * @return array<string, string>
     */
    private function readLock(string $basePath): array
    {
        $path = $basePath . '/' . self::LOCK_FILE;

        if (!is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (!is_array($decoded)) {
            return [];
        }

        $lock = [];

        foreach ($decoded as $file => $hash) {
            if (is_string($file) && is_string($hash)) {
                $lock[$file] = $hash;
            }
        }

        return $lock;
    }

    /**
     * @param array<string, string> $lock
     */
    private function writeLock(string $basePath, array $lock): void
    {
        ksort($lock);

        $this->writeAtomic(
            $basePath . '/' . self::LOCK_FILE,
            (string) json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );
    }

    private function mergeBlock(string $contents, string $id, string $block): string
    {
        $begin = '// @bake:' . $id . ' begin';
        $end = '// @bake:' . $id . ' end';
        $merged = $begin . "\n" . rtrim($block) . "\n" . $end;

        if (str_contains($contents, $begin)) {
            $pattern = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '/s';
            $replaced = preg_replace($pattern, $merged, $contents, 1);

            return is_string($replaced) ? $replaced : $contents;
        }

        $position = strrpos($contents, '};');

        if ($position === false) {
            return rtrim($contents) . "\n\n" . $merged . "\n";
        }

        $before = rtrim(substr($contents, 0, $position));

        return $before . "\n\n" . $merged . "\n" . substr($contents, $position);
    }

    private function mergeArrayEntry(string $contents, string $key, string $value): string
    {
        $quoted = "'" . $value . "'";

        if (str_contains($contents, $quoted)) {
            return $contents;
        }

        // Supports both short arrays (`[...]`) and var_export style (`array (...)`).
        $pattern = '/' . preg_quote($key, '/') . "'?\\s*=>\\s*(\\[|array\\s*\\()/";

        if (preg_match($pattern, $contents) !== 1) {
            return $contents;
        }

        // A string key avoids colliding with numeric keys produced by var_export
        // (`array (0 => ...)`): an unkeyed entry would be overwritten by `0 =>`.
        $arrayKey = "'__bake_" . preg_replace('/[^a-z0-9]+/i', '_', $value) . "'";

        $replaced = preg_replace_callback(
            $pattern,
            static fn (array $matches): string => $matches[0] . "\n        " . $arrayKey . ' => ' . $quoted . ",\n        ",
            $contents,
            1,
        );

        return is_string($replaced) ? $replaced : $contents;
    }

    private function mergeImport(string $contents, string $import): string
    {
        $import = rtrim(trim($import), ';') . ';';

        if (str_contains($contents, $import)) {
            return $contents;
        }

        if (preg_match_all('/^use [^;]+;$/m', $contents, $matches, PREG_OFFSET_CAPTURE) > 0) {
            $last = $matches[0][count($matches[0]) - 1];
            $offset = $last[1] + strlen($last[0]);

            return substr($contents, 0, $offset) . "\n" . $import . substr($contents, $offset);
        }

        $position = strpos($contents, '<?php');

        if ($position === false) {
            return $import . "\n\n" . $contents;
        }

        $position += strlen('<?php');

        return substr($contents, 0, $position) . "\n\n" . $import . substr($contents, $position);
    }

    private function writeAtomic(string $path, string $contents): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new SmileException(sprintf('Direktori "%s" tidak dapat dibuat.', $directory));
        }

        $temporary = tempnam($directory, '.bake');

        if ($temporary === false) {
            throw new SmileException(sprintf('File sementara di "%s" tidak dapat dibuat.', $directory));
        }

        if (file_put_contents($temporary, $contents) === false || !rename($temporary, $path)) {
            @unlink($temporary);

            throw new SmileException(sprintf('File "%s" tidak dapat ditulis.', $path));
        }
    }
}
