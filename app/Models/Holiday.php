<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Holiday extends Model
{
    protected $fillable = [
        'date',
        'name',
        'source',
        'is_active',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'is_active' => 'boolean',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::saved(fn () => self::clearCache());
        static::deleted(fn () => self::clearCache());
    }

    public static function clearCache(): void
    {
        Cache::forget('active_holidays_map_v1');
    }

    /**
     * Peta tanggal hari libur aktif: ['YYYY-MM-DD' => 'Nama Hari Libur'].
     *
     * @return array<string, string>
     */
    public static function getActiveDatesMap(): array
    {
        return Cache::remember('active_holidays_map_v1', 300, function () {
            return static::where('is_active', true)
                ->get(['date', 'name'])
                ->mapWithKeys(function ($h) {
                    $dateStr = $h->date instanceof Carbon
                        ? $h->date->format('Y-m-d')
                        : substr((string) $h->date, 0, 10);

                    return [$dateStr => $h->name];
                })
                ->all();
        });
    }

    /**
     * Hari efektif/kerja: bukan Sabtu/Minggu dan bukan hari libur aktif.
     */
    public static function isEffectiveWorkday(Carbon $date, ?array $holidayMap = null): bool
    {
        if ($date->isWeekend()) {
            return false;
        }

        $map = $holidayMap ?? self::getActiveDatesMap();

        return !isset($map[$date->format('Y-m-d')]);
    }
}
