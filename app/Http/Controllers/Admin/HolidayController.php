<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;

class HolidayController extends Controller
{
    public function index(Request $request)
    {
        $year = (int) $request->query('year', Carbon::now('Asia/Jakarta')->year);
        if ($year < 2024 || $year > 2035) {
            $year = Carbon::now('Asia/Jakarta')->year;
        }

        $holidays = Holiday::whereYear('date', $year)
            ->orderBy('date', 'asc')
            ->get();

        return Inertia::render('Admin/Holidays/Index', [
            'holidays' => $holidays,
            'year' => $year,
            'stats' => [
                'total' => $holidays->count(),
                'active' => $holidays->where('is_active', true)->count(),
                'online' => $holidays->where('source', 'online')->count(),
                'manual' => $holidays->where('source', 'manual')->count(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'date' => 'required|date|unique:holidays,date',
            'name' => 'required|string|max:255',
            'is_active' => 'boolean',
        ]);

        Holiday::create([
            'date' => $validated['date'],
            'name' => $validated['name'],
            'source' => 'manual',
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return redirect()->back()->with('success', 'Hari libur manual berhasil ditambahkan.');
    }

    public function update(Request $request, Holiday $holiday)
    {
        $validated = $request->validate([
            'date' => 'required|date|unique:holidays,date,' . $holiday->id,
            'name' => 'required|string|max:255',
            'is_active' => 'boolean',
        ]);

        $holiday->update([
            'date' => $validated['date'],
            'name' => $validated['name'],
            'is_active' => $validated['is_active'] ?? $holiday->is_active,
        ]);

        return redirect()->back()->with('success', 'Data hari libur berhasil diperbarui.');
    }

    public function destroy(Holiday $holiday)
    {
        $holiday->delete();

        return redirect()->back()->with('success', 'Data hari libur berhasil dihapus.');
    }

    /**
     * Sinkronisasi hari libur nasional Indonesia secara online (tanpa menimpa libur manual).
     */
    public function syncOnline(Request $request)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:2024|max:2035',
        ]);
        $year = (int) $validated['year'];

        $entries = $this->fetchOnlineHolidays($year);
        if ($entries === null) {
            return redirect()->back()->with('error', 'Gagal mengambil data hari libur online. Pastikan server terhubung ke internet atau tambahkan secara manual.');
        }

        $manualDates = Holiday::whereYear('date', $year)
            ->where('source', 'manual')
            ->get(['date'])
            ->map(fn ($h) => $h->date instanceof Carbon ? $h->date->format('Y-m-d') : substr((string) $h->date, 0, 10))
            ->all();
        $manualLookup = array_flip($manualDates);

        $synced = 0;
        foreach ($entries as $item) {
            if (isset($manualLookup[$item['date']])) {
                continue;
            }

            Holiday::updateOrCreate(
                ['date' => $item['date']],
                [
                    'name' => $item['name'],
                    'source' => 'online',
                    'is_active' => true,
                ]
            );
            $synced++;
        }

        return redirect()->back()->with('success', "Berhasil menyinkronkan {$synced} hari libur nasional tahun {$year}.");
    }

    /**
     * @return array<int, array{date: string, name: string}>|null
     */
    private function fetchOnlineHolidays(int $year): ?array
    {
        // 1. Google Calendar Public ICS (Hari libur nasional & cuti bersama Indonesia)
        $icsItems = $this->fetchFromGoogleIcs($year);
        if (!empty($icsItems)) {
            return $icsItems;
        }

        // 2. Fallback: Nager.Date Public Holidays API (ID)
        try {
            $response = Http::timeout(8)->acceptJson()->get("https://date.nager.at/api/v3/PublicHolidays/{$year}/ID");
            if ($response->successful() && is_array($response->json())) {
                $items = [];
                foreach ($response->json() as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $rawDate = $row['date'] ?? null;
                    $rawName = $row['localName'] ?? $row['name'] ?? null;
                    if (!$rawDate || !$rawName) {
                        continue;
                    }
                    $normalizedDate = Carbon::parse((string) $rawDate)->format('Y-m-d');
                    if ((int) substr($normalizedDate, 0, 4) !== $year) {
                        continue;
                    }
                    $items[$normalizedDate] = [
                        'date' => $normalizedDate,
                        'name' => trim((string) $rawName),
                    ];
                }
                if (!empty($items)) {
                    return array_values($items);
                }
            }
        } catch (\Throwable) {
            // Abaikan dan kembalikan null
        }

        return null;
    }

    /**
     * @return array<int, array{date: string, name: string}>
     */
    private function fetchFromGoogleIcs(int $year): array
    {
        try {
            $url = 'https://calendar.google.com/calendar/ical/id.indonesian%23holiday%40group.v.calendar.google.com/public/basic.ics';
            $response = Http::timeout(10)->get($url);
            if (!$response->successful()) {
                return [];
            }

            // Unfold RFC 5545 continuation lines (\r\n followed by space or tab)
            $raw = preg_replace("/\r?\n[ \t]/", '', (string) $response->body());
            preg_match_all('/BEGIN:VEVENT\r?\n(.*?)\r?\nEND:VEVENT/s', $raw, $matches);

            $items = [];
            foreach ($matches[1] ?? [] as $block) {
                if (!preg_match('/DTSTART(?:;VALUE=DATE)?:(\d{8})/', $block, $dm)) {
                    continue;
                }
                if (!preg_match('/SUMMARY:(.+)/', $block, $sm)) {
                    continue;
                }

                $desc = '';
                if (preg_match('/DESCRIPTION:(.+)/', $block, $descm)) {
                    $desc = strtolower(trim($descm[1]));
                }
                // Lewati perayaan non-libur resmi (mis. Hari Ibu, Halloween, Valentine)
                if (str_contains($desc, 'perayaan') && !str_contains($desc, 'hari libur')) {
                    continue;
                }

                $ymd = $dm[1];
                if ((int) substr($ymd, 0, 4) !== $year) {
                    continue;
                }

                $dateStr = substr($ymd, 0, 4) . '-' . substr($ymd, 4, 2) . '-' . substr($ymd, 6, 2);
                $summary = str_replace(['\\,', '\\;', '\\n'], [',', ';', ' '], trim($sm[1]));

                if ($summary !== '') {
                    $items[$dateStr] = [
                        'date' => $dateStr,
                        'name' => $summary,
                    ];
                }
            }

            return array_values($items);
        } catch (\Throwable) {
            return [];
        }
    }
}
