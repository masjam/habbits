<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\User;

class ChatController extends Controller
{
    /**
     * Daftar kontak pegawai & divisi untuk memulai percakapan atau membuat grup chat.
     */
    public function contacts()
    {
        $contacts = User::nonAdmin()
            ->whereNull('deleted_at')
            ->select(['id', 'name', 'email', 'avatar', 'gender', 'divisi'])
            ->orderBy('name')
            ->get()
            ->map(fn($c) => [
                'id'     => $c->id,
                'name'   => $c->name,
                'avatar' => $c->avatar ? (str_starts_with($c->avatar, 'http') ? $c->avatar : asset('storage/' . $c->avatar)) : null,
                'gender' => $c->gender,
                'divisi' => $c->divisi,
            ]);

        $divisions = Division::allCached()->map(fn($d) => [
            'id'   => $d->id,
            'name' => $d->name,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Daftar kontak chat berhasil diambil.',
            'data' => [
                'contacts'  => $contacts,
                'divisions' => $divisions,
            ],
        ]);
    }
}
