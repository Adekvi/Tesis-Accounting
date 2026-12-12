<?php

namespace App\Services\Accounting;

use App\Support\TenantValue;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Pembacaan data akuntansi pada koneksi 'tenant'. Seluruh keluaran dinormalisasi lewat
 * TenantValue sehingga JSON-nya identik di MySQL, PostgreSQL, dan MongoDB — dasar
 * pengujian kesetaraan antar-engine.
 *
 * CATATAN: neracaSaldo() mengagregasi di PHP (ambil semua baris jurnal) agar sederhana
 * dan setara antar-engine untuk VERIFIKASI. Agregasi yang efisien per-engine
 * (GROUP BY / $group) adalah bagian Fase 3, bukan di sini.
 */
class LedgerReader
{
    /** Penelusuran: transaksi sumber -> baris jurnal -> baris pajak. */
    public function telusur(string $transaksiId): ?array
    {
        $conn = DB::connection('tenant');

        $trx = $conn->table('transaksi')->where('id', $transaksiId)->first();
        if ($trx === null) {
            return null;
        }

        $jurnal = $conn->table('jurnal')->where('referensi_id', $transaksiId)->get()
            ->map(fn($r) => TenantValue::normalize($r, ['debit', 'kredit'], ['tanggal']))
            ->sortBy([['kode_akun', 'asc'], ['id', 'asc']])
            ->values()
            ->all();

        $pajak = $conn->table('pajak_transaksi')->where('transaksi_id', $transaksiId)->get()
            ->map(fn($r) => TenantValue::normalize($r, ['dasar_pengenaan', 'tarif_persen', 'nilai_pajak']))
            ->values()
            ->all();

        $debit = BigDecimal::zero();
        $kredit = BigDecimal::zero();
        foreach ($jurnal as $j) {
            $debit = $debit->plus($j['debit']);
            $kredit = $kredit->plus($j['kredit']);
        }

        return [
            'transaksi' => TenantValue::normalize($trx, ['subtotal', 'ppn', 'total', 'hpp'], ['tanggal']),
            'jurnal' => $jurnal,
            'pajak' => $pajak,
            'jurnal_seimbang' => $jurnal !== [] && $debit->isEqualTo($kredit),
        ];
    }

    /** Neraca saldo: total debit/kredit & saldo per akun, plus pemeriksaan keseimbangan global. */
    public function neracaSaldo(): array
    {
        $conn = DB::connection('tenant');

        $akun = $conn->table('akun')->get()->keyBy('kode_akun');

        $per = [];
        foreach ($conn->table('jurnal')->where('status', 'posted')->get() as $row) {
            $r = TenantValue::normalize($row, ['debit', 'kredit']);
            $k = $r['kode_akun'];
            $per[$k]['debit'] = ($per[$k]['debit'] ?? BigDecimal::zero())->plus($r['debit']);
            $per[$k]['kredit'] = ($per[$k]['kredit'] ?? BigDecimal::zero())->plus($r['kredit']);
        }
        ksort($per);

        $totalD = BigDecimal::zero();
        $totalK = BigDecimal::zero();
        $rows = [];
        foreach ($per as $kode => $v) {
            $a = (array) ($akun[$kode] ?? []);
            $normalDebit = ($a['saldo_normal'] ?? 'debit') === 'debit';
            $saldo = $normalDebit ? $v['debit']->minus($v['kredit']) : $v['kredit']->minus($v['debit']);

            $rows[] = [
                'kode_akun' => $kode,
                'nama_akun' => $a['nama_akun'] ?? null,
                'saldo_normal' => $a['saldo_normal'] ?? null,
                'debit' => TenantValue::toMoney($v['debit']),
                'kredit' => TenantValue::toMoney($v['kredit']),
                'saldo' => TenantValue::toMoney($saldo),
            ];
            $totalD = $totalD->plus($v['debit']);
            $totalK = $totalK->plus($v['kredit']);
        }

        return [
            'akun' => $rows,
            'total_debit' => TenantValue::toMoney($totalD),
            'total_kredit' => TenantValue::toMoney($totalK),
            'seimbang' => $rows !== [] && $totalD->isEqualTo($totalK),
        ];
    }
}
