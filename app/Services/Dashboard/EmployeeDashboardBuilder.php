<?php

namespace App\Services\Dashboard;

use App\Models\User;

class EmployeeDashboardBuilder extends AbstractDashboardBuilder
{
    public function roleKey(): string
    {
        return 'user';
    }

    public function build(User $user, DashboardContext $ctx): array
    {
        $rawAnnouncement = (string) ($ctx->setting('announcement_text') ?? '');
        $announcement = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ["\n", "\n", "\n", "\n"], $rawAnnouncement)));

        return [
            'roleKey' => $this->roleKey(),
            'personal' => $this->personalSummary($user, $ctx),
            'announcement' => $announcement !== '' ? $announcement : null,
        ];
    }

    public function buildDeferred(User $user, DashboardContext $ctx): array
    {
        return [
            'habit_trend' => $this->personalHabitTrend($user, $ctx),
            'habit_monthly_trend' => $this->personalHabitMonthlyTrend($user, $ctx),
            'attendance_monthly_trend' => $this->personalAttendanceTrend($user, $ctx),
        ];
    }
}
