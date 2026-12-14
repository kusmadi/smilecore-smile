<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use SmileCore\Smile\Exception\TableNotFoundException;
use SmileCore\Database\Connection\Connection;
use SmileCore\Support\Str;

/**
 * Maps an existing table to a FieldSet through `information_schema` (blueprint §8.3, §20).
 *
 * The mapping is intentionally conservative: an unsupported MySQL type becomes a string in
 * the generated code instead of guessing a cast or a validation rule that would reject real
 * data.
 */
final class Introspector
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        $rows = $this->connection->select(
            'select table_name as name from information_schema.tables '
            . 'where table_schema = ? and table_type = ? and table_name <> ? order by table_name',
            [$this->connection->database(), 'BASE TABLE', 'migrations'],
        );

        return array_values(array_map(
            static fn (array $row): string => (string) $row['name'],
            $rows,
        ));
    }

    public function table(string $table): FieldSet
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new TableNotFoundException(sprintf('Nama tabel tidak valid: "%s".', $table));
        }

        // MySQL returns information_schema column names in upper case; aliases keep the
        // mapping readable and stable across MariaDB/MySQL.
        $columns = $this->connection->select(
            'select column_name as name, data_type as data_type, column_type as column_type, '
            . 'is_nullable as is_nullable, column_default as column_default, column_key as column_key, '
            . 'extra as extra from information_schema.columns '
            . 'where table_schema = ? and table_name = ? order by ordinal_position',
            [$this->connection->database(), $table],
        );

        if ($columns === []) {
            throw TableNotFoundException::forTable($table);
        }

        $indexes = $this->indexes($table);
        $foreignKeys = $this->foreignKeys($table);
        $jsonColumns = $this->jsonColumns($table);
        $primaryKey = 'id';
        $timestamps = false;
        $fields = [];

        foreach ($columns as $column) {
            $name = (string) $column['name'];
            $columnKey = (string) $column['column_key'];
            $extra = strtolower((string) $column['extra']);

            if ($columnKey === 'PRI') {
                $primaryKey = $name;

                continue;
            }

            if (in_array($name, ['created_at', 'updated_at'], true)) {
                $timestamps = true;

                continue;
            }

            if ($name === 'deleted_at' || str_contains($extra, 'generated')) {
                continue;
            }

            $fields[] = $this->field(
                $column,
                $indexes[$name] ?? [],
                $foreignKeys[$name] ?? null,
                $jsonColumns[$name] ?? false,
            );
        }

        if ($fields === []) {
            throw new TableNotFoundException(sprintf('Tabel "%s" tidak memiliki kolom yang dapat di-generate.', $table));
        }

        return new FieldSet(
            table: $table,
            model: Str::studly(Str::singular($table)),
            fields: $fields,
            timestamps: $timestamps,
            primaryKey: $primaryKey,
            fromDatabase: true,
        );
    }

    /**
     * @param array<string, mixed> $column
     * @param array{index?: bool, unique?: bool} $index
     * @param array{table: string, column: string, onDelete: ?string}|null $reference
     * @param bool $json MariaDB menyimpan `json` sebagai `longtext` + `json_valid(...)`
     */
    private function field(array $column, array $index, ?array $reference, bool $json = false): Field
    {
        $references = $reference === null
            ? null
            : $reference['table'] . '.' . $reference['column'];

        $name = (string) $column['name'];
        $dataType = strtolower((string) $column['data_type']);
        $columnType = strtolower((string) $column['column_type']);
        $nullable = (string) $column['is_nullable'] === 'YES';
        $default = $column['column_default'];
        $hasDefault = $default !== null;

        if (is_string($default) && preg_match('/^(current_timestamp|now\(\))/i', $default) === 1) {
            $hasDefault = false;
        }

        [$type, $length, $scale, $values] = $this->mapType($dataType, $columnType);

        if ($json) {
            $type = 'json';
            $length = null;
            $scale = null;
        }

        if ($references !== null && $type === 'string') {
            $type = 'foreignId';
        }

        if (str_ends_with($name, '_id') && in_array($type, ['integer', 'bigInteger'], true)) {
            $type = 'foreignId';
        }

        if ($type === 'boolean' && $hasDefault) {
            $default = (bool) (int) $default;
        }

        return new Field(
            name: $name,
            type: $type,
            length: $length,
            scale: $scale,
            nullable: $nullable,
            unique: ($index['unique'] ?? false) === true,
            index: ($index['index'] ?? false) === true,
            hasDefault: $hasDefault,
            default: $default,
            values: $values,
            references: $references,
            required: !$nullable && !$hasDefault,
            onDelete: $reference['onDelete'] ?? null,
        );
    }

    /**
     * @return array{0: string, 1: int|null, 2: int|null, 3: list<string>}
     */
    private function mapType(string $dataType, string $columnType): array
    {
        if ($dataType === 'varchar' || $dataType === 'char') {
            return ['string', $this->length($columnType) ?? 255, null, []];
        }

        if (str_contains($dataType, 'text')) {
            return ['text', null, null, []];
        }

        if ($dataType === 'tinyint' && str_contains($columnType, '(1)')) {
            return ['boolean', null, null, []];
        }

        if (in_array($dataType, ['int', 'mediumint', 'smallint'], true)) {
            return ['integer', null, null, []];
        }

        if ($dataType === 'bigint') {
            return ['bigInteger', null, null, []];
        }

        if ($dataType === 'decimal' || $dataType === 'numeric') {
            [$precision, $scale] = $this->precisionAndScale($columnType);

            return ['decimal', $precision, $scale, []];
        }

        if ($dataType === 'date') {
            return ['date', null, null, []];
        }

        if ($dataType === 'datetime') {
            return ['dateTime', null, null, []];
        }

        if ($dataType === 'timestamp') {
            return ['timestamp', null, null, []];
        }

        if ($dataType === 'json') {
            return ['json', null, null, []];
        }

        if ($dataType === 'enum') {
            return ['enum', null, null, $this->enumValues($columnType)];
        }

        return ['string', 255, null, []];
    }

    /**
     * @return array<string, array{index?: bool, unique?: bool}>
     */
    private function indexes(string $table): array
    {
        $rows = $this->connection->select(
            'select column_name as name, non_unique as non_unique from information_schema.statistics '
            . 'where table_schema = ? and table_name = ?',
            [$this->connection->database(), $table],
        );

        $indexes = [];

        foreach ($rows as $row) {
            $column = (string) $row['name'];
            $indexes[$column]['index'] = true;

            if ((int) $row['non_unique'] === 0) {
                $indexes[$column]['unique'] = true;
            }
        }

        return $indexes;
    }

    /**
     * Foreign keys of one table, including the delete rule. RESTRICT and NO ACTION are
     * MySQL's default, so they stay null and the generated schema keeps no extra option.
     *
     * @return array<string, array{table: string, column: string, onDelete: ?string}>
     */
    private function foreignKeys(string $table): array
    {
        $rows = $this->connection->select(
            'select k.column_name as name, k.referenced_table_name as ref_table, '
            . 'k.referenced_column_name as ref_column, r.delete_rule as delete_rule '
            . 'from information_schema.key_column_usage k '
            . 'join information_schema.referential_constraints r '
            . 'on r.constraint_schema = k.constraint_schema and r.constraint_name = k.constraint_name '
            . 'where k.table_schema = ? and k.table_name = ? and k.referenced_table_name is not null',
            [$this->connection->database(), $table],
        );

        $references = [];

        foreach ($rows as $row) {
            $rule = strtolower(trim((string) ($row['delete_rule'] ?? '')));

            $references[(string) $row['name']] = [
                'table' => (string) $row['ref_table'],
                'column' => (string) $row['ref_column'],
                'onDelete' => in_array($rule, ['cascade', 'set null', 'set default'], true) ? $rule : null,
            ];
        }

        return $references;
    }

    /**
     * MariaDB menyimpan `json` sebagai `longtext` ditambah constraint `json_valid(<kolom>)`,
     * sehingga `data_type` saja menghilangkan cast JSON. MySQL memakai tipe `json` asli dan
     * tidak membuat constraint ini, jadi peta hanya mengisi kolom yang benar-benar JSON.
     *
     * @return array<string, true>
     */
    private function jsonColumns(string $table): array
    {
        $rows = $this->connection->select(
            'select tc.constraint_name as constraint_name, cc.check_clause as check_clause '
            . 'from information_schema.table_constraints tc '
            . 'join information_schema.check_constraints cc '
            . 'on cc.constraint_schema = tc.constraint_schema '
            . 'and cc.constraint_name = tc.constraint_name '
            . "where tc.table_schema = ? and tc.table_name = ? and tc.constraint_type = 'CHECK'",
            [$this->connection->database(), $table],
        );

        $columns = [];

        foreach ($rows as $row) {
            $clause = trim((string) $row['check_clause']);

            if (preg_match('/^json_valid\(`?([A-Za-z_][A-Za-z0-9_]*)`?\)$/i', $clause, $matches) === 1) {
                $columns[$matches[1]] = true;
            }
        }

        return $columns;
    }

    private function length(string $columnType): ?int
    {
        return preg_match('/\((\d+)\)/', $columnType, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function precisionAndScale(string $columnType): array
    {
        if (preg_match('/\((\d+),(\d+)\)/', $columnType, $matches) === 1) {
            return [(int) $matches[1], (int) $matches[2]];
        }

        return [10, 2];
    }

    /**
     * @return list<string>
     */
    private function enumValues(string $columnType): array
    {
        if (preg_match('/^enum\((.*)\)$/', $columnType, $matches) !== 1) {
            return [];
        }

        preg_match_all("/'((?:[^']|'')*)'/", $matches[1], $values);

        return array_map(
            static fn (string $value): string => str_replace("''", "'", $value),
            $values[1],
        );
    }
}
