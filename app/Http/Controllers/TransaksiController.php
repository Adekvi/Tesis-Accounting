<?php

namespace App\Http\Controllers;

use App\Services\Accounting\JournalRules;
use App\Services\Accounting\LedgerReader;
use App\Services\Accounting\PostingService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class TransaksiController extends Controller
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly LedgerReader $ledger,
    ) {}

    /** POST /api/transaksi — posting transaksi -> jurnal double-entry + pajak. */
    public function store(Request $request): JsonResponse
    {
        $nominal = ['regex:/^\d{1,16}(\.\d{1,2})?$/']; // maks 18 digit, 2 desimal (DECIMAL 18,2)

        $data = $request->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'jenis' => ['required', Rule::in(JournalRules::JENIS)],
            'metode_bayar' => ['required', Rule::in(JournalRules::METODE)],
            'subtotal' => ['required', ...$nominal],
            'kena_ppn' => ['sometimes', 'boolean'],
            'hpp' => ['nullable', ...$nominal],
            'pihak' => ['nullable', 'string', 'max:100'],
            'keterangan' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $hasil = $this->posting->post($data);
        } catch (InvalidArgumentException | DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $hasil], 201);
    }

    /** GET /api/transaksi/{id} — penelusuran transaksi -> jurnal -> pajak. */
    public function show(string $id): JsonResponse
    {
        $hasil = $this->ledger->telusur($id);
        abort_if($hasil === null, 404, 'Transaksi tidak ditemukan.');

        return response()->json(['data' => $hasil]);
    }

    /** GET /api/neraca-saldo — total debit/kredit per akun + cek keseimbangan. */
    public function neracaSaldo(): JsonResponse
    {
        return response()->json(['data' => $this->ledger->neracaSaldo()]);
    }
}
