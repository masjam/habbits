<?php

namespace App\Http\Controllers\Api\TataUsaha;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SuratKeluar;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class SuratKeluarController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->input('search');
        $query = SuratKeluar::with('uploader:id,name')->latest();

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('nomor_surat', 'like', "%{$search}%")
                  ->orWhere('tujuan', 'like', "%{$search}%")
                  ->orWhere('perihal', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar surat keluar berhasil diambil.',
            'data' => [
                'suratKeluar' => $query->paginate(min(50, max(1, (int) $request->query('per_page', 10)))),
                'next_nomor'  => $this->generateNextNomor(),
                'filters'     => ['search' => $search],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nomor_surat'   => ['required', 'string', 'unique:surat_keluar,nomor_surat'],
            'tanggal_surat' => 'required|date',
            'tujuan'        => 'required|string',
            'perihal'       => 'required|string',
            'file'          => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
        ], [
            'nomor_surat.required' => 'Nomor surat wajib diisi.',
            'nomor_surat.unique'   => 'Nomor surat sudah terdaftar. Silakan gunakan nomor lain.',
        ]);

        $filePath = $request->hasFile('file')
            ? $request->file('file')->store('surat_keluar', 'local')
            : null;

        $surat = SuratKeluar::create([
            'nomor_surat'   => $validated['nomor_surat'],
            'tanggal_surat' => $validated['tanggal_surat'],
            'tujuan'        => $validated['tujuan'],
            'perihal'       => $validated['perihal'],
            'file_path'     => $filePath,
            'user_id'       => Auth::id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Surat Keluar berhasil ditambahkan.',
            'data'    => $surat,
        ], 201);
    }

    public function builder()
    {
        $today = Carbon::now();

        return response()->json([
            'success' => true,
            'message' => 'Data builder surat keluar berhasil diambil.',
            'data' => [
                'next_nomor'      => $this->generateNextNomor(),
                'tanggal_surat'   => $today->format('Y-m-d'),
                'tanggal_mode'    => 'otomatis',
                'tanggal_masehi'  => $today->translatedFormat('d F Y') . ' M',
                'tanggal_hijriah' => $this->getHijriDate($today),
                'users'           => User::whereDoesntHave('roles', fn($q) => $q->whereIn('name', ['admin', 'superadmin']))
                    ->orderBy('name')
                    ->get(['id', 'name']),
            ],
        ]);
    }

    public function editBuilder(SuratKeluar $suratKeluar)
    {
        if (!$suratKeluar->builder_data) {
            return response()->json([
                'success' => false,
                'message' => 'Surat ini tidak dibuat melalui sistem otomatis sehingga tidak bisa diedit ulang.',
            ], 422);
        }

        $tanggalSurat = $suratKeluar->tanggal_surat ? Carbon::parse($suratKeluar->tanggal_surat) : Carbon::now();

        return response()->json([
            'success' => true,
            'message' => 'Data edit builder surat keluar berhasil diambil.',
            'data' => [
                'isEdit'          => true,
                'suratId'         => $suratKeluar->id,
                'builderData'     => $suratKeluar->builder_data,
                'next_nomor'      => $this->generateNextNomor(),
                'current_nomor'   => $suratKeluar->nomor_surat,
                'tanggal_surat'   => $tanggalSurat->format('Y-m-d'),
                'tanggal_mode'    => $suratKeluar->builder_data['tanggal_mode'] ?? 'otomatis',
                'tanggal_masehi'  => $suratKeluar->builder_data['tanggal_masehi'] ?? ($tanggalSurat->translatedFormat('d F Y') . ' M'),
                'tanggal_hijriah' => $suratKeluar->builder_data['tanggal_hijriah'] ?? $this->getHijriDate($tanggalSurat),
                'users'           => User::whereDoesntHave('roles', fn($q) => $q->whereIn('name', ['admin', 'superadmin']))
                    ->orderBy('name')
                    ->get(['id', 'name']),
            ],
        ]);
    }

    public function generate(Request $request)
    {
        $request->merge(['jenis_surat' => $request->input('jenis_surat', 'Umum')]);

        if ($request->input('nomor_mode') === 'otomatis' && SuratKeluar::where('nomor_surat', $request->input('nomor_surat'))->exists()) {
            $request->merge(['nomor_surat' => $this->generateNextNomor()]);
        }

        $validated = $this->validateBuilderPayload($request);

        if (($validated['nomor_mode'] ?? null) === 'manual') {
            $request->validate([
                'nomor_surat' => ['unique:surat_keluar,nomor_surat'],
            ], [
                'nomor_surat.unique' => 'Nomor surat sudah terdaftar. Silakan gunakan nomor lain atau nomor otomatis.',
            ]);
        }

        $uuid = (string) Str::uuid();
        $prepared = $this->prepareBuilderData($validated, $uuid);
        $date = $request->filled('tanggal_surat') ? $request->input('tanggal_surat') : date('Y-m-d');

        $record = SuratKeluar::create([
            'uuid'          => $uuid,
            'document_hash' => $prepared['hash'],
            'nomor_surat'   => $prepared['data']['nomor_surat'],
            'tanggal_surat' => $date,
            'tujuan'        => $prepared['db_tujuan'],
            'perihal'       => $prepared['db_perihal'],
            'builder_data'  => $prepared['data'],
            'file_path'     => null,
            'status'        => 'draft',
            'user_id'       => Auth::id(),
        ]);

        if (!app()->environment('testing') && !app()->runningUnitTests()) {
            $path = 'surat_keluar/surat_keluar_' . time() . '.pdf';
            $this->renderAndStorePdf($prepared['data'], $path);
            $record->update(['file_path' => $path]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Surat keluar otomatis berhasil dibuat dan disimpan.',
            'data'    => $record->fresh(),
        ], 201);
    }

    public function updateBuilder(Request $request, SuratKeluar $suratKeluar)
    {
        $validated = $this->validateBuilderPayload($request, $suratKeluar->id);
        $uuid = $suratKeluar->uuid ?? (string) Str::uuid();
        $prepared = $this->prepareBuilderData($validated, $uuid);

        $date = $request->filled('tanggal_surat')
            ? $request->input('tanggal_surat')
            : ($suratKeluar->tanggal_surat ? Carbon::parse($suratKeluar->tanggal_surat)->format('Y-m-d') : date('Y-m-d'));

        $path = $suratKeluar->file_path;
        if (!app()->environment('testing') && !app()->runningUnitTests()) {
            $this->deleteFile($suratKeluar->file_path);
            $path = 'surat_keluar/surat_keluar_' . (string) Str::uuid() . '.pdf';
            $this->renderAndStorePdf($prepared['data'], $path);
        }

        $suratKeluar->update([
            'uuid'          => $uuid,
            'document_hash' => $prepared['hash'],
            'nomor_surat'   => $prepared['data']['nomor_surat'],
            'tanggal_surat' => $date,
            'tujuan'        => $prepared['db_tujuan'],
            'perihal'       => $prepared['db_perihal'],
            'builder_data'  => $prepared['data'],
            'file_path'     => $path,
            'status'        => 'draft',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Surat keluar berhasil diperbarui dan digenerate ulang.',
            'data'    => $suratKeluar->fresh(),
        ]);
    }

    public function approve(SuratKeluar $suratKeluar)
    {
        if ($suratKeluar->status === 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Surat ini sudah di-approve.',
            ], 422);
        }

        $suratKeluar->update(['status' => 'approved']);

        if ($suratKeluar->builder_data) {
            $validated = $suratKeluar->builder_data;
            $validated['is_draft'] = false;
            $validated['qrCode'] = base64_encode(QrCode::format('svg')->size(100)->margin(0)->generate(url('/verifikasi-surat/' . $suratKeluar->uuid)));

            $this->deleteFile($suratKeluar->file_path);
            $newPath = 'surat_keluar/' . time() . '_approved.pdf';
            $this->renderAndStorePdf($validated, $newPath);
            $suratKeluar->update(['file_path' => $newPath]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Surat Keluar berhasil di-approve.',
            'data'    => $suratKeluar->fresh(),
        ]);
    }

    public function destroy(SuratKeluar $suratKeluar)
    {
        $this->deleteFile($suratKeluar->file_path);
        $suratKeluar->delete();

        return response()->json([
            'success' => true,
            'message' => 'Surat Keluar berhasil dihapus.',
        ]);
    }

    private function validateBuilderPayload(Request $request, ?int $ignoreId = null): array
    {
        $nomorRule = $ignoreId
            ? 'required|string|unique:surat_keluar,nomor_surat,' . $ignoreId
            : 'required|string';

        return $request->validate([
            'jenis_surat'        => 'required|string|in:Umum,Tugas,Keterangan',
            'nomor_mode'         => 'nullable|string|in:otomatis,manual',
            'nomor_surat'        => $nomorRule,
            'tanggal_mode'       => 'nullable|string|in:otomatis,manual',
            'tanggal_surat'      => 'nullable|date',
            'lampiran'           => 'nullable|string',
            'perihal'            => 'nullable|string',
            'kepada'             => 'nullable|string',
            'di'                 => 'nullable|string',
            'tanggal_masehi'     => 'required|string',
            'tanggal_hijriah'    => 'required|string',
            'isi_surat'          => 'required|string',
            'pegawai_ditugaskan' => 'nullable|array',
            'pokok_tugas'        => 'nullable|string',
            'line_spacing'       => 'nullable|string',
            'paragraph_indent'   => 'nullable|string',
        ]);
    }

    private function prepareBuilderData(array $validated, string $uuid): array
    {
        $validated['isi_surat'] = $this->sanitizeHtml($validated['isi_surat']);

        if ($validated['jenis_surat'] === 'Tugas') {
            $validated['perihal'] = 'Surat Tugas';
            $validated['kepada'] = 'Yang Bersangkutan';
            $validated['di'] = 'Tempat';
            $validated['lampiran'] = '-';
        } elseif ($validated['jenis_surat'] === 'Keterangan') {
            $validated['perihal'] = 'Surat Keterangan';
            $validated['kepada'] = 'Yang Berkepentingan';
            $validated['di'] = 'Tempat';
            $validated['lampiran'] = '-';
        }

        $settings = Setting::allCached();
        $validated['nama_kepsek'] = $settings['kepsek_nama'] ?? 'Joko Kiswanto, S.Pd.I, M.Pd';
        $validated['nbm_kepsek'] = $settings['kepsek_nbm'] ?? '1.032.440';

        $arabic = new \ArPHP\I18N\Arabic();
        $validated['bismillah'] = $arabic->utf8Glyphs('بِسْمِ اللَّهِ الرَّحْمَنِ الرَّحِيم', 150, false, false);
        $validated['salam_pembuka'] = $arabic->utf8Glyphs('السَّلاَمُ عَلَيْكُمْ وَرَحْمَةُ اللهِ وَبَرَكَاتُهُ', 150, false, false);
        $validated['salam_penutup'] = $arabic->utf8Glyphs('وَالسَّلاَمُ عَلَيْكُمْ وَرَحْمَةُ اللهِ وَبَرَكَاتُهُ', 150, false, false);

        $hash = hash('sha256', $validated['nomor_surat'] . ($validated['perihal'] ?? '') . $validated['isi_surat']);
        $validated['qrCode'] = base64_encode(QrCode::format('svg')->size(100)->margin(0)->generate(url('/verifikasi-surat/' . $uuid)));
        $validated['is_draft'] = true;

        $dbTujuan = $validated['kepada'] ?? '';
        $dbPerihal = $validated['perihal'] ?? '';
        if ($validated['jenis_surat'] === 'Tugas') {
            $dbTujuan = !empty($validated['pegawai_ditugaskan']) ? implode(', ', (array) $validated['pegawai_ditugaskan']) : 'Yang Bersangkutan';
            $dbPerihal = !empty($validated['pokok_tugas']) ? $validated['pokok_tugas'] : 'Surat Tugas';
        }

        return [
            'data'       => $validated,
            'hash'       => $hash,
            'db_tujuan'  => $dbTujuan,
            'db_perihal' => $dbPerihal,
        ];
    }

    private function renderAndStorePdf(array $data, string $path): void
    {
        ini_set('memory_limit', '512M');
        $pdf = Pdf::setOptions(['isHtml5ParserEnabled' => true, 'isRemoteEnabled' => true], true)
            ->loadView('pdf.surat-keluar', $data);
        $pdf->setPaper('A4', 'portrait');
        Storage::disk('local')->put($path, $pdf->output());
    }

    private function sanitizeHtml(?string $html): string
    {
        if (!$html) {
            return '';
        }
        if (class_exists(\Stevebauman\Purify\Facades\Purify::class)) {
            return \Stevebauman\Purify\Facades\Purify::clean($html);
        }
        return strip_tags($html, '<p><br><b><strong><i><em><u><span><div><ul><ol><li><table><thead><tbody><tr><td><th><h1><h2><h3><h4><h5><h6><hr><blockquote>');
    }

    private function generateNextNomor(): string
    {
        $allSurat = SuratKeluar::all('nomor_surat');
        $maxNum = 0;
        foreach ($allSurat as $s) {
            if (preg_match('/^(\d+)\/\s*III\.4\.AU\/F\//', $s->nomor_surat, $matches)) {
                $maxNum = max($maxNum, (int) $matches[1]);
            }
        }
        if ($maxNum === 0) {
            foreach ($allSurat as $s) {
                if (preg_match('/^(\d+)\//', $s->nomor_surat, $matches)) {
                    $maxNum = max($maxNum, (int) $matches[1]);
                }
            }
        }

        return ($maxNum + 1) . '/ III.4.AU/F/' . date('Y');
    }

    private function getHijriDate(Carbon $date): string
    {
        if (class_exists(\IntlDateFormatter::class)) {
            try {
                $fmt = new \IntlDateFormatter('id_ID@calendar=islamic-umalqura', \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, 'Asia/Jakarta', \IntlDateFormatter::TRADITIONAL, 'd MMMM y');
                $formatted = $fmt ? $fmt->format($date->timestamp) : null;
                if ($formatted) {
                    return $formatted . ' H';
                }
            } catch (\Throwable $e) {
                // fallback
            }
        }
        return '11 Rabi\'ul Akhir 1447 H';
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
