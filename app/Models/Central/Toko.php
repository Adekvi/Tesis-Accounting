<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Registry master toko/apotek (database central, PostgreSQL).
 * HasUuids: UUID di-generate otomatis saat create() — tidak perlu Str::uuid() manual lagi.
 */
class Toko extends Model
{
    use HasUuids;

    protected $connection = 'central';

    protected $table = 'tokos';

    protected $fillable = [
        'nama_toko',
        'engine_db',
        'nama_database',
        'host',
        'port',
        'status',
    ];

    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKeys::class, 'toko_id');
    }
}
