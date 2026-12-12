<?php

namespace App\Console\Commands;

use App\Models\Central\Toko;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GenerateApiKey extends Command
{
    protected $signature = 'tenant:apikey
        {toko_id : UUID toko pada tabel tokos}
        {--revoke-existing : Cabut semua API key aktif toko ini sebelum membuat yang baru}';

    protected $description = 'Membuat API key baru untuk toko (plaintext hanya tampil sekali; yang disimpan hanya hash SHA-256)';

    public function handle(): int
    {
        $id = (string) $this->argument('toko_id');

        if (! Str::isUuid($id)) {
            $this->error('toko_id harus berupa UUID (lihat kolom id di tabel tokos).');
            return self::FAILURE;
        }

        $toko = Toko::find($id);
        if (! $toko) {
            $this->error('Toko tidak ditemukan.');
            return self::FAILURE;
        }

        if ($toko->status !== 'active') {
            $this->warn("Status toko masih '{$toko->status}'. ResolveTenant menolak request sampai statusnya 'active' (jalankan tenant:provision dulu).");
        }

        if ($this->option('revoke-existing')) {
            $dicabut = $toko->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->line("  {$dicabut} API key lama dicabut.");
        }

        $plaintext = 'apk_' . Str::random(48);
        $toko->apiKeys()->create(['key_hash' => hash('sha256', $plaintext)]);

        $this->info("API key untuk toko '{$toko->nama_toko}' ({$toko->engine_db}) berhasil dibuat.");
        $this->newLine();
        $this->line($plaintext);
        $this->newLine();
        $this->warn('Simpan sekarang — key ini TIDAK bisa ditampilkan lagi. Kirim lewat header X-API-KEY.');

        return self::SUCCESS;
    }
}
