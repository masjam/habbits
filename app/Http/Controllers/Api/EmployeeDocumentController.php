<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeDocument;
use App\Notifications\EmployeeDocumentStatusNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EmployeeDocumentController extends Controller
{
    /**
     * Daftar dokumen arsip milik pengguna yang login.
     */
    public function index()
    {
        $documents = EmployeeDocument::where('user_id', Auth::id())->latest()->get();

        return response()->json([
            'success' => true,
            'message' => 'Daftar arsip dokumen berhasil diambil.',
            'data'    => $documents,
        ]);
    }

    /**
     * Unggah dokumen arsip pegawai baru.
     */
    public function store(Request $request)
    {
        $request->validate([
            'document_type'   => 'required|string',
            'title'           => 'required|string|max:255',
            'document_number' => 'nullable|string|max:100',
            'document_year'   => 'nullable|string|max:4',
            'file'            => 'required|file|mimes:pdf,jpg,jpeg,png|max:2048',
        ]);

        $user = Auth::user();
        $file = $request->file('file');
        $extension = $file->getClientOriginalExtension();
        $fileName = $user->id . '_' . Str::slug($request->document_type) . '_' . date('YmdHis') . '_' . Str::random(5) . '.' . $extension;
        $path = $file->storeAs('employee_documents/' . $user->id, $fileName, 'local');

        $document = EmployeeDocument::create([
            'user_id'         => $user->id,
            'document_type'   => $request->document_type,
            'title'           => $request->title,
            'document_number' => $request->document_number,
            'document_year'   => $request->document_year,
            'file_path'       => $path,
            'file_extension'  => strtolower($extension),
            'status'          => 'pending',
            'is_verified'     => false,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Dokumen berhasil diunggah.',
            'data'    => $document,
        ], 201);
    }

    /**
     * Hapus dokumen arsip pegawai.
     */
    public function destroy(EmployeeDocument $employeeDocument)
    {
        $user = Auth::user();
        if ($employeeDocument->user_id !== $user->id && !$user->hasAnyRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak untuk menghapus dokumen ini.',
            ], 403);
        }

        $filePath = $employeeDocument->file_path;
        if (!str_contains($filePath, '..')) {
            foreach (['local', 'private', 'public'] as $disk) {
                if (Storage::disk($disk)->exists($filePath)) {
                    Storage::disk($disk)->delete($filePath);
                }
            }
        }

        $employeeDocument->delete();

        return response()->json([
            'success' => true,
            'message' => 'Dokumen berhasil dihapus.',
        ]);
    }

    /**
     * Verifikasi dokumen oleh Admin / Superadmin.
     */
    public function verify(Request $request, EmployeeDocument $employeeDocument)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['superadmin', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Admin atau Superadmin yang berhak memverifikasi dokumen.',
            ], 403);
        }

        $request->validate([
            'status'      => 'nullable|string|in:verified,pending,rejected',
            'is_verified' => 'nullable|boolean',
            'notes'       => 'nullable|string|max:1000',
        ]);

        if ($request->has('status')) {
            $status = $request->status;
            $isVerified = ($status === 'verified');
        } else {
            $isVerified = (bool) $request->is_verified;
            $status = $isVerified ? 'verified' : ($request->notes ? 'rejected' : 'pending');
        }

        $employeeDocument->update([
            'status'      => $status,
            'is_verified' => $isVerified,
            'notes'       => $request->notes,
        ]);

        $owner = $employeeDocument->user;
        if ($owner) {
            $notes = $request->notes;
            dispatch(function () use ($owner, $employeeDocument, $status, $notes) {
                try {
                    $owner->notify(new EmployeeDocumentStatusNotification($employeeDocument, $status, $notes));
                } catch (\Throwable $e) {
                    Log::warning('Gagal kirim notifikasi status dokumen: ' . $e->getMessage());
                }
            })->afterResponse();
        }

        return response()->json([
            'success' => true,
            'message' => 'Status dokumen berhasil diperbarui dan notifikasi telah dikirim ke pegawai.',
            'data'    => $employeeDocument->fresh(),
        ]);
    }
}
