<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use InvalidArgumentException;
use SmileCore\Database\Schema\ForeignKeyDefinition;
use SmileCore\Support\Str;

/**
 * One generated field: the single shape shared by the schema file, the migration, the model
 * casts, the validation rules and the form input (blueprint §8.2–§8.3).
 */
final class Field
{
    /**
     * @param list<string> $values enum values
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type = 'string',
        public readonly ?int $length = null,
        public readonly ?int $scale = null,
        public readonly bool $nullable = false,
        public readonly bool $unique = false,
        public readonly bool $index = false,
        public readonly bool $hasDefault = false,
        public readonly mixed $default = null,
        public readonly array $values = [],
        public readonly ?string $references = null,
        public readonly bool $required = true,
        public readonly ?string $onDelete = null,
    ) {
    }

    /**
     * @param array<string, mixed> $definition
     */
    public static function fromArray(string $name, array $definition): self
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Nama field tidak valid: "%s".', $name));
        }

        $type = $definition['type'] ?? 'string';

        if (!is_string($type) || $type === '') {
            throw new InvalidArgumentException(sprintf('Field "%s" membutuhkan "type" berupa string.', $name));
        }

        $values = [];

        if (is_array($definition['values'] ?? null)) {
            foreach ($definition['values'] as $value) {
                if (is_scalar($value)) {
                    $values[] = (string) $value;
                }
            }
        }

        $nullable = ($definition['nullable'] ?? false) === true;
        $hasDefault = array_key_exists('default', $definition);
        $required = $definition['required'] ?? (!$nullable && !$hasDefault);
        $onDelete = self::onDeleteAction($name, $definition);

        return new self(
            name: $name,
            type: $type,
            length: self::intOrNull($definition['length'] ?? null),
            scale: self::intOrNull($definition['scale'] ?? null),
            nullable: $nullable,
            unique: ($definition['unique'] ?? false) === true,
            index: ($definition['index'] ?? false) === true,
            hasDefault: $hasDefault,
            default: $definition['default'] ?? null,
            values: $values,
            references: is_string($definition['references'] ?? null) ? $definition['references'] : null,
            required: $required === true,
            onDelete: $onDelete,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $definition = ['type' => $this->type];

        if ($this->length !== null) {
            $definition['length'] = $this->length;
        }

        if ($this->scale !== null) {
            $definition['scale'] = $this->scale;
        }

        if ($this->nullable) {
            $definition['nullable'] = true;
        }

        if ($this->unique) {
            $definition['unique'] = true;
        }

        if ($this->index) {
            $definition['index'] = true;
        }

        if ($this->hasDefault) {
            $definition['default'] = $this->default;
        }

        if ($this->values !== []) {
            $definition['values'] = $this->values;
        }

        if ($this->references !== null) {
            $definition['references'] = $this->references;
        }

        if ($this->onDelete !== null) {
            $definition['onDelete'] = $this->onDelete;
        }

        $computedRequired = !$this->nullable && !$this->hasDefault;

        if ($this->required !== $computedRequired) {
            $definition['required'] = $this->required;
        }

        return $definition;
    }

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->name));
    }

    public function cast(): ?string
    {
        return match ($this->type) {
            'integer', 'bigInteger', 'foreignId' => 'int',
            'boolean' => 'bool',
            'decimal' => 'string',
            'date' => 'date',
            'dateTime', 'timestamp' => 'datetime',
            'json' => 'array',
            default => null,
        };
    }

    /**
     * A foreign key with a known target can be rendered as a dropdown instead of a number.
     */
    public function isRelation(): bool
    {
        return $this->type === 'foreignId' && $this->relationTable() !== null;
    }

    /**
     * Referenced table from `references` (`class_rooms.id` → `class_rooms`).
     */
    public function relationTable(): ?string
    {
        if ($this->references === null || $this->references === '') {
            return null;
        }

        $table = explode('.', $this->references)[0];

        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) === 1 ? $table : null;
    }

    /**
     * Referenced column; defaults to `id` when only a table is given.
     */
    public function relationColumn(): string
    {
        $column = explode('.', (string) $this->references)[1] ?? 'id';

        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) === 1 ? $column : 'id';
    }

    /**
     * Foreign key line for the generated migration, or null when the field has no target.
     * The named table and column are already validated by relationTable()/relationColumn().
     */
    public function foreignKeyLine(): ?string
    {
        $table = $this->relationTable();

        if ($table === null) {
            return null;
        }

        $line = sprintf(
            "\$table->foreign('%s')->references('%s')->on('%s')",
            $this->name,
            $this->relationColumn(),
            $table,
        );

        if ($this->onDelete !== null) {
            $line .= "->onDelete('" . $this->onDelete . "')";
        }

        return $line . ';';
    }

    public function validationRules(): string
    {
        $rules = [];

        if ($this->required) {
            $rules[] = 'required';
        }

        $rules[] = match ($this->type) {
            'text' => 'string',
            'string' => 'string',
            'integer', 'bigInteger', 'foreignId' => 'integer',
            'decimal' => 'numeric',
            'boolean' => 'boolean',
            'date', 'dateTime', 'timestamp' => 'date',
            'json' => 'json',
            'enum' => 'in:' . implode(',', $this->values),
            default => 'string',
        };

        if ($this->type === 'string' && $this->length !== null) {
            $rules[] = 'max:' . $this->length;
        }

        if ($this->type === 'file') {
            $rules[] = 'max:255';
        }

        if ($this->unique) {
            $rules[] = 'unique';
        }

        if ($this->type === 'decimal' && $this->length !== null) {
            $rules[] = 'max:' . str_repeat('9', $this->length) . ($this->scale !== null && $this->scale > 0 ? '.' . str_repeat('9', $this->scale) : '');
        }

        return implode('|', $rules);
    }

    /**
     * HTML input kind used by the generated form.
     */
    public function inputType(): string
    {
        return match ($this->type) {
            'text', 'json', 'richText' => 'textarea',
            'integer', 'bigInteger', 'foreignId', 'decimal' => 'number',
            'boolean', 'enum' => 'select',
            'date' => 'date',
            'dateTime', 'timestamp' => 'datetime-local',
            default => 'text',
        };
    }

    public function isNumeric(): bool
    {
        return in_array($this->type, ['integer', 'bigInteger', 'foreignId', 'decimal'], true);
    }

    public function isSearchable(): bool
    {
        return in_array($this->type, ['string', 'text'], true);
    }

    public function isFilterable(): bool
    {
        return in_array($this->type, ['boolean', 'enum'], true);
    }

    /**
     * One statement inside the generated migration's `create()` callback.
     */
    public function migrationLine(): string
    {
        $line = match ($this->type) {
            'text' => sprintf("\$table->text('%s')", $this->name),
            'integer' => sprintf("\$table->integer('%s')", $this->name),
            'bigInteger' => sprintf("\$table->bigInteger('%s')", $this->name),
            'foreignId' => sprintf("\$table->foreignId('%s')", $this->name),
            'boolean' => sprintf("\$table->boolean('%s')", $this->name),
            'decimal' => sprintf("\$table->decimal('%s', %d, %d)", $this->name, $this->length ?? 10, $this->scale ?? 2),
            'date' => sprintf("\$table->date('%s')", $this->name),
            'dateTime' => sprintf("\$table->dateTime('%s')", $this->name),
            'timestamp' => sprintf("\$table->timestamp('%s')", $this->name),
            'json' => sprintf("\$table->json('%s')", $this->name),
            'file' => sprintf("\$table->string('%s', 255)", $this->name),
            'richText' => sprintf("\$table->text('%s')", $this->name),
            'enum' => sprintf("\$table->enum('%s', [%s])", $this->name, $this->quotedValues()),
            default => sprintf("\$table->string('%s', %d)", $this->name, $this->length ?? 255),
        };

        if ($this->nullable) {
            $line .= '->nullable()';
        }

        if ($this->unique) {
            $line .= '->unique()';
        } elseif ($this->index && $this->type !== 'foreignId') {
            $line .= '->index()';
        }

        if ($this->hasDefault) {
            $line .= '->default(' . self::export($this->default) . ')';
        }

        return $line . ';';
    }

    /**
     * PHP expression used by a generated factory definition.
     */
    public function factoryValue(): string
    {
        return match ($this->type) {
            'integer', 'bigInteger', 'foreignId' => 'random_int(1, 50)',
            'decimal' => 'number_format(random_int(100, 100000) / 100, 2, \'.\', \'\')',
            'boolean' => '(bool) random_int(0, 1)',
            'date' => "gmdate('Y-m-d', random_int(0, 31536000) + time())",
            'dateTime', 'timestamp' => "gmdate('Y-m-d H:i:s', random_int(0, 31536000) + time())",
            'json' => "['contoh' => 'nilai']",
            'file' => "'uploads/contoh.pdf'",
            'richText' => "'**Contoh** teks'",
            'enum' => $this->values === [] ? "'contoh'" : self::export($this->values[0]),
            'text' => "'Contoh " . $this->label() . " " . "' . bin2hex(random_bytes(3))",
            default => $this->length !== null && $this->length <= 12
                ? "'" . strtoupper(substr($this->name, 0, 3)) . "' . random_int(100, 999)"
                : "'Contoh " . $this->label() . " ' . bin2hex(random_bytes(3))",
        };
    }

    public static function export(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value) . "'";
    }

    /**
     * Reads `onDelete` and checks it against the actions MySQL accepts. `onDelete` without
     * `references` would produce a constraint with no target, so it is rejected.
     *
     * @param array<string, mixed> $definition
     */
    private static function onDeleteAction(string $name, array $definition): ?string
    {
        if (!array_key_exists('onDelete', $definition)) {
            return null;
        }

        $action = $definition['onDelete'];
        $references = $definition['references'] ?? null;

        if (!is_string($references) || $references === '') {
            throw new InvalidArgumentException(sprintf(
                'Field "%s" memakai "onDelete" tanpa "references".',
                $name,
            ));
        }

        if (!is_string($action)) {
            throw new InvalidArgumentException(sprintf('Field "%s" membutuhkan "onDelete" berupa string.', $name));
        }

        return ForeignKeyDefinition::normalizeAction($action);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function quotedValues(): string
    {
        return implode(', ', array_map(
            static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'",
            $this->values,
        ));
    }
}
