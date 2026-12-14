<?php

declare(strict_types=1);

namespace SmileCore\Smile;

use SmileCore\Smile\Exception\FileNotFoundException;
use SmileCore\Foundation\Version;
use SmileCore\Support\Str;

/**
 * Builds generation plans for every Bake mode (blueprint §8.4).
 *
 * This class never writes: it reads the project (schema files, existing migrations and
 * models) and returns a GenerationPlan, which the caller validates and writes. Keeping the
 * decision layer separate is what makes `--dry-run` honest.
 */
final class Bake
{
    private readonly Stubs $stubs;

    public function __construct(private readonly string $basePath, ?Stubs $stubs = null)
    {
        $this->stubs = $stubs ?? Stubs::default();
    }

    public function model(FieldSet $fields): GenerationPlan
    {
        $plan = new GenerationPlan();
        $names = $this->names($fields);
        $model = $fields->model;
        $table = $fields->table;

        $plan->addFile(
            'app/Models/' . $model . '.php',
            $this->stubs->render('model', $names),
        );

        $plan->addFile(
            'database/factories/' . $model . 'Factory.php',
            $this->stubs->render('factory', $names + [
                '{{FACTORY_FIELDS}}' => $this->factoryFields($fields),
            ]),
        );

        $plan->addFile('database/schema/' . $table . '.php', $fields->toPhpFile(), true);

        $migration = $fields->fromDatabase ? null : $this->migrationFor($fields);

        if ($migration === null) {
            $plan->note(sprintf('Migration untuk tabel %s tidak dibuat%s.', $table, $fields->fromDatabase ? ' karena tabel sudah ada di database' : ' karena sudah ada'));
        } else {
            $plan->addFile($migration[0], $migration[1]);
        }

        return $plan;
    }

    /**
     * @param bool $withApi generate the JSON API alongside the server-rendered CRUD
     */
    public function crud(FieldSet $fields, bool $withApi = false): GenerationPlan
    {
        $plan = $this->model($fields);
        $names = $this->names($fields);
        $model = $fields->model;
        $table = $fields->table;

        $plan->addFile(
            'app/Exceptions/ValidationException.php',
            $this->stubs->render('validation-exception', []),
            true,
        );

        // Only created when the project has no layout yet; an existing layout is never touched.
        $plan->addFile(
            'resources/views/layouts/app.php',
            $this->stubs->render('layout', []),
            true,
        );

        $plan->addFile(
            'app/Services/' . $model . 'Service.php',
            $this->stubs->render('service', $names),
        );

        $plan->addFile(
            'app/Controllers/' . $model . 'Controller.php',
            $this->stubs->render('controller', $names),
        );

        $views = [
            'index' => 'view-index',
            'show' => 'view-show',
            'create' => 'view-create',
            'edit' => 'view-edit',
            '_form' => 'view-form',
        ];

        foreach ($views as $file => $stub) {
            $plan->addFile(
                'resources/views/' . $table . '/' . $file . '.php',
                $this->stubs->render($stub, $names),
            );
        }

        $plan->addBlock('routes/web.php', $table, $this->webRoutes($names), $this->routesTemplate());
        $plan->addImport('routes/web.php', 'use App\\Controllers\\' . $model . 'Controller;');

        if ($withApi) {
            $this->addApiFiles($plan, $fields, $names);
        }

        return $plan;
    }

    public function api(FieldSet $fields): GenerationPlan
    {
        $plan = $this->model($fields);
        $this->addApiFiles($plan, $fields, $this->names($fields));

        return $plan;
    }

