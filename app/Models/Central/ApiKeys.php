<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * API key per toko. Yang disimpan hanya hash SHA-256 (key_hash), tidak pernah plaintext.
 */
class ApiKeys extends Model
{
    protected $connection = 'central';

    protected $table = 'api_keys';

    protected $fillable = ['toko_id', 'key_hash', 'revoked_at'];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    public function toko(): BelongsTo
    {
        return $this->belongsTo(Toko::class, 'toko_id');
    }
}
