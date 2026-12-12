<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\UTCDateTime;

/**
 * Lapisan nilai engine-agnostik untuk koneksi 'tenant'.
 *
 * TULIS  : uang -> Decimal128 (MongoDB) / string "123.45" (SQL); tanggal -> Carbon (diubah
 *          paket menjadi UTCDateTime) / string Y-m-d (SQL).
 * BACA   : kembalikan ke representasi kanonik yang SAMA di ketiga engine
 *          (uang = string 2 desimal, tanggal = 'Y-m-d', timestamp = 'Y-m-d H:i:s' UTC).
 *
 * Tanpa lapisan ini, string uang akan ditolak validator MongoDB (bukan decimal) dan
 * float akan merusak presisi — ini titik utama "kesetaraan representasi" antar engine.
 */
class TenantValue
{
    public static function isMongo(): bool
    {
        return config('database.connections.tenant.driver') === 'mongodb';
    }

    public static function uuid(): string
    {
        return (string) Str::orderedUuid();
    }

    /** Desimal presisi tetap untuk disimpan. */
    public static function decimal(BigDecimal|string|int $value, int $scale = 2): Decimal128|string
    {
        $s = (string) BigDecimal::of($value)->toScale($scale, RoundingMode::HalfUp);

        return self::isMongo() ? new Decimal128($s) : $s;
    }

    public static function money(BigDecimal|string|int $value): Decimal128|string
    {
        return self::decimal($value, 2);
    }

    /** Tanggal (tanpa jam) untuk disimpan; selalu UTC supaya konsisten antar engine. */
    public static function date(string|DateTimeInterface $value): CarbonImmutable|string
    {
        $d = CarbonImmutable::parse($value, 'UTC')->startOfDay();

        return self::isMongo() ? $d : $d->format('Y-m-d');
    }

    /* ----------------------------- pembacaan ----------------------------- */

    public static function toMoney(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }

    public static function toDate(mixed $value): string
    {
        if ($value instanceof UTCDateTime) {
            $value = $value->toDateTime();
        }
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }

    public static function toTimestamp(mixed $value): string
    {
        if ($value instanceof UTCDateTime) {
            $value = $value->toDateTime();
        }
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }

    /**
     * Baris hasil query (stdClass dari SQL / array dari MongoDB) -> array kanonik.
     *
     * @param  list<string>  $money  nama kolom bertipe uang/desimal
     * @param  list<string>  $dates  nama kolom bertipe tanggal
     */
    public static function normalize(object|array $row, array $money = [], array $dates = []): array
    {
        $r = (array) $row;
        unset($r['_id']); // paket sudah memetakan _id -> id saat baca; sisa _id dibuang

        foreach ($money as $f) {
            if (array_key_exists($f, $r) && $r[$f] !== null) {
                $r[$f] = self::toMoney($r[$f]);
            }
        }
        foreach ($dates as $f) {
            if (array_key_exists($f, $r) && $r[$f] !== null) {
                $r[$f] = self::toDate($r[$f]);
            }
        }
        foreach (['created_at', 'updated_at'] as $f) {
            if (isset($r[$f])) {
                $r[$f] = self::toTimestamp($r[$f]);
            }
        }

        return $r;
    }
}
