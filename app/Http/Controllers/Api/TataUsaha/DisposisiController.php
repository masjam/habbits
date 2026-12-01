<?php

namespace App\Http\Controllers\Api\TataUsaha;

use App\Http\Controllers\Controller;
use App\Models\Disposisi;
use App\Models\Setting;
use App\Models\SuratMasuk;
use App\Models\User;
use App\Notifications\DisposisiNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DisposisiController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->input('search');
        $query = Disposisi::with(['suratMasuk', 'pemberi:id,name', 'penerima:id,name'])->latest();

        if ($search) {
            $query->whereHas('suratMasuk', function ($q) use ($search) {
                $q->where('nomor_surat', 'like', "%{$search}%")
                  ->orWhere('perihal', 'like', "%{$search}%");
            })->orWhereHas('penerima', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        $ksUser = null;
        try {
            $ksUser = User::role('kepala_sekolah')->first();
        } catch (\Throwable $e) {
            // Fallback
        }

        return response()->json([
            'success' => true,
            'message' => 'Data disposisi Tata Usaha berhasil diambil.',
            'data' => [
                'disposisi'           => $query->paginate(min(50, max(1, (int) $request->query('per_page', 10)))),
                'suratMasuk'          => SuratMasuk::where('status', '!=', 'selesai')->get(),
                'suratPerluDisposisi' => SuratMasuk::where('perlu_disposisi', true)->whereDoesntHave('disposisi')->latest()->get(),
                'pegawai'             => User::whereHas('roles', fn($q) => $q->whereIn('name', ['user', 'tata_usaha']))
                    ->orderBy('name')
                    ->get(['id', 'name', 'phone']),
                'kepalaSekolah'       => [
                    'name'  => $ksUser?->name ?? Setting::get('kepsek_nama') ?? 'Kepala Sekolah',
                    'phone' => $ksUser?->phone ?: (Setting::get('kepsek_phone') ?: '6282223527261'),
                ],
                'filters'             => ['search' => $search],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'surat_masuk_id' => 'required|exists:surat_masuk,id',
            'penerima_id'    => 'required|array|min:1',
            'penerima_id.*'  => 'exists:users,id',
            'instruksi'      => 'required|string',
            'batas_waktu'    => 'nullable|date',
        ]);

        $created = [];
        foreach ($validated['penerima_id'] as $pId) {
            $disp = Disposisi::create([
                'surat_masuk_id' => $validated['surat_masuk_id'],
                'pemberi_id'     => Auth::id(),
                'penerima_id'    => $pId,
                'instruksi'      => $validated['instruksi'],
                'batas_waktu'    => $validated['batas_waktu'] ?? null,
                'status'         => 'menunggu',
            ]);
            $created[] = $disp;

            if ($penerima = User::find($pId)) {
                $penerima->notify(new DisposisiNotification($disp));
            }
        }

        $surat = SuratMasuk::find($validated['surat_masuk_id']);
        if ($surat && $surat->status === 'baru') {
            $surat->update(['status' => 'didisposisikan']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Disposisi berhasil dikirim.',
            'data'    => $created,
        ], 201);
    }

    public function update(Request $request, Disposisi $disposisi)
    {
        $validated = $request->validate([
            'surat_masuk_id' => 'required|exists:surat_masuk,id',
            'penerima_id'    => 'required',
            'instruksi'      => 'required|string',
            'batas_waktu'    => 'nullable|date',
        ]);

        $pId = is_array($validated['penerima_id']) ? $validated['penerima_id'][0] : $validated['penerima_id'];

        $disposisi->update([
            'surat_masuk_id' => $validated['surat_masuk_id'],
            'penerima_id'    => $pId,
            'instruksi'      => $validated['instruksi'],
            'batas_waktu'    => $validated['batas_waktu'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Disposisi berhasil diperbarui.',
            'data'    => $disposisi->fresh(['suratMasuk', 'pemberi:id,name', 'penerima:id,name']),
        ]);
    }

    public function destroy(Disposisi $disposisi)
    {
        $disposisi->delete();

        return response()->json([
            'success' => true,
            'message' => 'Disposisi berhasil dihapus.',
        ]);
    }
}
