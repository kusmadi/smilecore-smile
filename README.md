# smilecore/smile

Generator kode SmileCore: model, controller, service, FormRequest, migration, seeder,
factory, CRUD, API resource, dan relasi. Sumber definisi field ada dua — file schema
`database/schema/<Table>.php` atau introspeksi `information_schema` — dan keduanya
dipetakan ke bentuk yang sama.

## Instalasi

```bash
composer require smilecore/smile
```

Bake dipakai lewat `smilecore/cli`:

```bash
php smile bake                                  # menu interaktif
php smile bake model Student
php smile bake crud Student
php smile bake crud Student --api
php smile bake crud Student --ui --api
php smile bake scaffold
php smile bake relation Student belongsTo ClassRoom
```

## Cara kerja

`SmileCore\Smile\Bake` **tidak menulis file**. Ia membaca proyek (schema, migration,
model yang sudah ada) lalu mengembalikan `GenerationPlan`:

```php
use SmileCore\Smile\Bake;
use SmileCore\Smile\SchemaFile;

$fields = SchemaFile::load('database/schema/Students.php');
$plan = (new Bake($basePath))->model($fields);

$plan->files();       // daftar {path, contents, optional}
$plan->isEmpty();     // true bila tidak ada yang perlu ditulis
$plan->write($basePath, force: false);  // WriteResult
```

Pemisahan rencana dan penulisan inilah yang membuat `--dry-run` jujur: mode itu hanya
mencetak rencana, bukan menulis lalu menghapus.

| Kelas | Peran |
|---|---|
| `Bake` | Membangun rencana untuk setiap mode |
| `Field` / `FieldSet` | Definisi field, cast, aturan validasi, bentuk migration |
| `SchemaFile` | Memuat `database/schema/<Table>.php` |
| `Introspector` | Membaca tabel/kolom/PK/FK/index dari database |
| `GenerationPlan` | Rencana file, blok, import, entri array, catatan |
| `PlannedFile` | Satu file yang akan ditulis |
| `Stubs` | Render stub dari `stubs/` |
| `WriteResult` | Hasil penulisan (ditulis, dilewati, dibackup, konflik) |

## Mode

| Mode | Output |
|---|---|
| `model` | Model + factory + `database/schema/<Table>.php` + migration (bila belum ada) |
| `controller` | Controller + service + FormRequest + entri route |
| `crud` | Model, migration, service, request, controller, route, view PHP |
| `crud --api` | + controller `app/Http/Api/V1`, API resource, `routes/api.php`, stub OpenAPI |
| `crud --ui` | + halaman Svelte 5 (list/detail/form) memakai Aurora UI |
| `scaffold` | Pilih tabel dari database, generate seluruh mode |

Output CRUD selalu mencakup search, filter, sort, pagination, validasi, empty/loading/error
state, dan hook permission (`can:students.view`), bukan hanya list dan form.

## Definisi field

```php
return [
    'table' => 'students',
    'model' => 'Student',
    'timestamps' => true,
    'fields' => [
        'name' => ['type' => 'string', 'length' => 150, 'required' => true, 'index' => true],
        'nis' => ['type' => 'string', 'length' => 20, 'unique' => true],
        'class_room_id' => ['type' => 'foreignId', 'references' => 'class_rooms.id', 'onDelete' => 'restrict'],
        'status' => ['type' => 'enum', 'values' => ['active', 'inactive'], 'default' => 'active'],
    ],
];
```

## Proteksi file developer

1. Sebelum menulis, hash file dibandingkan dengan `bake.lock`.
2. File hasil generate yang sudah diubah developer → pilihan `[s]kip / [b]ackup+diff / [a]bort`,
   default abort.
3. File buatan developer yang bukan hasil generate tidak pernah ditimpa.
4. `--force` tetap membuat `.bak` bertimestamp.
5. File besar (`routes/web.php`) tidak di-merge otomatis; Bake menyisipkan blok bertanda
   `// @bake:students` agar bisa diperbarui/dihapus secara idempoten.

## Test

```bash
SMILE_TEST_DB_PASSWORD=root vendor/bin/phpunit tests/Unit/Smile tests/Integration/BakeCrudTest.php
```

`BakeGeneratorTest` menguji setiap mode dan `--dry-run`; `BakeCrudTest` menguji alur
generate → migrate → CRUD berjalan.

## Dokumentasi

- API PHP publik: [`docs/api-php.md`](../../docs/api-php.md).
- Spesifikasi lengkap: [`docs/architecture/blueprint.md`](../../docs/architecture/blueprint.md) §8.