    /**
     * @param string $type belongsTo|hasMany|hasOne
     */
    public function relation(string $modelName, string $type, string $related, ?string $foreignKey = null): GenerationPlan
    {
        $plan = new GenerationPlan();
        $model = Str::studly($modelName);
        $relatedClass = Str::studly($related);

        if (!in_array($type, ['belongsTo', 'hasMany', 'hasOne'], true)) {
            $type = 'belongsTo';
        }

        $path = $this->basePath . '/app/Models/' . $model . '.php';

        if (!is_file($path)) {
            throw FileNotFoundException::forPath($this->relative($path));
        }

        $method = lcfirst($relatedClass);
        $contents = (string) file_get_contents($path);

        if (preg_match('/function\\s+' . preg_quote($method, '/') . '\\s*\\(/', $contents) === 1) {
            $plan->note(sprintf('Relasi %s::%s() sudah ada; model tidak diubah.', $model, $method));

            return $plan;
        }

        $relationClass = match ($type) {
            'hasMany' => 'HasMany',
            'hasOne' => 'HasOne',
            default => 'BelongsTo',
        };

        $arguments = '\\App\\Models\\' . $relatedClass . '::class';

        if ($foreignKey !== null && $foreignKey !== '') {
            $arguments .= ", '" . $foreignKey . "'";
        }

        $code = sprintf(
            "    public function %s(): \\SmileCore\\Database\\Orm\\Relations\\%s\n"
            . "    {\n"
            . "        return \$this->%s(%s);\n"
            . "    }\n",
            $method,
            $relationClass,
            $type,
            $arguments,
        );

        $position = strrpos($contents, '}');

        if ($position === false) {
            throw FileNotFoundException::forPath($this->relative($path));
        }

        $updated = rtrim(substr($contents, 0, $position)) . "\n\n" . $code . "}\n";

        $plan->addFile($this->relative($path), $updated);
        $plan->note(sprintf(
            'Contoh pemakaian: %s::query()->with(\'%s\')->get()',
            $model,
            $method,
        ));

        $schema = (new SchemaFile($this->basePath))->load(Str::tableName($model));

        if ($schema !== null) {
            $plan->note(sprintf(
                'Tambahkan field relasi ke database/schema/%s.php bila kolomnya belum ada.',
                Str::tableName($model),
            ));
        }

        return $plan;
    }

    public function migration(string $name): GenerationPlan
    {
        $plan = new GenerationPlan();
        $name = Str::snake(str_replace(['-', ' '], '_', $name));
        $table = Str::plural((string) preg_replace('/^create_/', '', $name));

        $plan->addFile(
            sprintf('database/migrations/%s_%s.php', gmdate('Y_m_d_His'), $name),
            $this->stubs->render('migration', [
                '{{TABLE}}' => $table,
                '{{MIGRATION_BODY}}' => '            // Tambahkan kolom di sini.',
                '{{TIMESTAMPS}}' => '',
            ]),
        );

        return $plan;
    }

    public function controller(string $name): GenerationPlan
    {
        $plan = new GenerationPlan();
        $class = str_ends_with($name, 'Controller') ? $name : $name . 'Controller';

        $plan->addFile(
            'app/Controllers/' . $class . '.php',
            $this->stubs->render('controller-simple', [
                '{{CLASS}}' => $class,
                '{{LABEL}}' => str_ends_with($class, 'Controller') ? substr($class, 0, -10) : $class,
            ]),
        );

        return $plan;
    }

    /**
     * @return array{0: string, 1: string}|null relative path and contents
     */
    private function migrationFor(FieldSet $fields): ?array
    {
        $pattern = "/create\\(\\s*['\"]" . preg_quote($fields->table, '/') . "['\"]/";
        $files = glob($this->basePath . '/database/migrations/*.php') ?: [];

        foreach ($files as $file) {
            if (preg_match($pattern, (string) file_get_contents($file)) === 1) {
                return null;
            }
        }

        return [
            sprintf('database/migrations/%s_create_%s_table.php', gmdate('Y_m_d_His'), $fields->table),
            $this->stubs->render('migration', [
                '{{TABLE}}' => $fields->table,
                '{{MIGRATION_BODY}}' => $fields->migrationBody(),
                '{{TIMESTAMPS}}' => $fields->timestamps ? '            $table->timestamps();' : '',
            ]),
        ];
    }

