<?php

namespace App\Services\Accounting;

use Brick\Math\BigDecimal;

/**
 * Aturan jurnal otomatis (rule-based): jenis transaksi + metode bayar -> baris
 * debit/kredit. Murni logika (tanpa akses database), sehingga hasilnya sama
 * untuk MySQL, PostgreSQL, maupun MongoDB.
 *
 * Konvensi:
 *  - subtotal = harga jual/beli SEBELUM PPN; total = subtotal + ppn
 *  - metode 'cash' -> akun Kas, 'transfer' -> akun Bank, 'kredit' -> Hutang
 *    (keluarga pembelian) atau Piutang (keluarga penjualan)
 *  - hpp (opsional, hanya penjualan/retur_jual) mengakui harga pokok penjualan
 *    sekaligus mengurangi/menambah persediaan
 */
class JournalRules
{
    public const JENIS = [
        'pembelian',
        'penjualan',
        'retur_beli',
        'retur_jual',
        'pelunasan_beli',
        'pelunasan_jual',
    ];

    public const METODE = ['cash', 'transfer', 'kredit'];

    /** Nilai enum jurnal.sumber_transaksi untuk tiap jenis transaksi. */
    public static function sumber(string $jenis): string
    {
        return match ($jenis) {
            'pembelian' => 'pembelian',
            'penjualan' => 'penjualan',
            'retur_beli', 'retur_jual' => 'retur',
            'pelunasan_beli', 'pelunasan_jual' => 'pelunasan',
            default => throw new \InvalidArgumentException("Jenis transaksi '{$jenis}' tidak dikenal."),
        };
    }

    /**
     * @return list<array{kode_akun: string, debit: BigDecimal, kredit: BigDecimal, keterangan: string}>
     */
    public static function build(
        string $jenis,
        string $metode,
        BigDecimal $subtotal,
        BigDecimal $ppn,
        BigDecimal $total,
        ?BigDecimal $hpp = null,
    ): array {
        $coa = config('accounting.coa');
        $likuid = $metode === 'transfer' ? $coa['bank'] : $coa['kas'];

        $lines = [];
        $add = function (string $akun, string $sisi, BigDecimal $nilai, string $ket) use (&$lines): void {
            if ($nilai->isZero()) {
                return; // baris bernilai nol (mis. PPN 0) tidak dijurnalkan
            }
            $lines[] = [
                'kode_akun' => $akun,
                'debit' => $sisi === 'D' ? $nilai : BigDecimal::zero(),
                'kredit' => $sisi === 'K' ? $nilai : BigDecimal::zero(),
                'keterangan' => $ket,
            ];
        };

        $lawanBeli = $metode === 'kredit' ? $coa['hutang'] : $likuid;
        $lawanJual = $metode === 'kredit' ? $coa['piutang'] : $likuid;

        switch ($jenis) {
            case 'pembelian':
                $add($coa['persediaan'], 'D', $subtotal, 'Pembelian - persediaan');
                $add($coa['ppn_masukan'], 'D', $ppn, 'Pembelian - PPN masukan');
                $add($lawanBeli, 'K', $total, 'Pembelian - pembayaran/hutang');
                break;

            case 'retur_beli':
                $add($lawanBeli, 'D', $total, 'Retur beli - pengembalian dana/hutang');
                $add($coa['persediaan'], 'K', $subtotal, 'Retur beli - persediaan');
                $add($coa['ppn_masukan'], 'K', $ppn, 'Retur beli - PPN masukan');
                break;

            case 'pelunasan_beli':
                $add($coa['hutang'], 'D', $total, 'Pelunasan hutang dagang');
                $add($likuid, 'K', $total, 'Pelunasan hutang - pembayaran');
                break;

            case 'penjualan':
                $add($lawanJual, 'D', $total, 'Penjualan - penerimaan/piutang');
                $add($coa['penjualan'], 'K', $subtotal, 'Penjualan - pendapatan');
                $add($coa['ppn_keluaran'], 'K', $ppn, 'Penjualan - PPN keluaran');
                if ($hpp !== null) {
                    $add($coa['hpp'], 'D', $hpp, 'Penjualan - harga pokok');
                    $add($coa['persediaan'], 'K', $hpp, 'Penjualan - persediaan keluar');
                }
                break;

            case 'retur_jual':
                $add($coa['penjualan'], 'D', $subtotal, 'Retur jual - pendapatan');
                $add($coa['ppn_keluaran'], 'D', $ppn, 'Retur jual - PPN keluaran');
                $add($lawanJual, 'K', $total, 'Retur jual - pengembalian dana/piutang');
                if ($hpp !== null) {
                    $add($coa['persediaan'], 'D', $hpp, 'Retur jual - persediaan kembali');
                    $add($coa['hpp'], 'K', $hpp, 'Retur jual - koreksi harga pokok');
                }
                break;

            case 'pelunasan_jual':
                $add($likuid, 'D', $total, 'Pelunasan piutang - penerimaan');
                $add($coa['piutang'], 'K', $total, 'Pelunasan piutang dagang');
                break;

            default:
                throw new \InvalidArgumentException("Jenis transaksi '{$jenis}' tidak dikenal.");
        }

        return $lines;
    }
}
