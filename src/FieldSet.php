<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use InvalidArgumentException;
use SmileCore\Support\Str;

/**
 * A table's field set: the single source for model, migration, validation and views.
 *
 * Field definitions come from `database/schema/<table>.php` or from database introspection
 * (blueprint §8.2). Both produce this class, so generators never branch on the source.
 */
final class FieldSet
{
    public const DEFAULT_PER_PAGE = 15;

    /**
     * @param list<Field> $fields
     */
    public function __construct(
        public readonly string $table,
        public readonly string $model,
        public readonly array $fields,
        public readonly bool $timestamps = true,
        public readonly string $primaryKey = 'id',
        public readonly bool $fromDatabase = false,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException(sprintf('Nama tabel tidak valid: "%s".', $table));
        }

        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', Str::classBasename($model)) !== 1) {
            throw new InvalidArgumentException(sprintf('Nama model tidak valid: "%s".', $model));
        }
    }

    /**
     * @param array<string, mixed> $definition
     */
    public static function fromArray(array $definition): self
    {
        $table = $definition['table'] ?? null;
        $model = $definition['model'] ?? null;

        if (!is_string($table) || $table === '') {
            throw new InvalidArgumentException('Definisi schema membutuhkan "table".');
        }

        if (!is_string($model) || $model === '') {
            $model = Str::studly(Str::singular($table));
        }

        $rawFields = $definition['fields'] ?? null;

        if (!is_array($rawFields) || $rawFields === []) {
            throw new InvalidArgumentException(sprintf('Definisi schema "%s" membutuhkan "fields".', $table));
        }

        $fields = [];

        foreach ($rawFields as $name => $fieldDefinition) {
            if (!is_string($name) || !is_array($fieldDefinition)) {
                throw new InvalidArgumentException(sprintf('Field pada "%s" harus berupa array dengan nama kolom.', $table));
            }

            $fields[] = Field::fromArray($name, $fieldDefinition);
        }

        return new self(
            table: $table,
            model: Str::classBasename($model),
            fields: $fields,
            timestamps: ($definition['timestamps'] ?? true) !== false,
            primaryKey: is_string($definition['primaryKey'] ?? null) ? $definition['primaryKey'] : 'id',
        );
    }

    public static function defaultFor(string $model, string $table): self
    {
        return new self($table, Str::classBasename($model), [
            new Field('name', 'string', 150, null, false, false, false, false, null, [], null, true),
        ]);
    }

    /**
     * @return list<string>
     */
    public function fillable(): array
    {
        return array_map(static fn (Field $field): string => $field->name, $this->fields);
    }

    /**
     * @return array<string, string>
     */
    public function casts(): array
    {
        $casts = [];

        foreach ($this->fields as $field) {
            $cast = $field->cast();

            if ($cast !== null) {
                $casts[$field->name] = $cast;
            }
        }

        return $casts;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        $rules = [];

        foreach ($this->fields as $field) {
            $rules[$field->name] = $field->validationRules();
        }

        return $rules;
    }

    /**
     * @return list<string>
     */
    public function columnNames(): array
    {
        return $this->fillable();
    }

    /**
     * @return list<string>
     */
    public function nullableFields(): array
    {
        return array_values(array_map(
            static fn (Field $field): string => $field->name,
            array_filter($this->fields, static fn (Field $field): bool => $field->nullable),
        ));
    }

    public function searchField(): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->isSearchable()) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return list<Field>
     */
    public function filterFields(): array
    {
        return array_values(array_filter($this->fields, static fn (Field $field): bool => $field->isFilterable()));
    }

    /**
     * @return list<string>
     */
    public function sortableColumns(): array
    {
        return array_merge([$this->primaryKey], $this->fillable());
    }

    public function migrationBody(): string
    {
        $lines = ['            $table->id();'];

        foreach ($this->fields as $field) {
            $lines[] = '            ' . $field->migrationLine();
        }

        foreach ($this->fields as $field) {
            $foreignKey = $field->foreignKeyLine();

            if ($foreignKey !== null) {
                $lines[] = '            ' . $foreignKey;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $fields = [];

        foreach ($this->fields as $field) {
            $fields[$field->name] = $field->toArray();
        }

        return [
            'table' => $this->table,
            'model' => $this->model,
            'timestamps' => $this->timestamps,
            'softDeletes' => false,
            'fields' => $fields,
        ];
    }

    /**
     * PHP source for `database/schema/<table>.php`.
     */
    public function toPhpFile(): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\n// Definisi field untuk generator Bake. Ubah file ini, lalu jalankan ulang generator.\nreturn "
            . self::export($this->toArray(), 0)
            . ";\n";
    }

    /**
     * @param array<string, mixed>|list<mixed> $value
     */
    private static function export(array $value, int $depth): string
    {
        $isList = array_keys($value) === range(0, count($value) - 1);
        $indent = str_repeat('    ', $depth);
        $childIndent = str_repeat('    ', $depth + 1);
        $lines = [];

        foreach ($value as $key => $item) {
            $exported = is_array($item) ? self::export($item, $depth + 1) : Field::export($item);
            $lines[] = $childIndent . ($isList ? '' : Field::export((string) $key) . ' => ') . $exported . ',';
        }

        if ($lines === []) {
            return '[]';
        }

        return "[\n" . implode("\n", $lines) . "\n" . $indent . ']';
    }
}