    /**
     * @param array<string, string> $names
     */
    private function addApiFiles(GenerationPlan $plan, FieldSet $fields, array $names): void
    {
        $model = $fields->model;
        $namespace = 'App\\Http\\Api\\V1';

        $plan->addFile(
            'app/Http/Api/V1/' . $model . 'Controller.php',
            $this->stubs->render('api-controller', $names),
        );

        $plan->addFile(
            'app/Http/Api/V1/' . $model . 'Resource.php',
            $this->stubs->render('api-resource', $names),
        );

        $plan->addBlock('routes/api.php', $fields->table . '-api', $this->apiRoutes($names), $this->routesTemplate());
        $plan->addImport('routes/api.php', 'use ' . $namespace . '\\' . $model . 'Controller;');
        $plan->addArrayEntry('config/http.php', 'routes', 'routes/api.php');
        // API stateless tidak mengirim token CSRF form; endpoint-nya dikecualikan dari
        // pemeriksaan CSRF dan diamankan lewat autentikasi API saat fitur itu tersedia.
        $plan->addArrayEntry('config/security.php', 'csrf_except', 'api/*');
        $plan->addFile('docs/openapi/' . $fields->table . '.json', $this->openApi($fields));
    }

    /**
     * @return array<string, string>
     */
    private function names(FieldSet $fields): array
    {
        $model = $fields->model;
        $table = $fields->table;
        $label = ucwords(str_replace('_', ' ', Str::snake($model)));

        return [
            '{{MODEL}}' => $model,
            '{{TABLE}}' => $table,
            '{{ROUTE}}' => str_replace('_', '-', $table),
            '{{ROUTE_NAME}}' => $table,
            '{{VIEW}}' => $table,
            '{{LABEL}}' => $label,
            '{{LABEL_PLURAL}}' => ucwords(str_replace('_', ' ', $table)),
            '{{SEARCH_LABEL}}' => $fields->searchField()?->label() ?? 'data',
            '{{FILLABLE}}' => $this->exportList($fields->fillable()),
            '{{CASTS}}' => $this->exportAssoc($fields->casts()),
            '{{RULES}}' => $this->exportAssoc($fields->rules()),
            '{{NULLABLE}}' => $this->exportList($fields->nullableFields()),
            '{{SORTABLE}}' => $this->exportList($fields->sortableColumns()),
            '{{DEFAULT_SORT}}' => $fields->primaryKey,
            '{{SEARCH_QUERY}}' => $this->searchQuery($fields),
            '{{FILTER_QUERY}}' => $this->filterQuery($fields),
            '{{FILTER_INPUTS}}' => $this->filterInputs($fields),
            '{{FORM_FIELDS}}' => $this->formFields($fields),
            '{{COLUMN_HEADERS}}' => $this->columnHeaders($fields),
            '{{ROW_CELLS}}' => $this->rowCells($fields),
            '{{SHOW_FIELDS}}' => $this->showFields($fields),
            '{{RESOURCE_FIELDS}}' => $this->resourceFields($fields),
            '{{MIGRATION_BODY}}' => $fields->migrationBody(),
            '{{TIMESTAMPS}}' => $fields->timestamps ? '            $table->timestamps();' : '',
        ];
    }

    private function searchQuery(FieldSet $fields): string
    {
        $field = $fields->searchField();

        if ($field === null) {
            return '            // Tidak ada kolom teks; pencarian dilewati.';
        }

        return "            \$query->where('" . $field->name . "', 'like', '%' . \$search . '%');";
    }

    private function filterQuery(FieldSet $fields): string
    {
        $blocks = [];

        foreach ($fields->filterFields() as $field) {
            $variable = 'filter' . Str::studly($field->name);
            $values = $field->type === 'boolean' ? ['1', '0'] : $field->values;
            $valuesPhp = '[' . implode(', ', array_map(
                static fn (string $value): string => Field::export($value),
                $values,
            )) . ']';

            $blocks[] = "        \${$variable} = (string) (\$filters['{$field->name}'] ?? '');\n\n"
                . "        if (in_array(\${$variable}, {$valuesPhp}, true)) {\n"
                . "            \$query->where('{$field->name}', \${$variable});\n"
                . '        }';
        }

        return $blocks === []
            ? '        // Tidak ada kolom enum/boolean untuk filter.'
            : implode("\n\n", $blocks);
    }

