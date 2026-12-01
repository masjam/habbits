<?php

namespace App\Http\Controllers\Api\TataUsaha;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function index()
    {
        $all = Setting::allCached();
        $defaults = [
            'kop_logo_kiri'  => null,
            'kop_logo_kanan' => null,
            'kop_baris_1'    => 'MUHAMMADIYAH MAJELIS PENDIDIKAN DASAR MENENGAH DAN PNF',
            'kop_baris_2'    => 'SD MUH. AL MUJAHIDIN WONOSARI',
            'kop_baris_3'    => 'BOARDING AND FULLDAY ELEMENTARY SCHOOL',
            'kop_alamat'     => 'Kampus : Jl. Mayang Gadungsari, Wonosari, Gunungkidul, DIY Telp/Fax (0274)391147',
            'kop_kontak'     => 'e-mail : admin@sdmujahidin-wns.sch.id http://www.sdmujahidin-wns.sch.id',
            'kepsek_nama'    => 'Joko Kiswanto, S.Pd.I, M.Pd',
            'kepsek_nbm'     => '1.032.440',
            'kepsek_phone'   => '6282223527261',
        ];

        $settings = [];
        foreach ($defaults as $key => $default) {
            $settings[$key] = $all[$key] ?? $default;
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan surat berhasil diambil.',
            'data'    => $settings,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'kop_baris_1'  => 'nullable|string',
            'kop_baris_2'  => 'nullable|string',
            'kop_baris_3'  => 'nullable|string',
            'kop_alamat'   => 'nullable|string',
            'kop_kontak'   => 'nullable|string',
            'kepsek_nama'  => 'nullable|string',
            'kepsek_nbm'   => 'nullable|string',
            'kepsek_phone' => 'nullable|string',
            'logo_kiri'    => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'logo_kanan'   => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        foreach (['kop_baris_1', 'kop_baris_2', 'kop_baris_3', 'kop_alamat', 'kop_kontak', 'kepsek_nama', 'kepsek_nbm', 'kepsek_phone'] as $key) {
            Setting::updateOrCreate(['key' => $key], ['value' => $data[$key] ?? '']);
        }

        if ($request->hasFile('logo_kiri')) {
            Setting::updateOrCreate(['key' => 'kop_logo_kiri'], ['value' => $request->file('logo_kiri')->store('logos', 'public')]);
        }
        if ($request->hasFile('logo_kanan')) {
            Setting::updateOrCreate(['key' => 'kop_logo_kanan'], ['value' => $request->file('logo_kanan')->store('logos', 'public')]);
        }
        if ($request->boolean('remove_logo_kiri')) {
            Setting::remove('kop_logo_kiri');
        }
        if ($request->boolean('remove_logo_kanan')) {
            Setting::remove('kop_logo_kanan');
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan Kop Surat berhasil diperbarui.',
        ]);
    }
}
