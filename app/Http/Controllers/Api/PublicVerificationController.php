<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notulen;
use App\Models\SuratKeluar;

class PublicVerificationController extends Controller
{
    public function verifySuratKeluar(string $uuid)
    {
        if ($uuid === 'preview-only') {
            return response()->json([
                'success' => true,
                'message' => 'Ini adalah pratinjau QR Code. Surat aslinya belum disimpan ke database.',
                'data' => [
                    'status' => 'preview',
                    'surat'  => null,
                ],
            ]);
        }

        $surat = SuratKeluar::where('uuid', $uuid)->first();
        if (!$surat) {
            return response()->json([
                'success' => false,
                'message' => 'Dokumen tidak ditemukan dalam sistem kami. Dokumen ini mungkin palsu.',
                'data' => [
                    'status' => 'not_found',
                    'surat'  => null,
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Dokumen ini VALID dan tercatat di sistem kami.',
            'data' => [
                'status' => 'valid',
                'surat' => [
                    'nomor_surat'   => $surat->nomor_surat,
                    'tanggal_surat' => $surat->tanggal_surat,
                    'tujuan'        => $surat->tujuan,
                    'perihal'       => $surat->perihal,
                    'hash'          => $surat->document_hash,
                    'download_url'  => url("/api/verifikasi-surat/{$surat->uuid}/download"),
                    'dibuat_pada'   => $surat->created_at->translatedFormat('l, d F Y H:i:s'),
                ],
            ],
        ]);
    }

    public function verifyNotulen(string $uuid)
    {
        $notulen = Notulen::where('uuid', $uuid)->first();
        if (!$notulen) {
            return response()->json([
                'success' => false,
                'message' => 'Dokumen Notulen tidak ditemukan. Dokumen ini mungkin palsu.',
                'data' => [
                    'status'  => 'not_found',
                    'notulen' => null,
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Dokumen Notulen ini VALID dan tercatat di sistem kami.',
            'data' => [
                'status' => 'valid',
                'notulen' => [
                    'judul_rapat'    => $notulen->judul_rapat,
                    'jenis_rapat'    => $notulen->jenis_rapat,
                    'tanggal_waktu'  => $notulen->tanggal_waktu->translatedFormat('l, d F Y H:i'),
                    'lokasi'         => $notulen->lokasi,
                    'pimpinan_rapat' => $notulen->pimpinan_rapat,
                    'is_approved'    => (bool) $notulen->is_approved,
                    'dibuat_pada'    => $notulen->created_at->translatedFormat('l, d F Y H:i:s'),
                ],
            ],
        ]);
    }
}
