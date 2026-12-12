<?php

namespace App\Services\Accounting;

use App\Support\TenantValue;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Memposting 1 transaksi operasional menjadi:
 *   transaksi (header) -> jurnal (baris debit/kredit, seimbang) -> pajak_transaksi (PPN)
 * pada koneksi 'tenant' yang sudah di-bind ResolveTenant. Kode yang sama berjalan di
 * MySQL, PostgreSQL, dan MongoDB; perbedaan engine disembunyikan di TenantValue.
 *
 * Konvensi pajak: pajak_transaksi.dasar_pengenaan & nilai_pajak BERTANDA — retur dicatat
 * negatif, sehingga SUM per periode/arah langsung menghasilkan nilai netto.
 */
class PostingService
{
    public function __construct(private readonly PpnCalculator $ppnCalculator) {}

    /**
     * @param  array{tanggal:string, jenis:string, metode_bayar:string, subtotal:string|int|float,
     *               kena_ppn?:bool, hpp?:string|int|float|null, pihak?:?string, keterangan?:?string}  $in
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException|DomainException  untuk input/aturan yang melanggar
     */
    public function post(array $in): array
    {
        $jenis = $in['jenis'];
        $metode = $in['metode_bayar'];

        if (! in_array($jenis, JournalRules::JENIS, true)) {
            throw new InvalidArgumentException("Jenis transaksi '{$jenis}' tidak dikenal.");
        }
        if (! in_array($metode, JournalRules::METODE, true)) {
            throw new InvalidArgumentException("Metode bayar '{$metode}' tidak dikenal.");
        }

        $isPelunasan = str_starts_with($jenis, 'pelunasan_');
        if ($isPelunasan && $metode === 'kredit') {
            throw new InvalidArgumentException('Pelunasan tidak boleh memakai metode_bayar "kredit".');
        }

        $subtotal = BigDecimal::of((string) $in['subtotal'])->toScale(2, RoundingMode::HalfUp);
        if (! $subtotal->isPositive()) {
            throw new InvalidArgumentException('Subtotal harus lebih besar dari 0.');
        }

        $hpp = null;
        if (isset($in['hpp']) && $in['hpp'] !== '') {
            if (! in_array($jenis, ['penjualan', 'retur_jual'], true)) {
                throw new InvalidArgumentException('hpp hanya berlaku untuk penjualan/retur_jual.');
            }
            $hpp = BigDecimal::of((string) $in['hpp'])->toScale(2, RoundingMode::HalfUp);
            if (! $hpp->isPositive()) {
                $hpp = null;
            }
        }

        // Pajak: pelunasan tidak menimbulkan PPN baru (PPN sudah diakui pada transaksi asal).
        $kenaPpn = ! $isPelunasan && ($in['kena_ppn'] ?? true);
        $tarif = BigDecimal::zero()->toScale(2);
        $dpp = BigDecimal::zero()->toScale(2);
        $ppn = BigDecimal::zero()->toScale(2);
        if ($kenaPpn) {
            ['dpp' => $dpp, 'tarif' => $tarif, 'ppn' => $ppn] = $this->ppnCalculator->hitung($subtotal);
        }
        $total = $subtotal->plus($ppn);

        // Jurnal + invarian double-entry.
        $lines = JournalRules::build($jenis, $metode, $subtotal, $ppn, $total, $hpp);
        $this->assertBalanced($lines);
        $this->assertAccountsExist($lines);

        $tanggal = CarbonImmutable::parse($in['tanggal'], 'UTC')->startOfDay();
        $trxId = TenantValue::uuid();
        $nomorJurnal = TenantValue::uuid();
        $now = now();
        $sumber = JournalRules::sumber($jenis);

        $conn = DB::connection('tenant');

        $persist = function () use (
            $conn,
            $in,
            $jenis,
            $metode,
            $subtotal,
            $ppn,
            $total,
            $hpp,
            $dpp,
            $tarif,
            $lines,
            $tanggal,
            $trxId,
            $nomorJurnal,
            $now,
            $sumber,
        ): void {
            $conn->table('transaksi')->insert([
                'id' => $trxId,
                'tanggal' => TenantValue::date($tanggal),
                'jenis' => $jenis,
                'metode_bayar' => $metode,
                'subtotal' => TenantValue::money($subtotal),
                'ppn' => TenantValue::money($ppn),
                'total' => TenantValue::money($total),
                'hpp' => $hpp ? TenantValue::money($hpp) : null,
                'pihak' => $in['pihak'] ?? null,
                'keterangan' => $in['keterangan'] ?? null,
                'status' => 'posted',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $conn->table('jurnal')->insert(array_map(fn(array $l) => [
                'id' => TenantValue::uuid(),
                'nomor_jurnal' => $nomorJurnal,
                'tanggal' => TenantValue::date($tanggal),
                'kode_akun' => $l['kode_akun'],
                'debit' => TenantValue::money($l['debit']),
                'kredit' => TenantValue::money($l['kredit']),
                'keterangan' => $l['keterangan'],
                'sumber_transaksi' => $sumber,
                'referensi_id' => $trxId,
                'status' => 'posted',
                'created_at' => $now,
                'updated_at' => $now,
            ], $lines));

            if (! $ppn->isZero()) {
                $retur = in_array($jenis, ['retur_beli', 'retur_jual'], true);
                $arah = in_array($jenis, ['pembelian', 'retur_beli'], true) ? 'masukan' : 'keluaran';

                $conn->table('pajak_transaksi')->insert([
                    'id' => TenantValue::uuid(),
                    'jenis_pajak' => 'PPN',
                    'arah' => $arah,
                    'transaksi_id' => $trxId,
                    'dasar_pengenaan' => TenantValue::money($retur ? $dpp->negated() : $dpp),
                    'tarif_persen' => TenantValue::decimal($tarif, 2),
                    'nilai_pajak' => TenantValue::money($retur ? $ppn->negated() : $ppn),
                    'periode_pajak' => $tanggal->format('Y-m'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        };

        // Atomik: ketiga tulisan berhasil semua atau tidak sama sekali.
        // MongoDB mensyaratkan replica set (lihat README-FASE-1.md).
        config('accounting.atomic_writes') ? $conn->transaction($persist) : $persist();

        return [
            'transaksi_id' => $trxId,
            'nomor_jurnal' => $nomorJurnal,
            'jenis' => $jenis,
            'metode_bayar' => $metode,
            'tanggal' => $tanggal->format('Y-m-d'),
            'subtotal' => (string) $subtotal,
            'ppn' => (string) $ppn,
            'total' => (string) $total,
            'jurnal' => array_map(fn(array $l) => [
                'kode_akun' => $l['kode_akun'],
                'debit' => (string) $l['debit']->toScale(2),
                'kredit' => (string) $l['kredit']->toScale(2),
                'keterangan' => $l['keterangan'],
            ], $lines),
        ];
    }

    /** @param list<array{debit: BigDecimal, kredit: BigDecimal}> $lines */
    private function assertBalanced(array $lines): void
    {
        $debit = BigDecimal::zero();
        $kredit = BigDecimal::zero();
        foreach ($lines as $l) {
            $debit = $debit->plus($l['debit']);
            $kredit = $kredit->plus($l['kredit']);
        }

        if ($lines === [] || ! $debit->isEqualTo($kredit)) {
            throw new DomainException("Jurnal tidak seimbang (debit {$debit} != kredit {$kredit}); transaksi dibatalkan.");
        }
    }

    /** @param list<array{kode_akun: string}> $lines */
    private function assertAccountsExist(array $lines): void
    {
        $dipakai = array_values(array_unique(array_column($lines, 'kode_akun')));

        $ada = DB::connection('tenant')->table('akun')
            ->whereIn('kode_akun', $dipakai)
            ->pluck('kode_akun')
            ->all();

        $hilang = array_diff($dipakai, $ada);
        if ($hilang !== []) {
            throw new DomainException(
                'Akun belum tersedia di COA toko ini: ' . implode(', ', $hilang)
                    . '. Pastikan sudah di-provision atau sesuaikan config/accounting.php (coa).'
            );
        }
    }
}