    private function filterInputs(FieldSet $fields): string
    {
        $inputs = [];

        foreach ($fields->filterFields() as $field) {
            $options = $field->type === 'boolean'
                ? ['1' => 'Ya', '0' => 'Tidak']
                : array_combine($field->values, $field->values);

            $lines = [
                '    <label>' . htmlspecialchars($field->label(), ENT_QUOTES) . "\n",
                '        <select name="' . $field->name . '">',
                '            <option value="">Semua</option>',
            ];

            foreach ($options as $value => $label) {
                $value = (string) $value;
                $lines[] = sprintf(
                    '            <option value="%s"<?= (string) ($filters[\'%s\'] ?? \'\') === \'%s\' ? \' selected\' : \'\' ?>>%s</option>',
                    htmlspecialchars($value, ENT_QUOTES),
                    $field->name,
                    htmlspecialchars($value, ENT_QUOTES),
                    htmlspecialchars((string) $label, ENT_QUOTES),
                );
            }

            $lines[] = '        </select>';
            $lines[] = '    </label>';

            $inputs[] = implode("\n", $lines);
        }

        return implode("\n", $inputs);
    }

    private function formFields(FieldSet $fields): string
    {
        $markup = [];

        foreach ($fields->fields as $field) {
            $markup[] = $this->formField($field);
        }

        return implode("\n", $markup);
    }

    private function formField(Field $field): string
    {
        $name = $field->name;
        $label = htmlspecialchars($field->label(), ENT_QUOTES);
        $required = $field->required ? ' required' : '';

        if ($field->inputType() === 'select') {
            $lines = ['    <label>' . $label, '        <select name="' . $name . '">', '            <option value="">—</option>'];

            if ($field->type === 'boolean') {
                $lines[] = "            <option value=\"1\"<?= filter_var(\$row['{$name}'] ?? false, FILTER_VALIDATE_BOOL) ? ' selected' : '' ?>>Ya</option>";
                $lines[] = "            <option value=\"0\"<?= array_key_exists('{$name}', \$row) && !filter_var(\$row['{$name}'], FILTER_VALIDATE_BOOL) ? ' selected' : '' ?>>Tidak</option>";
            } else {
                foreach ($field->values as $value) {
                    $escaped = htmlspecialchars($value, ENT_QUOTES);
                    $lines[] = sprintf(
                        "            <option value=\"%s\"<?= (string) (\$row['%s'] ?? '') === '%s' ? ' selected' : '' ?>>%s</option>",
                        $escaped,
                        $name,
                        $escaped,
                        $escaped,
                    );
                }
            }

            $lines[] = '        </select>';
            $lines[] = '    </label>';

            return implode("\n", $lines);
        }

        if ($field->inputType() === 'textarea') {
            $value = $field->type === 'json'
                ? "\$this->e(is_array(\$row['{$name}'] ?? null) ? (string) json_encode(\$row['{$name}']) : (string) (\$row['{$name}'] ?? ''))"
                : "\$this->e((string) (\$row['{$name}'] ?? ''))";

            return "    <label>{$label}\n"
                . "        <textarea name=\"{$name}\"{$required}><?= {$value} ?></textarea>\n"
                . '    </label>';
        }

        $type = $field->inputType();
        $value = match ($type) {
            'date' => "\$this->e(substr((string) (\$row['{$name}'] ?? ''), 0, 10))",
            'datetime-local' => "\$this->e(str_replace(' ', 'T', substr((string) (\$row['{$name}'] ?? ''), 0, 16)))",
            default => "\$this->e((string) (\$row['{$name}'] ?? ''))",
        };

        $attributes = '';

        if ($field->type === 'string' && $field->length !== null) {
            $attributes .= ' maxlength="' . $field->length . '"';
        }

        if ($field->isNumeric()) {
            $attributes .= $field->type === 'decimal'
                ? ' step="0.01"'
                : ' step="1"';
        }

        return "    <label>{$label}\n"
            . "        <input type=\"{$type}\" name=\"{$name}\" value=\"<?= {$value} ?>\"{$attributes}{$required}>\n"
            . '    </label>';
    }

    private function columnHeaders(FieldSet $fields): string
    {
        $headers = ['<th>ID</th>'];

        foreach ($fields->fields as $field) {
            $headers[] = '<th>' . htmlspecialchars($field->label(), ENT_QUOTES) . '</th>';
        }

        return implode('', $headers);
    }

