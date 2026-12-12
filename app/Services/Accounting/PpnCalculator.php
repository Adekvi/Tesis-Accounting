<?php

namespace App\Services\Accounting;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Perhitungan PPN murni (tanpa akses database) supaya hasilnya identik di
 * semua engine dan mudah diuji. Semua angka memakai BigDecimal (bukan float).
 *
 *   DPP  = harga jual x (numerator / denominator)      [DPP nilai lain]
 *   PPN  = tarif% x DPP
 *
 * PPN dihitung langsung dari harga jual (tidak dari DPP yang sudah dibulatkan)
 * lalu dibulatkan SATU kali (half-up, 2 desimal), supaya tidak ada galat
 * pembulatan ganda. DPP yang dicatat dibulatkan terpisah hanya untuk keperluan
 * penelusuran (pajak_transaksi.dasar_pengenaan).
 */
class PpnCalculator
{
    public function __construct(
        private readonly BigDecimal $tarif,
        private readonly int $numerator,
        private readonly int $denominator,
    ) {
        if ($numerator < 1 || $denominator < 1) {
            throw new \InvalidArgumentException('Numerator/denominator DPP harus bilangan bulat positif.');
        }
    }

    public static function fromConfig(): self
    {
        return new self(
            BigDecimal::of((string) config('accounting.ppn.tarif')),
            (int) config('accounting.ppn.dpp_numerator'),
            (int) config('accounting.ppn.dpp_denominator'),
        );
    }

    /**
     * @return array{dpp: BigDecimal, tarif: BigDecimal, ppn: BigDecimal}
     */
    public function hitung(BigDecimal $hargaJual): array
    {
        $dpp = $hargaJual
            ->multipliedBy($this->numerator)
            ->dividedBy($this->denominator, 2, RoundingMode::HalfUp);

        $ppn = $hargaJual
            ->multipliedBy($this->numerator)
            ->multipliedBy($this->tarif)
            ->dividedBy($this->denominator * 100, 2, RoundingMode::HalfUp);

        return [
            'dpp' => $dpp,
            'tarif' => $this->tarif->toScale(2, RoundingMode::HalfUp),
            'ppn' => $ppn,
        ];
    }
}
