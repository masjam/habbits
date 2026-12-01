<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Stevebauman\Purify\Facades\Purify;

class AnnouncementController extends Controller
{
    public function index()
    {
        $raw = (string) (Setting::get('announcement_text') ?? '');
        $clean = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ["\n", "\n", "\n", "\n"], $raw)));

        return Inertia::render('Admin/Announcements/Index', [
            'announcement_text' => $clean,
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'announcement_text' => 'nullable|string|max:2000',
        ]);

        $clean = trim(strip_tags(Purify::clean((string) ($validated['announcement_text'] ?? ''))));

        Setting::updateOrCreate(
            ['key' => 'announcement_text'],
            ['value' => $clean]
        );
        Setting::clearCache();

        return redirect()->back()->with('success', $clean !== ''
            ? 'Pengumuman berhasil diperbarui dan ditampilkan di Dashboard Pegawai.'
            : 'Pengumuman berhasil dikosongkan.');
    }
}
