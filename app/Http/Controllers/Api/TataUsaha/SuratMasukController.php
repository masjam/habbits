<?php

namespace App\Http\Controllers\Api\TataUsaha;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SuratMasuk;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class SuratMasukController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->input('search');
        $query = SuratMasuk::with('uploader:id,name')->latest();

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('nomor_surat', 'like', "%{$search}%")
                  ->orWhere('pengirim', 'like', "%{$search}%")
                  ->orWhere('perihal', 'like', "%{$search}%");
            });
        }

        $suratMasuk = $query->paginate(min(50, max(1, (int) $request->query('per_page', 10))));

        $ksUser = null;
        try {
            $ksUser = User::role('kepala_sekolah')->first();
        } catch (\Throwable $e) {
            // Fallback if role not configured
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar surat masuk berhasil diambil.',
            'data' => [
                'suratMasuk'    => $suratMasuk,
                'kepalaSekolah' => [
                    'name'  => $ksUser?->name ?? Setting::get('kepsek_nama') ?? 'Kepala Sekolah',
                    'phone' => $ksUser?->phone ?: (Setting::get('kepsek_phone') ?: '6282223527261'),
                ],
                'filters'       => ['search' => $search],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nomor_surat'      => ['required', 'string', 'unique:surat_masuk,nomor_surat', 'regex:/^\\d+\\/\\s*III\\.4\\.AU\\/F\\/\\d{4}$/'],
            'tanggal_surat'    => 'required|date',
            'tanggal_diterima' => 'required|date',
            'pengirim'         => 'required|string',
            'perihal'          => 'required|string',
            'jenis_surat'      => 'nullable|string',
            'perlu_disposisi'  => 'boolean',
            'file'             => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $filePath = $request->hasFile('file')
            ? $request->file('file')->store('surat_masuk', 'local')
            : null;

        $surat = SuratMasuk::create([
            'nomor_surat'      => $validated['nomor_surat'],
            'tanggal_surat'    => $validated['tanggal_surat'],
            'tanggal_diterima' => $validated['tanggal_diterima'],
            'pengirim'         => strip_tags($validated['pengirim']),
            'perihal'          => strip_tags($validated['perihal']),
            'jenis_surat'      => $validated['jenis_surat'] ?? null,
            'perlu_disposisi'  => $validated['perlu_disposisi'] ?? false,
            'file_path'        => $filePath,
            'user_id'          => Auth::id(),
            'status'           => 'baru',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Surat Masuk berhasil ditambahkan.',
            'data'    => $surat,
        ], 201);
    }

    public function update(Request $request, SuratMasuk $suratMasuk)
    {
        $validated = $request->validate([
            'nomor_surat'      => ['required', 'string', 'unique:surat_masuk,nomor_surat,' . $suratMasuk->id, 'regex:/^\\d+\\/\\s*III\\.4\\.AU\\/F\\/\\d{4}$/'],
            'tanggal_surat'    => 'required|date',
            'tanggal_diterima' => 'required|date',
            'pengirim'         => 'required|string',
            'perihal'          => 'required|string',
            'jenis_surat'      => 'nullable|string',
            'perlu_disposisi'  => 'boolean',
            'file'             => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $filePath = $suratMasuk->file_path;
        if ($request->hasFile('file')) {
            $this->deleteFile($filePath);
            $filePath = $request->file('file')->store('surat_masuk', 'local');
        }

        $suratMasuk->update([
            'nomor_surat'      => $validated['nomor_surat'],
            'tanggal_surat'    => $validated['tanggal_surat'],
            'tanggal_diterima' => $validated['tanggal_diterima'],
            'pengirim'         => strip_tags($validated['pengirim']),
            'perihal'          => strip_tags($validated['perihal']),
            'jenis_surat'      => $validated['jenis_surat'] ?? $suratMasuk->jenis_surat,
            'perlu_disposisi'  => $validated['perlu_disposisi'] ?? $suratMasuk->perlu_disposisi,
            'file_path'        => $filePath,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Surat Masuk berhasil diperbarui.',
            'data'    => $suratMasuk->fresh(),
        ]);
    }

    public function destroy(SuratMasuk $suratMasuk)
    {
        $this->deleteFile($suratMasuk->file_path);
        $suratMasuk->delete();

        return response()->json([
            'success' => true,
            'message' => 'Surat Masuk berhasil dihapus.',
        ]);
    }

    private function deleteFile(?string $filePath): void
    {
        if (!$filePath) {
            return;
        }
        if (Storage::disk('local')->exists($filePath)) {
            Storage::disk('local')->delete($filePath);
        } elseif (Storage::disk('public')->exists($filePath)) {
            Storage::disk('public')->delete($filePath);
        }
    }
}
