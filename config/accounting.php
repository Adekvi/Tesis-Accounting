<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Atomic writes
    |--------------------------------------------------------------------------
    | true  : transaksi + jurnal + pajak ditulis dalam 1 database transaction
    |         (MongoDB: wajib replica set, lihat README-FASE-1.md).
    | false : ditulis berurutan tanpa transaksi — HANYA untuk dev/eksperimen
    |         pembanding. Kalau gagal di tengah jalan data bisa setengah tersimpan.
    */
    'atomic_writes' => (bool) env('ACCOUNTING_ATOMIC_WRITES', true),

    /*
    |--------------------------------------------------------------------------
    | PPN
    |--------------------------------------------------------------------------
    | Tarif nominal 12% dengan DPP nilai lain 11/12 dari harga jual untuk BKP/JKP
    | non-mewah (PMK 131/2024) => tarif efektif 11%. Nilai di bawah SENGAJA
    | dijadikan konfigurasi, bukan hardcode, karena aturan pajak bisa berubah.
    | Validasi ulang ke sumber resmi (DJP/Kemenkeu) pada periode penelitian.
    |
    | Untuk BKP mewah: set numerator = denominator = 1 (DPP = harga jual).
    */
    'ppn' => [
        'tarif' => env('ACCOUNTING_PPN_TARIF', '12.00'),
        'dpp_numerator' => (int) env('ACCOUNTING_PPN_DPP_NUM', 11),
        'dpp_denominator' => (int) env('ACCOUNTING_PPN_DPP_DEN', 12),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pemetaan peran akun -> kode_akun (harus ada di COA tiap toko)
    |--------------------------------------------------------------------------
    | Default mengikuti chart of accounts yang ditanam ProvisionTenant.
    */
    'coa' => [
        'kas' => '1.1.01',
        'bank' => '1.1.02',
        'persediaan' => '1.1.03',
        'piutang' => '1.1.04',
        'hutang' => '2.1.01',
        'ppn_keluaran' => '2.1.02',
        'ppn_masukan' => '2.1.03',
        'penjualan' => '4.1.01',
        'hpp' => '5.1.01',
    ],

];
