<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Cache;

class SpecialSchedule extends Model
{
    use HasUuid;

    protected $fillable = [
        'name',
        'start_date',
        'end_date',
        'time_in',
        'time_out',
        'piket_time_in',
        'piket_time_out',
        'late_tolerance',
        'latitude',
        'longitude',
        'radius',
        'is_active',
        'target_type',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'is_active' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::saved(function () {
            self::clearCache();
        });

        static::deleted(function () {
            self::clearCache();
        });
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'special_schedule_user');
    }

    public function appliesToUser(int $userId): bool
    {
        if (($this->target_type ?? 'all') !== 'selected') {
            return true;
        }

        $ids = $this->target_user_ids ?? $this->users->pluck('id')->all();

        return in_array($userId, $ids, true);
    }

    public static function clearCache(): void
    {
        Cache::forget('active_special_schedules');
        Cache::forget('active_special_schedules_v2');
        Cache::forget('active_special_schedules_v3');
    }

    public static function getActiveCached()
    {
        $data = Cache::remember('active_special_schedules_v3', 300, function () {
            return static::where('is_active', true)
                ->with('users:id')
                ->get()
                ->map(function ($schedule) {
                    $arr = $schedule->toArray();
                    $arr['target_user_ids'] = $schedule->users->pluck('id')->map(fn ($id) => (int) $id)->all();
                    unset($arr['users']);
                    return $arr;
                })
                ->all();
        });

        return static::hydrate($data)->each(function ($model, $idx) use ($data) {
            $model->setAttribute('target_user_ids', $data[$idx]['target_user_ids'] ?? []);
        });
    }
}
