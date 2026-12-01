<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Disposisi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DisposisiController extends Controller
{
    /**
     * Daftar disposisi yang ditujukan kepada (atau dibuat oleh) pegawai yang login.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $query = Disposisi::with(['suratMasuk', 'pemberi:id,name', 'penerima:id,name'])
            ->where(function ($q) use ($user) {
                $q->where('penerima_id', $user->id)
                  ->orWhere('pemberi_id', $user->id);
            })
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $disposisi = $query->paginate(min(50, max(1, (int) $request->query('per_page', 15))));

        return response()->json([
            'success' => true,
            'message' => 'Daftar disposisi berhasil diambil.',
            'data'    => $disposisi,
        ]);
    }
}
