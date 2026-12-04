<script setup>
import { computed, onMounted, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { Deferred } from '@inertiajs/vue3'
import DashboardShell from '@/Components/Dashboard/DashboardShell.vue'
import StatCard from '@/Components/Dashboard/StatCard.vue'
import ProgressRing from '@/Components/Dashboard/ProgressRing.vue'
import MiniTrendChart from '@/Components/Dashboard/MiniTrendChart.vue'
import ActionList from '@/Components/Dashboard/ActionList.vue'
import Modal from '@/Components/UI/Modal.vue'
import NotificationsCard from '@/Pages/Dashboard/Partials/NotificationsCard.vue'
import { useIslamicData } from '@/Composables/useIslamicData'
import { formatNumber, formatTime } from '@/utils/formatters'

const props = defineProps({
    dashboard: { type: Object, required: true },
    deferred: { type: Object, default: null },
    missedDates: { type: Array, default: () => [] },
})

const page = usePage()
const { hijriDate, tomorrowIslamic, prayerTimes, locationName, nextPrayerName, countdownText } = useIslamicData()
const user = computed(() => page.props.auth?.user || {})
const p = computed(() => props.dashboard.personal || {})
const att = computed(() => p.value.attendance_today)
const habit = computed(() => p.value.habit_today || {})
const todayHabitDetails = computed(() => p.value.today_habit_details || [])
const prayerList = computed(() => {
    const pt = prayerTimes.value
    if (!pt) return []
    return [
        { name: 'Subuh', time: String(pt.Subuh || '').split(' ')[0] },
        { name: 'Terbit', time: String(pt.Terbit || '').split(' ')[0] },
        { name: 'Dzuhur', time: String(pt.Dzuhur || '').split(' ')[0] },
        { name: 'Ashar', time: String(pt.Ashar || '').split(' ')[0] },
        { name: 'Maghrib', time: String(pt.Maghrib || '').split(' ')[0] },
        { name: 'Isya', time: String(pt.Isya || '').split(' ')[0] },
    ]
})
const activeVouchers = computed(() => p.value.active_vouchers || [])
const monthlyAtt = computed(() => p.value.monthly_attendance || { hadir: 0, terlambat: 0, izin: 0 })

const isChecking = ref(false)
const activeTrendTab = ref('habit_daily') // habit_daily | habit_monthly | attendance_monthly
const showMissedDatesModal = ref(false)
const showVoucherModal = ref(false)

onMounted(() => {
    if (activeVouchers.value.length > 0) {
        showVoucherModal.value = true
    } else if (props.missedDates?.length > 0) {
        showMissedDatesModal.value = true
    }
})

const closeVoucherModal = () => {
    showVoucherModal.value = false
    if (props.missedDates?.length > 0) {
        showMissedDatesModal.value = true
    }
}

const changeHabitMonth = (event) => {
    const val = event?.target?.value
    if (!val || !val.includes('-')) return
    const [y, m] = val.split('-')
    const targetUrl = typeof window !== 'undefined' ? window.location.pathname : route('dashboard')
    router.get(targetUrl, {
        habit_month: Number(m),
        habit_year: Number(y),
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['deferred'],
    })
}

const formatMissedDate = (dateStr) => {
    try {
        return new Date(`${dateStr}T00:00:00`).toLocaleDateString('id-ID', {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
        })
    } catch {
        return dateStr
    }
}

const formatShortMissedDate = (dateStr) => {
    try {
        return new Date(`${dateStr}T00:00:00`).toLocaleDateString('id-ID', {
            day: 'numeric',
            month: 'short',
        })
    } catch {
        return dateStr
    }
}
const quickAttendance = () => {
    if (!att.value || isChecking.value) return
    router.visit(route('attendance.index'))
}

const todayLabel = computed(() => {
    const m = new Date().toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' })
    return hijriDate.value ? `${m} · ${hijriDate.value}` : m
})

const contextLine = computed(() => {
    const wh = p.value.work_hours
    const prayer = nextPrayerName.value ? ` · ${nextPrayerName.value} ${countdownText.value}` : ''
    return `Jam kerja ${wh?.start || '07:00'}–${wh?.end || '15:00'}${prayer}`
})

const attTone = computed(() => {
    if (!att.value) return 'neutral'
    if (!att.value.checked_in) return 'warn'
    if (att.value.status === 'terlambat') return 'warn'
    return 'good'
})

const attValue = computed(() => {
    if (!att.value) return 'Nonaktif'
    if (!att.value.checked_in) return 'Belum masuk'
    if (att.value.checked_out) return `${formatTime(att.value.time_in)}–${formatTime(att.value.time_out)}`
    return `Masuk ${formatTime(att.value.time_in)}`
})

const teacherItems = computed(() => {
    const t = p.value.teacher
    if (!t) return []
    const list = []
    if (t.journal_today_filled !== null) {
        list.push({
            id: 'journal',
            title: 'Jurnal mengajar hari ini',
            subtitle: t.journal_today_filled ? 'Sudah diisi hari ini' : 'Belum diisi hari ini',
            badge: t.journal_today_filled ? 'Selesai' : 'Perlu diisi',
            tone: t.journal_today_filled ? 'good' : 'bad',
            href: route('teacher-journals.index'),
        })
    }
    list.push({
        id: 'admin-guru',
        title: 'Administrasi guru',
        subtitle: `${t.admin_verified} dari ${t.admin_total} dokumen terverifikasi`,
        badge: `${t.admin_verified}/${t.admin_total}`,
        tone: t.admin_total > 0 && t.admin_verified === t.admin_total ? 'good' : 'neutral',
        href: route('teacher-administrations.index'),
    })
    return list
})
</script>

<template>
    <DashboardShell
        :greeting="`Salam, ${user.name || 'Sahabat SDAM'}`"
        :dateLabel="todayLabel"
        :contextLine="contextLine"
    >
        <template #actions>
            <Link
                :href="route('habit.form')"
                class="inline-flex items-center px-3.5 py-2 rounded-xl bg-primary-600 hover:bg-primary-700 text-white text-xs font-bold transition-colors min-h-[44px] sm:min-h-0"
            >
                Isi Habit
            </Link>
            <button
                v-if="att"
                type="button"
                @click="quickAttendance"
                class="inline-flex items-center px-3.5 py-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-bold transition-colors min-h-[44px] sm:min-h-0 cursor-pointer"
            >
                {{ att.checked_in && !att.checked_out ? 'Check-Out' : (att.checked_in ? 'Presensiku' : 'Check-In') }}
            </button>
        </template>

        <template #kpis>
            <StatCard
                label="Presensi hari ini"
                :value="attValue"
                :subtext="att?.status === 'terlambat' ? 'Status: Terlambat' : (att?.checked_in ? 'Tercatat hadir' : 'Silakan lakukan presensi')"
                :tone="attTone"
                :href="att ? route('attendance.index') : null"
            />
            <StatCard
                label="Habit hari ini"
                :value="`${formatNumber(habit.score)} / ${formatNumber(habit.max)}`"
                :progress="habit.percent"
                :subtext="`Streak ${habit.streak || 0} hari · ${habit.vouchers || 0} voucher`"
                tone="primary"
                :href="route('habit.form')"
            />
            <StatCard
                label="Kehadiran bulan ini"
                :value="`${monthlyAtt.hadir + monthlyAtt.terlambat} hari`"
                :subtext="`${monthlyAtt.terlambat} terlambat · ${monthlyAtt.izin} izin/cuti`"
                :tone="monthlyAtt.terlambat > 2 ? 'warn' : 'good'"
                :href="route('attendance.index')"
            />
            <StatCard
                label="Rapor KPI terbaru"
                :value="p.latest_kpi ? p.latest_kpi.score.toFixed(1) : 'Belum ada'"
                :subtext="p.latest_kpi ? `${p.latest_kpi.predicate} · ${p.latest_kpi.period}` : 'Menunggu penilaian periode'"
                :tone="p.latest_kpi ? 'good' : 'neutral'"
                :href="route('performance.index')"
            />
        </template>

        <template #main>
            <div class="md:col-span-7 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-4 flex flex-col min-h-[200px] md:min-h-0 md:h-full">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-2 shrink-0">
                    <div class="flex items-center gap-1 bg-slate-100 dark:bg-slate-800 p-1 rounded-xl">
                        <button
                            type="button"
                            @click="activeTrendTab = 'habit_daily'"
                            class="px-2.5 py-1 rounded-lg text-xs font-bold transition-colors cursor-pointer"
                            :class="activeTrendTab === 'habit_daily' ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-2xs' : 'text-slate-500 dark:text-slate-400 hover:text-slate-700'"
                        >
                            Skor Harian
                        </button>
                        <button
                            type="button"
                            @click="activeTrendTab = 'habit_monthly'"
                            class="px-2.5 py-1 rounded-lg text-xs font-bold transition-colors cursor-pointer"
                            :class="activeTrendTab === 'habit_monthly' ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-2xs' : 'text-slate-500 dark:text-slate-400 hover:text-slate-700'"
                        >
                            Habit Bulanan
                        </button>
                        <button
                            type="button"
                            @click="activeTrendTab = 'attendance_monthly'"
                            class="px-2.5 py-1 rounded-lg text-xs font-bold transition-colors cursor-pointer"
                            :class="activeTrendTab === 'attendance_monthly' ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-2xs' : 'text-slate-500 dark:text-slate-400 hover:text-slate-700'"
                        >
                            Rekap Presensi
                        </button>
                    </div>
                    <span v-if="activeTrendTab === 'attendance_monthly' && deferred?.attendance_monthly_trend?.summary" class="text-xs text-slate-500 dark:text-slate-400 tabular-nums">
                        {{ deferred.attendance_monthly_trend.summary.hadir }} hadir · {{ deferred.attendance_monthly_trend.summary.terlambat }} terlambat · {{ deferred.attendance_monthly_trend.summary.izin }} izin
                    </span>
                    <select
                        v-else-if="activeTrendTab === 'habit_daily' && deferred?.habit_trend?.available_months?.length"
                        :value="deferred.habit_trend.selected_month"
                        @change="changeHabitMonth"
                        aria-label="Pilih bulan skor habit"
                        class="px-2.5 py-1 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-xs font-semibold text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-primary-500/30 cursor-pointer"
                    >
                        <option
                            v-for="m in deferred.habit_trend.available_months"
                            :key="m.value"
                            :value="m.value"
                        >
                            {{ m.label }}
                        </option>
                    </select>
                    <span v-else class="text-xs text-slate-500 dark:text-slate-400">Capaian (%)</span>
                </div>
                <div class="flex-1 min-h-0 flex flex-col">
                    <Deferred data="deferred">
                        <template #fallback>
                            <div class="h-full min-h-[140px] rounded-xl bg-slate-100 dark:bg-slate-800 animate-pulse" />
                        </template>
                        <div v-if="activeTrendTab === 'habit_daily' && deferred?.habit_trend?.daily?.length" class="flex-1 min-h-0 flex flex-col gap-2.5">
                            <div
                                v-if="deferred.habit_trend.summary"
                                class="grid grid-cols-1 sm:grid-cols-2 gap-2 p-2.5 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200/70 dark:border-slate-700/70 shrink-0"
                            >
                                <div>
                                    <div class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Total Skor Bulan Ini</div>
                                    <div class="mt-0.5 flex items-baseline gap-1.5 tabular-nums">
                                        <span class="text-sm font-bold text-slate-900 dark:text-slate-100">
                                            {{ formatNumber(deferred.habit_trend.summary.total_score) }}
                                        </span>
                                        <span class="text-xs text-slate-500 dark:text-slate-400">
                                            / {{ formatNumber(deferred.habit_trend.summary.max_score) }} ({{ deferred.habit_trend.summary.achieved_percentage }}%)
                                        </span>
                                    </div>
                                </div>
                                <div>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Target Bulanan Instansi</span>
                                        <span
                                            class="px-1.5 py-0.5 rounded-full text-[10px] font-bold"
                                            :class="deferred.habit_trend.summary.is_target_reached
                                                ? 'bg-emerald-100 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-300'
                                                : 'bg-amber-100 dark:bg-amber-900/40 text-amber-700 dark:text-amber-300'"
                                        >
                                            {{ deferred.habit_trend.summary.is_target_reached ? 'Tercapai' : `Kurang ${formatNumber(deferred.habit_trend.summary.points_needed)}` }}
                                        </span>
                                    </div>
                                    <div class="mt-0.5 text-xs font-bold text-slate-800 dark:text-slate-200 tabular-nums">
                                        {{ deferred.habit_trend.summary.target_percentage }}% ({{ formatNumber(deferred.habit_trend.summary.target_score) }} poin)
                                    </div>
                                </div>
                            </div>

                            <div class="flex-1 min-h-0 max-h-[360px] md:max-h-none overflow-y-auto pr-1 space-y-1.5">
                                <Link
                                    v-for="item in deferred.habit_trend.daily"
                                    :key="item.date"
                                    :href="route('habit.form', { date: item.date })"
                                    class="flex items-center gap-3 px-2.5 py-1.5 rounded-xl border border-slate-100 dark:border-slate-800 hover:border-primary-300 dark:hover:border-primary-700 hover:bg-primary-50/40 dark:hover:bg-primary-950/20 transition-colors"
                                >
                                    <div class="w-36 sm:w-40 shrink-0 flex items-center gap-1.5">
                                        <span class="text-xs font-semibold text-slate-700 dark:text-slate-200 truncate">
                                            {{ item.label }}
                                        </span>
                                        <span v-if="item.is_today" class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-primary-100 dark:bg-primary-900/50 text-primary-700 dark:text-primary-300 shrink-0 whitespace-nowrap">
                                            Hari ini
                                        </span>
                                    </div>
                                    <div class="flex-1 h-2 bg-slate-100 dark:bg-slate-800 rounded-full overflow-hidden">
                                        <div
                                            class="h-full rounded-full transition-[width]"
                                            :class="item.percent >= (deferred.habit_trend.summary?.target_percentage || 80) ? 'bg-emerald-500' : (item.score > 0 ? 'bg-primary-500' : 'bg-slate-300 dark:bg-slate-700')"
                                            :style="{ width: `${Math.min(100, item.percent)}%` }"
                                        />
                                    </div>
                                    <div class="w-24 text-right text-xs font-semibold tabular-nums shrink-0 text-slate-700 dark:text-slate-300">
                                        {{ formatNumber(item.score) }}<span class="text-slate-400 dark:text-slate-500">/{{ formatNumber(item.max) }}</span>
                                    </div>
                                </Link>
                            </div>
                        </div>
                        <MiniTrendChart
                            v-else-if="activeTrendTab === 'habit_monthly' && deferred?.habit_monthly_trend?.labels?.length"
                            type="bar"
                            :labels="deferred.habit_monthly_trend.labels"
                            :values="deferred.habit_monthly_trend.values"
                            datasetLabel="Capaian Habit Bulanan"
                            unit="%"
                            ariaLabel="Grafik tren habit per bulan"
                        />
                        <MiniTrendChart
                            v-else-if="activeTrendTab === 'attendance_monthly' && deferred?.attendance_monthly_trend?.labels?.length"
                            type="bar"
                            :labels="deferred.attendance_monthly_trend.labels"
                            :values="deferred.attendance_monthly_trend.values"
                            datasetLabel="Hari Hadir"
                            unit=" hari"
                            ariaLabel="Grafik rekap presensi per bulan"
                        />
                        <div v-else class="h-full flex items-center justify-center text-xs text-slate-500 dark:text-slate-400">
                            Belum ada data pada periode ini.
                        </div>
                    </Deferred>
                </div>
            </div>

            <div class="md:col-span-5 flex flex-col gap-3 min-h-0">
                <ActionList
                    v-if="p.teacher"
                    title="Tugas mengajar & perangkat"
                    :items="teacherItems"
                    class="shrink-0"
                />
                <div
                    class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-4 flex flex-col flex-1 min-h-0"
                >
                    <div class="flex items-center justify-between gap-4 shrink-0">
                        <div class="min-w-0">
                            <h2 class="text-sm font-bold text-slate-900 dark:text-slate-100">Progres habit hari ini</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                {{ habit.score || 0 }} dari {{ habit.max || 0 }} poin tercapai
                            </p>
                            <Link :href="route('habit.form')" class="inline-block mt-1.5 text-xs font-semibold text-primary-600 dark:text-primary-400 hover:underline">
                                Lengkapi sekarang →
                            </Link>
                        </div>
                        <ProgressRing :percent="habit.percent || 0" :size="60" :stroke="6" tone="primary" />
                    </div>

                    <div
                        v-if="todayHabitDetails.length"
                        class="mt-3 pt-3 border-t border-slate-100 dark:border-slate-800 flex-1 min-h-0 max-h-[220px] md:max-h-none overflow-y-auto pr-1 space-y-1.5"
                    >
                        <Link
                            v-for="item in todayHabitDetails"
                            :key="item.id"
                            :href="route('habit.form')"
                            class="flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-xl bg-slate-50/80 dark:bg-slate-800/50 hover:bg-primary-50/50 dark:hover:bg-primary-950/30 border border-slate-100 dark:border-slate-800 transition-colors"
                        >
                            <div class="flex items-center gap-2 min-w-0">
                                <span
                                    class="w-2 h-2 rounded-full shrink-0"
                                    :class="item.filled && item.score > 0 ? 'bg-emerald-500' : (item.filled ? 'bg-amber-400' : 'bg-slate-300 dark:bg-slate-600')"
                                />
                                <span class="text-xs font-medium text-slate-700 dark:text-slate-200 truncate">
                                    {{ item.name }}
                                </span>
                            </div>
                            <span
                                class="text-[11px] font-bold tabular-nums shrink-0 px-2 py-0.5 rounded-md"
                                :class="item.filled && item.score > 0
                                    ? 'bg-emerald-100/80 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-300'
                                    : 'bg-slate-200/70 dark:bg-slate-700/70 text-slate-600 dark:text-slate-300'"
                            >
                                {{ item.score }}/{{ item.max_score }}
                            </span>
                        </Link>
                    </div>
                </div>

                <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-4 shrink-0 space-y-2.5">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <h2 class="text-sm font-bold text-slate-900 dark:text-slate-100">Jadwal Sholat</h2>
                                <span class="text-[11px] text-slate-400 dark:text-slate-500">·</span>
                                <span class="text-[11px] font-medium text-slate-500 dark:text-slate-400 truncate">{{ locationName }}</span>
                            </div>
                            <p class="text-[11px] font-medium text-slate-500 dark:text-slate-400 mt-0.5 truncate">
                                {{ todayLabel }}
                            </p>
                        </div>
                        <span
                            v-if="nextPrayerName"
                            class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-primary-50 dark:bg-primary-950/50 text-primary-700 dark:text-primary-300 tabular-nums shrink-0"
                        >
                            {{ nextPrayerName }} {{ countdownText }}
                        </span>
                    </div>
                    <div v-if="prayerList.length" class="grid grid-cols-3 sm:grid-cols-6 gap-1.5">
                        <div
                            v-for="pr in prayerList"
                            :key="pr.name"
                            class="rounded-xl px-1.5 py-2 text-center border transition-colors"
                            :class="nextPrayerName === pr.name
                                ? 'bg-primary-50 dark:bg-primary-950/40 border-primary-300 dark:border-primary-700'
                                : 'bg-slate-50 dark:bg-slate-800/50 border-slate-100 dark:border-slate-800'"
                        >
                            <div
                                class="text-[10px] font-bold uppercase tracking-wide"
                                :class="nextPrayerName === pr.name ? 'text-primary-700 dark:text-primary-300' : 'text-slate-500 dark:text-slate-400'"
                            >
                                {{ pr.name }}
                            </div>
                            <div
                                class="mt-0.5 text-xs font-bold tabular-nums"
                                :class="nextPrayerName === pr.name ? 'text-primary-900 dark:text-primary-100' : 'text-slate-800 dark:text-slate-200'"
                            >
                                {{ pr.time || '-' }}
                            </div>
                        </div>
                    </div>
                    <div v-else class="text-xs text-slate-400 py-2 text-center">
                        Memuat jadwal sholat...
                    </div>

                    <div
                        v-if="tomorrowIslamic.events?.length"
                        class="rounded-xl px-3 py-2 bg-amber-50/90 dark:bg-amber-950/30 border border-amber-200/80 dark:border-amber-800/50 flex flex-col gap-1"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[11px] font-bold text-amber-900 dark:text-amber-200">
                                Pengingat Besok
                            </span>
                            <span v-if="tomorrowIslamic.hijriLabel" class="text-[10px] font-semibold text-amber-700 dark:text-amber-300">
                                {{ tomorrowIslamic.hijriLabel }}
                            </span>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <span
                                v-for="(ev, idx) in tomorrowIslamic.events"
                                :key="idx"
                                class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold"
                                :class="ev.type === 'holiday'
                                    ? 'bg-emerald-100 dark:bg-emerald-900/50 text-emerald-800 dark:text-emerald-200'
                                    : 'bg-amber-200/70 dark:bg-amber-900/50 text-amber-900 dark:text-amber-100'"
                            >
                                {{ ev.label }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </template>

        <template #sidebar>
            <button
                v-if="activeVouchers.length > 0"
                type="button"
                @click="showVoucherModal = true"
                class="w-full text-left bg-emerald-50 dark:bg-emerald-950/30 border border-emerald-200 dark:border-emerald-800/50 hover:border-emerald-400 rounded-2xl p-3.5 shrink-0 transition-colors cursor-pointer"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-bold text-emerald-900 dark:text-emerald-200">Voucher Habit Tersedia</span>
                    <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-200/80 dark:bg-emerald-900/60 text-emerald-900 dark:text-emerald-100">
                        {{ activeVouchers.length }} voucher
                    </span>
                </div>
                <p class="text-xs text-emerald-800 dark:text-emerald-300 mt-1">
                    Voucher telah terbit dan siap ditukarkan di Koperasi Sekolah.
                </p>
            </button>
            <button
                v-if="missedDates.length > 0"
                type="button"
                @click="showMissedDatesModal = true"
                class="w-full text-left bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800/50 hover:border-amber-400 rounded-2xl p-3.5 shrink-0 transition-colors cursor-pointer"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-bold text-amber-900 dark:text-amber-200">Habit Belum Terisi</span>
                    <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-200/80 dark:bg-amber-900/60 text-amber-900 dark:text-amber-100">
                        {{ missedDates.length }} hari
                    </span>
                </div>
                <p class="text-xs text-amber-800 dark:text-amber-300 mt-1">
                    Tanggal nilai 0 / belum diisi:
                </p>
                <div class="flex flex-wrap gap-1 mt-1.5">
                    <span
                        v-for="date in missedDates.slice(0, 8)"
                        :key="date"
                        class="px-1.5 py-0.5 rounded-md text-[11px] font-medium bg-amber-100 dark:bg-amber-900/50 text-amber-900 dark:text-amber-100 border border-amber-200/80 dark:border-amber-800/60"
                    >
                        {{ formatShortMissedDate(date) }}
                    </span>
                    <span
                        v-if="missedDates.length > 8"
                        class="px-1.5 py-0.5 rounded-md text-[11px] font-medium text-amber-800 dark:text-amber-300"
                    >
                        +{{ missedDates.length - 8 }} lainnya
                    </span>
                </div>
            </button>
            <NotificationsCard class="flex-1 min-h-[180px]" />
            <div v-if="dashboard.announcement" class="bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800/50 rounded-2xl p-3.5 shrink-0">
                <div class="text-xs font-bold text-amber-900 dark:text-amber-200">Pengumuman</div>
                <p class="text-xs text-amber-800 dark:text-amber-300 mt-1 line-clamp-3">{{ dashboard.announcement }}</p>
            </div>
        </template>
    </DashboardShell>

    <Modal :show="showMissedDatesModal" max-width="md" @close="showMissedDatesModal = false">
        <div class="p-5 sm:p-6">
            <div class="flex items-start gap-3.5">
                <div class="w-10 h-10 rounded-xl bg-amber-100 dark:bg-amber-900/40 text-amber-600 dark:text-amber-400 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" />
                    </svg>
                </div>
                <div>
                    <h3 class="text-base font-bold text-slate-900 dark:text-slate-100">
                        Ada hari yang belum terisi
                    </h3>
                    <p class="mt-1 text-xs sm:text-sm text-slate-600 dark:text-slate-400 leading-relaxed">
                        Terdapat <strong class="text-slate-900 dark:text-slate-100">{{ missedDates.length }} hari</strong> yang belum diisi laporan ibadahnya. Lengkapi catatan agar skor bulanan tetap maksimal.
                    </p>
                </div>
            </div>

            <div class="mt-4 max-h-60 overflow-y-auto pr-1 space-y-2">
                <Link
                    v-for="date in missedDates"
                    :key="date"
                    :href="route('habit.form', { date })"
                    class="flex items-center justify-between px-3.5 py-2.5 bg-slate-50 dark:bg-slate-800/60 hover:bg-primary-50 dark:hover:bg-primary-950/40 border border-slate-200 dark:border-slate-700 hover:border-primary-300 rounded-xl transition-colors group"
                >
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-200 group-hover:text-primary-700 dark:group-hover:text-primary-300">
                        {{ formatMissedDate(date) }}
                    </span>
                    <span class="text-xs font-bold text-primary-600 dark:text-primary-400">
                        Isi →
                    </span>
                </Link>
            </div>

            <div class="mt-5 flex justify-end">
                <button
                    type="button"
                    @click="showMissedDatesModal = false"
                    class="px-4 py-2 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-200 dark:hover:bg-slate-700 transition-colors cursor-pointer"
                >
                    Tutup
                </button>
            </div>
        </div>
    </Modal>

    <Modal :show="showVoucherModal" max-width="md" @close="closeVoucherModal">
        <div class="p-5 sm:p-6">
            <div class="flex items-start gap-3.5">
                <div class="w-10 h-10 rounded-xl bg-emerald-100 dark:bg-emerald-900/40 text-emerald-600 dark:text-emerald-400 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z" />
                    </svg>
                </div>
                <div>
                    <h3 class="text-base font-bold text-slate-900 dark:text-slate-100">
                        Voucher Habit Belum Ditukarkan
                    </h3>
                    <p class="mt-1 text-xs sm:text-sm text-slate-600 dark:text-slate-400 leading-relaxed">
                        Anda memiliki <strong class="text-slate-900 dark:text-slate-100">{{ activeVouchers.length }} voucher</strong> yang telah terbit. Tukarkan di Koperasi Sekolah atau konversikan ke saldo RFID.
                    </p>
                </div>
            </div>

            <div class="mt-4 max-h-60 overflow-y-auto pr-1 space-y-2">
                <div
                    v-for="v in activeVouchers"
                    :key="v.id"
                    class="px-3.5 py-2.5 bg-emerald-50/60 dark:bg-emerald-950/30 border border-emerald-200/80 dark:border-emerald-800/50 rounded-xl"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-bold text-slate-900 dark:text-slate-100 truncate">{{ v.title }}</span>
                        <span class="px-2 py-0.5 rounded-md text-[11px] font-mono font-bold bg-white dark:bg-slate-900 border border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300 shrink-0">
                            {{ v.voucher_code }}
                        </span>
                    </div>
                    <div class="mt-1 flex items-center justify-between gap-2 text-[11px] text-slate-600 dark:text-slate-400">
                        <span class="truncate">{{ v.reward_value }}</span>
                        <span v-if="v.valid_until" class="shrink-0">Berlaku s/d {{ v.valid_until }}</span>
                    </div>
                </div>
            </div>

            <div class="mt-5 flex items-center justify-end gap-2">
                <button
                    type="button"
                    @click="closeVoucherModal"
                    class="px-4 py-2 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-200 dark:hover:bg-slate-700 transition-colors cursor-pointer"
                >
                    Nanti Saja
                </button>
                <Link
                    :href="route('habit.vouchers')"
                    class="px-4 py-2 rounded-xl text-xs font-bold bg-emerald-600 hover:bg-emerald-700 text-white transition-colors"
                >
                    Lihat &amp; Tukarkan
                </Link>
            </div>
        </div>
    </Modal>
</template>