    private function rowCells(FieldSet $fields): string
    {
        $cells = ["                        <td><?= \$this->e(\$row['" . $fields->primaryKey . "'] ?? '') ?></td>"];

        foreach ($fields->fields as $field) {
            if ($field->type === 'boolean') {
                $cells[] = "                        <td><?= filter_var(\$row['{$field->name}'] ?? false, FILTER_VALIDATE_BOOL) ? 'Ya' : 'Tidak' ?></td>";

                continue;
            }

            if ($field->type === 'json') {
                $cells[] = "                        <td><?= \$this->e(is_array(\$row['{$field->name}'] ?? null) ? (string) json_encode(\$row['{$field->name}']) : (string) (\$row['{$field->name}'] ?? '')) ?></td>";

                continue;
            }

            $cells[] = "                        <td><?= \$this->e(\$row['{$field->name}'] ?? '') ?></td>";
        }

        return implode("\n", $cells);
    }

    private function showFields(FieldSet $fields): string
    {
        $rows = ['            <tr><th>ID</th><td><?= $this->e($row[\'' . $fields->primaryKey . '\'] ?? \'\') ?></td></tr>'];

        foreach ($fields->fields as $field) {
            if ($field->type === 'boolean') {
                $rows[] = "            <tr><th>{$field->label()}</th><td><?= filter_var(\$row['{$field->name}'] ?? false, FILTER_VALIDATE_BOOL) ? 'Ya' : 'Tidak' ?></td></tr>";

                continue;
            }

            if ($field->type === 'json') {
                $rows[] = "            <tr><th>{$field->label()}</th><td><?= \$this->e(is_array(\$row['{$field->name}'] ?? null) ? (string) json_encode(\$row['{$field->name}']) : (string) (\$row['{$field->name}'] ?? '')) ?></td></tr>";

                continue;
            }

            $rows[] = "            <tr><th>{$field->label()}</th><td><?= \$this->e(\$row['{$field->name}'] ?? '') ?></td></tr>";
        }

        return implode("\n", $rows);
    }

    private function resourceFields(FieldSet $fields): string
    {
        $lines = [];

        foreach ($fields->fields as $field) {
            $lines[] = match (true) {
                in_array($field->type, ['integer', 'bigInteger', 'foreignId'], true) => sprintf(
                    "            '%s' => isset(\$row['%s']) ? (int) \$row['%s'] : null,",
                    $field->name,
                    $field->name,
                    $field->name,
                ),
                $field->type === 'boolean' => sprintf(
                    "            '%s' => (bool) (\$row['%s'] ?? false),",
                    $field->name,
                    $field->name,
                ),
                $field->type === 'decimal' => sprintf(
                    "            '%s' => isset(\$row['%s']) ? (string) \$row['%s'] : null,",
                    $field->name,
                    $field->name,
                    $field->name,
                ),
                $field->type === 'json' => sprintf(
                    "            '%s' => is_string(\$row['%s'] ?? null) ? json_decode(\$row['%s'], true) : (\$row['%s'] ?? null),",
                    $field->name,
                    $field->name,
                    $field->name,
                    $field->name,
                ),
                default => sprintf(
                    "            '%s' => \$row['%s'] ?? null,",
                    $field->name,
                    $field->name,
                ),
            };
        }

        return implode("\n", $lines);
    }

