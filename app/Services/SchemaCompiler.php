<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint as MongoBlueprint;
use MongoDB\Laravel\Schema\Builder as MongoSchemaBuilder;

/**
 * Menerjemahkan 1 skema kanonik (database/schema/canonical/*.json) menjadi:
 * - CREATE TABLE nyata di MySQL/PostgreSQL (compileSql), atau
 * - createCollection + $jsonSchema validator di MongoDB (compileMongo)
 * Keduanya dijalankan pada koneksi 'tenant' yang sudah di-bind sebelumnya.
 *
 * ATURAN PEMETAAN FISIK (canonical -> engine) — bahan bab desain tesis:
 *  1. uuid/string/enum  -> varchar/enum (SQL)      | bsonType string (+ daftar enum)
 *  2. decimal           -> DECIMAL(p,s) (SQL)      | bsonType decimal (Decimal128) SAJA,
 *                          tidak boleh double/int agar uang tidak pernah float
 *  3. date/datetime     -> DATE/DATETIME (SQL)     | bsonType date
 *  4. nullable          -> NULL (SQL)              | bsonType + 'null' (dan 'null' di enum)
 *  5. primary key 'id'  -> kolom id (SQL)          | field _id (MongoDB). Paket
 *                          laravel-mongodb 5.x otomatis mengubah key root 'id' menjadi
 *                          '_id' saat insert dan membaliknya saat baca, jadi validator
 *                          harus mendeklarasikan _id (bukan id).
 *  6. primary key lain  -> PRIMARY KEY (SQL)       | field biasa + unique index
 */
class SchemaCompiler
{
    public function compileSql(string $entity, array $schema): void
    {
        if (Schema::connection('tenant')->hasTable($entity)) {
            return;
        }

        Schema::connection('tenant')->create($entity, function (Blueprint $table) use ($schema) {
            foreach ($schema['fields'] as $name => $def) {
                $this->applySqlColumn($table, $name, $def);
            }
            $table->timestamps();
        });
    }

    protected function applySqlColumn(Blueprint $table, string $name, array $def): void
    {
        $column = match ($def['type']) {
            'uuid' => $table->uuid($name),
            'string' => $table->string($name, $def['length'] ?? 255),
            'text' => $table->text($name),
            'integer' => $table->integer($name),
            'decimal' => $table->decimal($name, $def['precision'] ?? 18, $def['scale'] ?? 2),
            'boolean' => $table->boolean($name),
            'date' => $table->date($name),
            'datetime' => $table->dateTime($name),
            'enum' => $table->enum($name, $def['values'] ?? []),
            default => $table->string($name),
        };

        if (! empty($def['nullable'])) {
            $column->nullable();
        }

        // Catatan: primary_key majemuk (composite) belum ditangani di sini.
        if (! empty($def['primary_key'])) {
            $table->primary($name);
        }
    }

    public function compileMongo(string $entity, array $schema): void
    {
        /** @var MongoSchemaBuilder $mongoSchema */
        $mongoSchema = Schema::connection('tenant');

        if ($mongoSchema->hasCollection($entity)) {
            return;
        }

        $properties = [];
        $required = [];

        foreach ($schema['fields'] as $name => $def) {
            $physical = $this->mongoFieldName($name, $def);

            $properties[$physical] = $this->mongoBsonType($def);

            // Primary key TETAP wajib; hanya field nullable yang boleh tidak ada.
            if (empty($def['nullable'])) {
                $required[] = $physical;
            }
        }

        $mongoSchema->create($entity, function (MongoBlueprint $collection) use ($schema) {
            foreach ($schema['fields'] as $name => $def) {
                // _id sudah otomatis unik; primary key lain butuh unique index.
                if (! empty($def['primary_key']) && $this->mongoFieldName($name, $def) !== '_id') {
                    $collection->unique($name);
                }
            }
        }, [
            'validator' => [
                '$jsonSchema' => [
                    'bsonType' => 'object',
                    'required' => $required,
                    'properties' => $properties,
                ],
            ],
            // 'moderate': dokumen lama (sebelum validator dipasang) tidak divalidasi ulang saat diupdate.
            'validationLevel' => 'moderate',
            'validationAction' => 'error',
        ]);
    }

    /** Nama field fisik di MongoDB: primary key bernama 'id' dipetakan ke '_id'. */
    protected function mongoFieldName(string $name, array $def): string
    {
        return ($name === 'id' && ! empty($def['primary_key'])) ? '_id' : $name;
    }

    /**
     * Field nullable diberi bsonType tambahan 'null' (MongoDB menganggap null tipe
     * tersendiri). Field enum membawa daftar nilai yang diizinkan (+ null bila
     * nullable) supaya nilai di luar enum DITOLAK seperti di SQL.
     */
    protected function mongoBsonType(array $def): array
    {
        $base = match ($def['type']) {
            'uuid', 'string', 'enum' => 'string',
            'decimal' => 'decimal', // Decimal128 saja — uang tidak boleh double/int
            'date', 'datetime' => 'date',
            'boolean' => 'bool',
            'integer' => 'int',
            default => 'string',
        };

        $nullable = ! empty($def['nullable']);
        $result = ['bsonType' => $nullable ? [$base, 'null'] : $base];

        if ($def['type'] === 'enum' && isset($def['values'])) {
            $values = $def['values'];
            if ($nullable) {
                $values[] = null;
            }
            $result['enum'] = $values;
        }

        return $result;
    }
}
