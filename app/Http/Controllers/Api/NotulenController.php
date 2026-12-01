<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendNotulenApprovalNotification;
use App\Models\Notulen;
use App\Models\User;
use App\Services\Base64ImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Stevebauman\Purify\Facades\Purify;

class NotulenController extends Controller
{
    public function index(Request $request)
    {
        $query = Notulen::query();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('judul_rapat', 'like', "%{$search}%")
                  ->orWhere('jenis_rapat', 'like', "%{$search}%");
            });
        }

        $notulens = $query->with('pesertas')
            ->orderBy('tanggal_waktu', 'desc')
            ->paginate(min(50, max(1, (int) $request->query('per_page', 10))));

        return response()->json([
            'success' => true,
            'message' => 'Daftar notulen rapat berhasil diambil.',
            'data'    => $notulens,
        ]);
    }

    public function participants()
    {
        $users = User::whereDoesntHave('roles', fn($q) => $q->whereIn('name', ['superadmin', 'admin']))
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'success' => true,
            'message' => 'Daftar calon peserta rapat berhasil diambil.',
            'data'    => $users,
        ]);
    }

    public function show(Notulen $notulen)
    {
        return response()->json([
            'success' => true,
            'message' => 'Detail notulen rapat berhasil diambil.',
            'data'    => $notulen->load(['creator', 'pesertas']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'judul_rapat'    => 'required|string|max:255',
            'jenis_rapat'    => 'required|string|max:255',
            'tanggal_waktu'  => 'required|date',
            'pimpinan_rapat' => 'required|string|max:255',
            'lokasi'         => 'required|string|max:255',
            'peserta_rapat'  => 'nullable|string',
            'isi_pembahasan' => 'required|string',
            'tindak_lanjut'  => 'nullable|string',
            'ttd_notulis'    => 'required|string',
            'dokumentasi.*'  => 'nullable|file|mimes:jpeg,png,jpg,pdf|max:2048',
        ]);

        $userName = auth()->user()->name;
        $pimpinan = $validated['pimpinan_rapat'];
        $pesertaList = !empty($validated['peserta_rapat']) ? explode(', ', $validated['peserta_rapat']) : [];
        $hadirList = [];

        if (!in_array($userName, $pesertaList)) $pesertaList[] = $userName;
        if (!in_array($userName, $hadirList)) $hadirList[] = $userName;
        if (!in_array($pimpinan, $pesertaList)) $pesertaList[] = $pimpinan;
        if (!in_array($pimpinan, $hadirList)) $hadirList[] = $pimpinan;

        $registeredUsers = User::whereIn('name', $pesertaList)->get(['id', 'name']);
        $tamuPeserta = array_diff($pesertaList, $registeredUsers->pluck('name')->toArray());

        $validated['peserta_rapat'] = count($tamuPeserta) > 0 ? implode(', ', $tamuPeserta) : null;
        $validated['daftar_hadir'] = count($tamuPeserta) > 0 ? implode(', ', $tamuPeserta) : null;

        $dokPaths = [];
        if ($request->hasFile('dokumentasi')) {
            foreach ($request->file('dokumentasi') as $file) {
                $dokPaths[] = $file->store('notulen', 'private');
            }
        }
        $validated['dokumentasi'] = count($dokPaths) > 0 ? $dokPaths : null;
        $validated['ttd_notulis'] = Base64ImageService::store($validated['ttd_notulis'], 'signatures', 'notulis', 'ttd_notulis');
        $validated['isi_pembahasan'] = Purify::clean($validated['isi_pembahasan']);
        if (!empty($validated['tindak_lanjut'])) {
            $validated['tindak_lanjut'] = Purify::clean($validated['tindak_lanjut']);
        }
        $validated['user_id'] = auth()->id();

        $notulen = Notulen::create($validated);

        $pivotData = [];
        foreach ($registeredUsers as $user) {
            $pivotData[$user->id] = ['is_hadir' => in_array($user->name, $hadirList)];
        }
        $notulen->pesertas()->sync($pivotData);

        return response()->json([
            'success' => true,
            'message' => 'Notulen berhasil ditambahkan.',
            'data'    => $notulen->load(['creator', 'pesertas']),
        ], 201);
    }

    public function update(Request $request, Notulen $notulen)
    {
        Gate::authorize('update', $notulen);

        if ($notulen->is_approved) {
            return response()->json([
                'success' => false,
                'message' => 'Notulen sudah disetujui dan tidak dapat diubah.',
            ], 422);
        }

        $validated = $request->validate([
            'judul_rapat'    => 'required|string|max:255',
            'jenis_rapat'    => 'required|string|max:255',
            'tanggal_waktu'  => 'required|date',
            'pimpinan_rapat' => 'required|string|max:255',
            'lokasi'         => 'required|string|max:255',
            'peserta_rapat'  => 'nullable|string',
            'isi_pembahasan' => 'required|string',
            'tindak_lanjut'  => 'nullable|string',
            'ttd_notulis'    => 'required|string',
            'dokumentasi.*'  => 'nullable|file|mimes:jpeg,png,jpg,pdf|max:2048',
        ]);

        $userName = auth()->user()->name;
        $pimpinan = $validated['pimpinan_rapat'];
        $pesertaList = !empty($validated['peserta_rapat']) ? explode(', ', $validated['peserta_rapat']) : [];
        $hadirList = $notulen->daftar_hadir ? explode(', ', $notulen->daftar_hadir) : [];

        if (!in_array($userName, $pesertaList)) $pesertaList[] = $userName;
        if (!in_array($userName, $hadirList)) $hadirList[] = $userName;
        if (!in_array($pimpinan, $pesertaList)) $pesertaList[] = $pimpinan;
        if (!in_array($pimpinan, $hadirList)) $hadirList[] = $pimpinan;

        $registeredUsers = User::whereIn('name', $pesertaList)->get(['id', 'name']);
        $tamuPeserta = array_diff($pesertaList, $registeredUsers->pluck('name')->toArray());

        $validated['peserta_rapat'] = count($tamuPeserta) > 0 ? implode(', ', $tamuPeserta) : null;
        $validated['daftar_hadir'] = count($tamuPeserta) > 0 ? implode(', ', $tamuPeserta) : null;

        $dokPaths = $notulen->dokumentasi ?? [];
        if ($request->hasFile('dokumentasi')) {
            foreach ($request->file('dokumentasi') as $file) {
                $dokPaths[] = $file->store('notulen', 'private');
            }
        }
        $validated['dokumentasi'] = count($dokPaths) > 0 ? $dokPaths : null;

        if (!empty($validated['ttd_notulis']) && str_starts_with($validated['ttd_notulis'], 'data:image')) {
            $validated['ttd_notulis'] = Base64ImageService::store($validated['ttd_notulis'], 'signatures', 'notulis', 'ttd_notulis');
        } else {
            unset($validated['ttd_notulis']);
        }

        $validated['isi_pembahasan'] = Purify::clean($validated['isi_pembahasan']);
        if (!empty($validated['tindak_lanjut'])) {
            $validated['tindak_lanjut'] = Purify::clean($validated['tindak_lanjut']);
        }

        $notulen->update($validated);

        $pivotData = [];
        foreach ($registeredUsers as $user) {
            $pivotData[$user->id] = ['is_hadir' => in_array($user->name, $hadirList)];
        }
        $notulen->pesertas()->sync($pivotData);

        return response()->json([
            'success' => true,
            'message' => 'Notulen berhasil diperbarui.',
            'data'    => $notulen->fresh(['creator', 'pesertas']),
        ]);
    }

    public function markHadir(Notulen $notulen)
    {
        $userName = auth()->user()->name;
        $userId = auth()->id();

        if ($notulen->pesertas()->where('user_id', $userId)->exists()) {
            $notulen->pesertas()->updateExistingPivot($userId, ['is_hadir' => true]);
            return response()->json([
                'success' => true,
                'message' => 'Anda berhasil menandai kehadiran pada rapat ini.',
            ]);
        }

        $pesertaList = $notulen->peserta_rapat ? array_map('trim', explode(',', $notulen->peserta_rapat)) : [];
        if (in_array($userName, $pesertaList)) {
            $hadirList = $notulen->daftar_hadir ? array_map('trim', explode(',', $notulen->daftar_hadir)) : [];
            if (!in_array($userName, $hadirList)) {
                $hadirList[] = $userName;
                $notulen->update(['daftar_hadir' => implode(', ', $hadirList)]);
            }
            return response()->json([
                'success' => true,
                'message' => 'Anda berhasil menandai kehadiran pada rapat ini.',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Anda bukan peserta dalam rapat ini.',
        ], 403);
    }

    public function approve(Request $request, Notulen $notulen)
    {
        Gate::authorize('approve', $notulen);

        $request->validate(['ttd_pimpinan' => 'required|string']);
        $ttdPimpinan = Base64ImageService::store($request->ttd_pimpinan, 'signatures', 'pimpinan', 'ttd_pimpinan');

        $notulen->update([
            'is_approved'  => true,
            'ttd_pimpinan' => $ttdPimpinan,
        ]);

        SendNotulenApprovalNotification::dispatch($notulen);

        return response()->json([
            'success' => true,
            'message' => 'Notulen berhasil disetujui.',
            'data'    => $notulen->fresh(['creator', 'pesertas']),
        ]);
    }

    public function destroy(Notulen $notulen)
    {
        Gate::authorize('delete', $notulen);

        if ($notulen->dokumentasi) {
            foreach ($notulen->dokumentasi as $path) {
                if (Storage::disk('private')->exists($path)) {
                    Storage::disk('private')->delete($path);
                } elseif (Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            }
        }

        $notulen->delete();

        return response()->json([
            'success' => true,
            'message' => 'Notulen berhasil dihapus.',
        ]);
    }
}