    private function factoryFields(FieldSet $fields): string
    {
        $lines = [];

        foreach ($fields->fields as $field) {
            $lines[] = sprintf(
                "            '%s' => %s,",
                $field->name,
                $field->factoryValue(),
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string> $names
     */
    private function webRoutes(array $names): string
    {
        $controller = $names['{{MODEL}}'] . 'Controller';
        $route = $names['{{ROUTE}}'];
        $name = $names['{{ROUTE_NAME}}'];

        return implode("\n", [
            "\$router->get('/{$route}', [{$controller}::class, 'index'])->name('{$name}.index');",
            "\$router->get('/{$route}/create', [{$controller}::class, 'create'])->name('{$name}.create');",
            "\$router->post('/{$route}', [{$controller}::class, 'store'])->name('{$name}.store');",
            "\$router->get('/{$route}/{id}', [{$controller}::class, 'show'])->where('id', '\\d+')->name('{$name}.show');",
            "\$router->get('/{$route}/{id}/edit', [{$controller}::class, 'edit'])->where('id', '\\d+')->name('{$name}.edit');",
            "\$router->post('/{$route}/{id}', [{$controller}::class, 'update'])->where('id', '\\d+')->name('{$name}.update');",
            "\$router->post('/{$route}/{id}/delete', [{$controller}::class, 'destroy'])->where('id', '\\d+')->name('{$name}.destroy');",
        ]);
    }

    /**
     * @param array<string, string> $names
     */
    private function apiRoutes(array $names): string
    {
        $controller = $names['{{MODEL}}'] . 'Controller';
        $route = $names['{{ROUTE}}'];
        $name = $names['{{ROUTE_NAME}}'];

        return implode("\n", [
            "\$router->get('/api/v1/{$route}', [{$controller}::class, 'index'])->name('api.{$name}.index');",
            "\$router->post('/api/v1/{$route}', [{$controller}::class, 'store'])->name('api.{$name}.store');",
            "\$router->get('/api/v1/{$route}/{id}', [{$controller}::class, 'show'])->where('id', '\\d+')->name('api.{$name}.show');",
            "\$router->post('/api/v1/{$route}/{id}', [{$controller}::class, 'update'])->where('id', '\\d+')->name('api.{$name}.update');",
            "\$router->delete('/api/v1/{$route}/{id}', [{$controller}::class, 'destroy'])->where('id', '\\d+')->name('api.{$name}.destroy');",
        ]);
    }

    private function routesTemplate(): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nuse SmileCore\\Routing\\Router;\n\nreturn function (Router \$router): void {\n};\n";
    }

    private function openApi(FieldSet $fields): string
    {
        $properties = ['id' => ['type' => 'integer']];

        foreach ($fields->fields as $field) {
            $definition = match ($field->type) {
                'integer', 'bigInteger', 'foreignId' => ['type' => 'integer'],
                'decimal' => ['type' => 'number'],
                'boolean' => ['type' => 'boolean'],
                'date', 'dateTime', 'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                'json' => ['type' => 'object'],
                'enum' => ['type' => 'string', 'enum' => $field->values],
                default => ['type' => 'string'],
            };

            $properties[$field->name] = $definition;
        }

        $slug = str_replace('_', '-', $fields->table);
        $label = ucwords(str_replace('_', ' ', $fields->table));

        $paths = [
            '/api/v1/' . $slug => [
                'get' => [
                    'summary' => 'Daftar ' . $label,
                    'parameters' => [
                        ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']],
                        ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'Daftar ' . $label]],
                ],
                'post' => [
                    'summary' => 'Buat ' . $label,
                    'responses' => ['201' => ['description' => 'Dibuat'], '422' => ['description' => 'Validasi gagal']],
                ],
            ],
            '/api/v1/' . $slug . '/{id}' => [
                'get' => [
                    'summary' => 'Detail ' . $label,
                    'responses' => ['200' => ['description' => 'Detail'], '404' => ['description' => 'Tidak ditemukan']],
                ],
                'post' => [
                    'summary' => 'Perbarui ' . $label,
                    'responses' => ['200' => ['description' => 'Diperbarui'], '422' => ['description' => 'Validasi gagal']],
                ],
                'delete' => [
                    'summary' => 'Hapus ' . $label,
                    'responses' => ['204' => ['description' => 'Dihapus']],
                ],
            ],
        ];

        return (string) json_encode([
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'SmileCore API — ' . $label,
                'version' => Version::CURRENT,
            ],
            'paths' => $paths,
            'components' => [
                'schemas' => [
                    $fields->model => [
                        'type' => 'object',
                        'properties' => $properties,
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * @param list<string> $values
     */
    private function exportList(array $values): string
    {
        return '[' . implode(', ', array_map(
            static fn (string $value): string => Field::export($value),
            $values,
        )) . ']';
    }

    /**
     * @param array<string, string> $values
     */
    private function exportAssoc(array $values): string
    {
        if ($values === []) {
            return '[]';
        }

        $lines = [];

        foreach ($values as $key => $value) {
            $lines[] = '        ' . Field::export($key) . ' => ' . Field::export($value) . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n    ]";
    }

    private function relative(string $path): string
    {
        return ltrim(str_replace($this->basePath, '', $path), '/');
    }
}
