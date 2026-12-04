<script setup>
import { ref, computed } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import PageContainer from '@/Components/UI/PageContainer.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import Modal from '@/Components/UI/Modal.vue'
import Barcode128 from '@/Components/UI/Barcode128.vue'
import { useConfirm } from '@/Composables/useConfirm'
import { useToast } from '@/Composables/useToast'
import { IconVoucher } from '@/Components/Icons'
import { formatIsoDateId, getVoucherStatusBadge } from '@/utils/formatters'

const props = defineProps({
    selectedPeriod: {
        type: String,
        required: true,
    },
    periodName: {
        type: String,
        required: true,
    },
    isCurrentMonth: {
        type: Boolean,
        default: true,
    },
    daysRemaining: {
        type: Number,
        default: 0,
    },
    totalScore: {
        type: Number,
        default: 0,
    },
    maxPossibleScore: {
        type: Number,
        default: 0,
    },
    achievedPercentage: {
        type: Number,
        default: 0,
    },
    targetPercentage: {
        type: Number,
        default: 80,
    },
    targetScoreNeeded: {
        type: Number,
        default: 0,
    },
    pointsNeeded: {
        type: Number,
        default: 0,
    },
    percentageNeeded: {
        type: Number,
        default: 0,
    },
    isTargetReached: {
        type: Boolean,
        default: false,
    },
    currentVoucher: {
        type: Object,
        default: null,
    },
    voucherHistory: {
        type: Array,
        default: () => [],
    },
    schoolSettings: {
        type: Object,
        default: () => ({}),
    },
    availablePeriods: {
        type: Array,
        default: () => [],
    },
    userCoopBalance: {
        type: Number,
        default: 0,
    },
    userRfidUid: {
        type: String,
        default: '',
    },
})

const page = usePage()
const user = computed(() => page.props.auth?.user ?? {})
const { confirm } = useConfirm()
const toast = useToast()

const selectedMonth = ref(props.selectedPeriod)
const isClaiming = ref(false)
const copiedCode = ref(false)
const selectedVoucherForModal = ref(null)
const isModalOpen = ref(false)

const onPeriodChange = () => {
    router.get(route('habit.vouchers'), { period: selectedMonth.value }, {
        preserveState: true,
        preserveScroll: true,
    })
}

// Copy voucher code
const copyVoucherCode = async (code) => {
    try {
        await navigator.clipboard.writeText(code)
        copiedCode.value = true
        toast.success(`Kode voucher ${code} berhasil disalin!`)
        setTimeout(() => {
            copiedCode.value = false
        }, 3000)
    } catch {
        toast.info(`Kode voucher: ${code}`)
    }
}

// Claim voucher
const handleClaimVoucher = async (voucher) => {
    if (!voucher || voucher.status === 'claimed') return

    const ok = await confirm({
        title: 'Klaim Voucher Habit',
        message: `Apakah Anda yakin ingin mengklaim ${voucher.reward_title || 'Voucher Penghargaan Habit'} periode ${props.periodName}?`,
        confirmText: 'Ya, Klaim Sekarang',
        type: 'primary',
    })

    if (!ok) return

    isClaiming.value = true
    router.post(route('habit.vouchers.claim', voucher.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            isClaiming.value = false
        },
    })
}

// Transfer voucher ke Saldo Kartu RFID Presensi Guru
const isTransferring = ref(false)
const transferToRfid = async (voucher) => {
    const isConfirmed = await confirm({
        title: 'Transfer ke Saldo Kartu RFID Presensi?',
        message: `Voucher senilai ${voucher.reward_value} akan dimasukkan ke Saldo Kartu Presensi Anda. Saldo dapat langsung digunakan belanja di Koperasi Sekolah cukup dengan tap kartu RFID Anda. Lanjutkan?`,
        confirmText: 'Ya, Masukkan ke Saldo Kartu',
        cancelText: 'Batal',
    })

    if (!isConfirmed) return

    isTransferring.value = true
    router.post(route('habit.vouchers.convert-to-rfid', voucher.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            isTransferring.value = false
        },
    })
}

const revertFromRfid = async (voucher, closeAfter = false) => {
    const isConfirmed = await confirm({
        title: 'Batalkan Transfer ke Saldo RFID?',
        message: `Saldo Kartu RFID sebesar nilai ${voucher.reward_value} akan ditarik kembali dan voucher ${voucher.voucher_code} akan aktif lagi untuk ditukarkan di Koperasi Sekolah. Lanjutkan?`,
        confirmText: 'Ya, Batalkan Transfer',
        cancelText: 'Tutup',
        type: 'danger',
    })

    if (!isConfirmed) return

    isTransferring.value = true
    router.post(route('habit.vouchers.revert-rfid', voucher.id), {}, {
        preserveScroll: true,
        onSuccess: () => {
            if (closeAfter) closeVoucherModal()
        },
        onFinish: () => {
            isTransferring.value = false
        },
    })
}

// Open modal detail voucher
const openVoucherModal = (voucher) => {
    selectedVoucherForModal.value = voucher
    isModalOpen.value = true
}

const closeVoucherModal = () => {
    isModalOpen.value = false
    selectedVoucherForModal.value = null
}

// Print voucher
const printVoucher = () => {
    window.print()
}

// Formatter tanggal ISO (Y-m-d) ke bahasa Indonesia tanpa new Date(...)
const formatDate = (dateString) => formatIsoDateId(dateString)

const currentVoucherBadge = computed(() =>
    props.currentVoucher ? getVoucherStatusBadge(props.currentVoucher) : null
)
</script>

<template>
    <Head title="Voucher Apresiasi Habit Pegawai" />

    <AuthenticatedLayout>
        <PageContainer size="xl" class="print:hidden">
            <!-- ── HEADER HALAMAN ─────────────────────── -->
            <PageHeader
                title="Voucher Apresiasi Habit"
                subtitle="Penghargaan bagi pegawai yang berhasil mencapai target habit yang ditetapkan oleh sekolah."
                class="print:hidden"
            >
                <template #badge>
                    <span class="text-xs px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300 border border-amber-300 dark:border-amber-700 font-bold">
                        Reward Sekolah
                    </span>
                </template>
                <template #actions>
                    <div class="flex items-center gap-2">
                        <label for="voucher-period-select" class="text-xs font-bold text-slate-500 dark:text-slate-400 whitespace-nowrap">Periode:</label>
                        <select
                            id="voucher-period-select"
                            v-model="selectedMonth"
                            @change="onPeriodChange"
                            class="min-h-[44px] sm:min-h-0 text-xs font-bold rounded-xl border border-theme bg-card-subtle px-3 py-2 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-primary-500 cursor-pointer shadow-2xs"
                        >
                            <option v-for="opt in availablePeriods" :key="opt.period" :value="opt.period">
                                {{ opt.label }}
                            </option>
                        </select>
                    </div>
                </template>
            </PageHeader>

            <!-- ── BARIS ATAS: KARTU ATM RFID & STATUS PENCAPAIAN ─────────────── -->
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
            <!-- ── ATM RFID CARD: SALDO BELANJA KOPERASI GURU (8.5 x 5 cm) ───── -->
            <div class="lg:col-span-4 flex justify-center lg:justify-start">
                <div class="w-full max-w-[8.5cm] h-[5cm] rounded-2xl bg-slate-200 p-3.5 text-slate-900 shadow-md border border-slate-300 flex flex-col justify-between overflow-hidden">
                    <!-- Top-Right: Logo Sekolah + Koperasi Rabbani (2 Baris) -->
                    <div class="flex items-center justify-end gap-2">
                        <div class="text-right leading-tight">
                            <span class="block text-[9px] font-bold uppercase tracking-widest text-slate-600">
                                Koperasi
                            </span>
                            <span class="block text-[11px] font-extrabold tracking-wide text-amber-700">
                                Rabbani
                            </span>
                        </div>
                        <div class="w-7 h-7 rounded-lg bg-white p-1 border border-slate-300 flex items-center justify-center shrink-0">
                            <img src="/logo.png" alt="Logo Sekolah" class="w-full h-full object-contain" />
                        </div>
                    </div>

                    <!-- Middle: Chip EMV di Kiri (posisi kartu ATM) + Saldo & Barcode RFID -->
                    <div class="flex items-center justify-between gap-2">
                        <div class="space-y-1.5 min-w-0">
                            <div class="flex items-center gap-1.5">
                                <!-- EMV Chip Gold -->
                                <div class="w-8 h-5 rounded-sm bg-amber-300 border border-amber-500/60 shadow-inner relative overflow-hidden shrink-0" aria-hidden="true">
                                    <div class="absolute inset-x-0 top-1/2 h-px bg-amber-700/35"></div>
                                    <div class="absolute inset-y-0 left-1/3 w-px bg-amber-700/35"></div>
                                    <div class="absolute inset-y-0 right-1/3 w-px bg-amber-700/35"></div>
                                </div>
                                <svg class="w-3.5 h-3.5 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 15.75a5.25 5.25 0 010-7.5m3 10.5a9.75 9.75 0 010-13.5m3 16.5a14.25 14.25 0 010-19.5" />
                                </svg>
                            </div>
                            <div>
                                <p class="text-[9px] font-semibold uppercase tracking-wider text-slate-600">Saldo Kartu RFID</p>
                                <div class="text-lg font-black tracking-tight tabular-nums text-slate-900 leading-tight">
                                    Rp {{ (userCoopBalance || 0).toLocaleString('id-ID') }}
                                </div>
                            </div>
                        </div>

                        <div v-if="userRfidUid || user.nip" class="bg-white px-1.5 py-1 rounded-md border border-slate-300 shrink-0 self-end">
                            <Barcode128 :value="String(userRfidUid || user.nip)" :height="20" />
                        </div>
                    </div>

                    <!-- Bottom: Pemegang Kartu & No. RFID / NIP -->
                    <div class="flex items-end justify-between gap-2 pt-1.5 border-t border-slate-300">
                        <div class="min-w-0">
                            <span class="text-[8px] uppercase tracking-wider text-slate-500 block">Pemegang Kartu</span>
                            <span class="text-[11px] font-bold text-slate-900 truncate block">{{ user.name }}</span>
                        </div>
                        <div class="text-right shrink-0">
                            <span class="text-[8px] uppercase tracking-wider text-slate-500 block">No. RFID / NIP</span>
                            <span class="font-mono text-[10px] font-bold tracking-wider text-slate-800">
                                {{ userRfidUid || user.nip || 'Belum Terhubung' }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ── CARD 1: STATUS PENCAPAIAN TARGET BULAN TERPILIH ──────────────── -->
            <div class="lg:col-span-8 bg-sidebar rounded-2xl border border-theme shadow-xs p-5 sm:p-6 flex flex-col justify-between gap-5">
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <span class="text-[11px] font-black uppercase tracking-wider text-primary-600 dark:text-primary-400">
                            Pencapaian Bulan {{ periodName }}
                        </span>
                        <h2 class="text-lg font-bold text-slate-800 dark:text-slate-100 mt-0.5 flex flex-wrap items-center gap-2">
                            <span>Status Target Sekolah:</span>
                            <span
                                :class="[
                                    'inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-black shadow-2xs',
                                    isTargetReached
                                        ? 'bg-emerald-100 text-emerald-800 border border-emerald-300 dark:bg-emerald-950/70 dark:text-emerald-300 dark:border-emerald-800'
                                        : 'bg-amber-100 text-amber-800 border border-amber-300 dark:bg-amber-950/70 dark:text-amber-300 dark:border-amber-800'
                                ]"
                            >
                                <svg v-if="isTargetReached" class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <svg v-else class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <span>{{ isTargetReached ? 'Target Tercapai' : 'Belum Mencapai Target' }}</span>
                            </span>
                        </h2>
                    </div>

                    <!-- Target vs Skor Saya -->
                    <div class="flex items-center gap-4 text-center">
                        <div class="px-3.5 py-2 rounded-2xl bg-card-subtle border border-theme shadow-2xs">
                            <p class="text-[10px] font-bold text-slate-400 uppercase">Target Sekolah</p>
                            <p class="text-base font-black text-slate-800 dark:text-slate-200">{{ targetPercentage }}%</p>
                        </div>
                        <div class="px-3.5 py-2 rounded-2xl bg-card-subtle border border-theme shadow-2xs">
                            <p class="text-[10px] font-bold text-slate-400 uppercase">Pencapaian Anda</p>
                            <p :class="['text-base font-black', isTargetReached ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400']">
                                {{ achievedPercentage }}%
                            </p>
                        </div>
                        <div class="px-3.5 py-2 rounded-2xl bg-card-subtle border border-theme shadow-2xs">
                            <p class="text-[10px] font-bold text-slate-400 uppercase">Total Skor</p>
                            <p class="text-base font-black text-slate-800 dark:text-slate-200">{{ totalScore }} <span class="text-[10px] font-normal text-slate-400">/ {{ maxPossibleScore }}</span></p>
                        </div>
                    </div>
                </div>

                <!-- Progress Bar Visual -->
                <div class="space-y-2">
                    <div class="flex justify-between text-xs font-semibold text-slate-500 dark:text-slate-400">
                        <span>Skor Diperoleh: <strong>{{ totalScore }} poin</strong></span>
                        <span>Target Minimal: <strong>{{ targetScoreNeeded }} poin ({{ targetPercentage }}%)</strong></span>
                    </div>

                    <div class="relative w-full h-4 bg-slate-100 dark:bg-slate-800/80 rounded-full overflow-hidden border border-theme">
                        <div
                            class="h-full rounded-full transition-all duration-700 ease-out"
                            :class="[
                                isTargetReached
                                    ? 'bg-gradient-to-r from-emerald-500 to-teal-400 shadow-sm shadow-emerald-500/50'
                                    : 'bg-gradient-to-r from-amber-500 to-yellow-400'
                            ]"
                            :style="{ width: `${Math.min(100, achievedPercentage)}%` }"
                        />
                        <!-- Garis target penanda threshold -->
                        <div
                            class="absolute top-0 bottom-0 w-0.5 bg-rose-500 z-10"
                            :style="{ left: `${Math.min(100, targetPercentage)}%` }"
                            :title="`Batas Target Sekolah: ${targetPercentage}%`"
                        />
                    </div>

                    <div class="flex items-center justify-between text-[11px] pt-1">
                        <p v-if="isTargetReached" class="text-emerald-700 dark:text-emerald-400 font-bold flex items-center gap-1.5">
                            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09z" />
                            </svg>
                            <span>Alhamdulillah! Anda berhak mendapatkan voucher penghargaan target habit untuk periode ini.</span>
                        </p>
                        <p v-else class="text-amber-700 dark:text-amber-400 font-medium flex items-center gap-1.5">
                            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z" />
                            </svg>
                            <span>Kurang <strong>{{ pointsNeeded }} poin</strong> ({{ percentageNeeded }}%) lagi untuk membuka Voucher Habit periode ini.</span>
                        </p>

                        <span v-if="isCurrentMonth && daysRemaining > 0" class="text-slate-400 text-[10px]">
                            Tersisa <strong>{{ daysRemaining }} hari</strong> di bulan ini
                        </span>
                    </div>
                </div>
            </div>
            </div>

            <!-- ── 3 KOLOM: VOUCHER PERIODE INI, RIWAYAT, & KETENTUAN ───────────── -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
            <!-- ── CARD 2: VOUCHER PENGHARGAAN (TAMPILAN TIKET PREMIUM) ─────────── -->
            <div v-if="currentVoucher" class="space-y-3">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-black uppercase tracking-wider text-slate-400">
                        Voucher Anda untuk Periode Ini:
                    </h3>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            @click="printVoucher"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 min-h-[44px] sm:min-h-0 rounded-xl bg-card-subtle hover:bg-slate-200 dark:hover:bg-slate-800 border border-theme text-xs font-bold text-slate-700 dark:text-slate-200 transition-all cursor-pointer shadow-2xs"
                        >
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                            </svg>
                            <span>Cetak Voucher</span>
                        </button>
                    </div>
                </div>

                <!-- TIKET VOUCHER UTAMA -->
                <div class="relative bg-gradient-to-br from-amber-500/10 via-amber-400/5 to-emerald-500/10 dark:from-amber-950/40 dark:via-slate-900 dark:to-emerald-950/30 rounded-2xl border-2 border-amber-400/60 dark:border-amber-600/50 p-6 sm:p-8 shadow-xl overflow-hidden backdrop-blur-md">
                    
                    <!-- Ornamen Background Watermark -->
                    <div class="absolute -right-8 -bottom-8 w-64 h-64 text-amber-500/5 pointer-events-none select-none">
                        <IconVoucher class="w-full h-full" />
                    </div>

                    <div class="relative z-10 flex flex-col justify-between gap-5">
                        
                        <!-- Sisi Kiri: Detail Penghargaan & Sekolah -->
                        <div class="space-y-4 flex-1">
                            <!-- Header Voucher -->
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 rounded-2xl bg-primary-100 dark:bg-primary-950/70 border border-primary-300 dark:border-primary-800 flex items-center justify-center p-1 shadow-2xs flex-shrink-0">
                                    <img src="/logo.png" alt="Logo SDAM" class="w-full h-full object-contain" />
                                </div>
                                <div>
                                    <p class="text-[10px] font-black uppercase tracking-widest text-amber-700 dark:text-amber-400 leading-none">
                                        SD MUHAMMADIYAH AL MUJAHIDIN WONOSARI
                                    </p>
                                    <h4 class="text-lg sm:text-xl font-black text-slate-800 dark:text-slate-100 leading-tight mt-0.5">
                                        {{ currentVoucher.title }}
                                    </h4>
                                </div>
                            </div>

                            <!-- Reward Info -->
                            <div class="p-4 rounded-2xl bg-white/70 dark:bg-slate-900/70 border border-amber-300/80 dark:border-amber-700/60 shadow-xs space-y-2">
                                <div>
                                    <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Bentuk Reward Apresiasi:</span>
                                    <div class="text-base sm:text-lg font-black text-amber-600 dark:text-amber-400 flex items-center gap-2">
                                        <IconVoucher class="w-5 h-5 shrink-0" aria-hidden="true" />
                                        <span>{{ currentVoucher.reward_value }}</span>
                                    </div>
                                </div>
                                <div class="flex items-center gap-2 pt-1 border-t border-amber-200/50 dark:border-amber-800/40 text-xs text-slate-700 dark:text-slate-300">
                                    <span class="font-bold text-emerald-700 dark:text-emerald-400 flex items-center gap-1.5">
                                        <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 21v-7.5a.75.75 0 01.75-.75h3a.75.75 0 01.75.75V21m-4.5 0H2.36m11.14 0H18m0 0h3.64m-1.39 0V9.349m-16.5 11.65V9.35m0 0a3.001 3.001 0 003.75-.615A2.993 2.993 0 009.75 9.75c.896 0 1.7-.393 2.25-1.016a2.993 2.993 0 002.25 1.016c.896 0 1.7-.393 2.25-1.016a3.001 3.001 0 003.75.614m-16.5 0a3.004 3.004 0 01-.621-4.72L4.318 3.44A1.5 1.5 0 015.378 3h13.243a1.5 1.5 0 011.06.44l1.19 1.189a3 3 0 01-.621 4.72m-13.5 8.65h3.75a.75.75 0 00.75-.75V13.5a.75.75 0 00-.75-.75H6.75a.75.75 0 00-.75.75v3.75c0 .415.336.75.75.75z" />
                                        </svg>
                                        <span>Tempat Penukaran:</span>
                                    </span>
                                    <span class="font-black text-slate-800 dark:text-slate-100">{{ schoolSettings.redeem_location || 'Koperasi Sekolah' }}</span>
                                </div>  
                                <p class="text-xs text-slate-600 dark:text-slate-300 pt-0.5">
                                    {{ currentVoucher.description }}
                                </p>
                            </div>

                            <!-- Metadata Pegawai & Validitas -->
                            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 text-xs">
                                <div>
                                    <span class="text-slate-400 text-[10px] uppercase font-bold block">Penerima</span>
                                    <span class="font-bold text-slate-800 dark:text-slate-100">{{ user.name }}</span>
                                </div>
                                <div>
                                    <span class="text-slate-400 text-[10px] uppercase font-bold block">Pencapaian Habit</span>
                                    <span class="font-extrabold text-emerald-600 dark:text-emerald-400">
                                        {{ currentVoucher.achieved_percentage }}% <span class="text-slate-400 font-normal">(Target {{ currentVoucher.target_percentage }}%)</span>
                                    </span>
                                </div>
                                <div class="col-span-2 sm:col-span-1">
                                    <span class="text-slate-400 text-[10px] uppercase font-bold block">Masa Berlaku</span>
                                    <span class="font-bold text-slate-700 dark:text-slate-200">
                                        s/d {{ formatDate(currentVoucher.valid_until) }}
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Sisi Kanan: Kode Voucher, Status, & Aksi Klaim -->
                        <div class="flex flex-col items-center justify-center p-4 rounded-2xl bg-white/80 dark:bg-slate-900/80 border border-theme shadow-xs space-y-4 w-full text-center">
                            
                            <!-- Status Penukaran Koperasi -->
                            <div v-if="currentVoucherBadge">
                                <span
                                    :class="[
                                        'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-black border',
                                        currentVoucherBadge.cls,
                                        currentVoucherBadge.key === 'available' ? 'animate-pulse' : '',
                                    ]"
                                >
                                    <svg v-if="currentVoucherBadge.key === 'rfid'" class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5z" />
                                    </svg>
                                    <svg v-else-if="currentVoucherBadge.key === 'koperasi'" class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <svg v-else-if="currentVoucherBadge.key === 'expired'" class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <svg v-else class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <span>{{ currentVoucherBadge.label }}</span>
                                </span>

                                <span v-if="currentVoucher.is_redeemed" class="block text-[10px] text-slate-500 dark:text-slate-400 mt-1.5">
                                    Ditukarkan pada {{ currentVoucher.claimed_at || '-' }}
                                    <span v-if="currentVoucher.redeemed_by_name">oleh {{ currentVoucher.redeemed_by_name }}</span>
                                </span>
                            </div>

                            <!-- Kode Voucher Besar + Barcode Scan Koperasi -->
                            <div class="w-full space-y-2">
                                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block">KODE VOUCHER KOPERASI</span>
                                <div class="px-3 py-2 rounded-xl bg-white border border-slate-200 dark:border-slate-700">
                                    <Barcode128 :value="currentVoucher.voucher_code" :height="38" />
                                </div>
                                <div class="px-4 py-2 rounded-xl bg-slate-100 dark:bg-slate-800 border-2 border-dashed border-amber-500/60 font-mono text-base font-black text-slate-800 dark:text-slate-100 tracking-wider">
                                    {{ currentVoucher.voucher_code }}
                                </div>
                            </div>

                            <!-- Tombol Salin Kode -->
                            <button
                                type="button"
                                @click="copyVoucherCode(currentVoucher.voucher_code)"
                                class="inline-flex items-center justify-center gap-1.5 px-3 min-h-[44px] sm:min-h-0 text-xs font-bold text-primary-600 dark:text-primary-400 hover:underline cursor-pointer rounded-xl"
                            >
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                </svg>
                                <span>{{ copiedCode ? 'Tersalin!' : 'Salin Kode' }}</span>
                            </button>

                            <!-- Tombol Transfer ke Saldo Kartu RFID -->
                            <button
                                v-if="!currentVoucher.is_redeemed && !currentVoucher.is_expired"
                                type="button"
                                @click="transferToRfid(currentVoucher)"
                                :disabled="isTransferring"
                                class="w-full py-2.5 px-3 min-h-[44px] sm:min-h-0 rounded-xl font-bold text-xs bg-emerald-600 hover:bg-emerald-700 text-white transition-all shadow-md shadow-emerald-600/20 flex items-center justify-center gap-1.5 cursor-pointer"
                            >
                                <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5z" />
                                </svg>
                                <span>{{ isTransferring ? 'Memproses...' : 'Transfer ke Saldo Kartu RFID Presensi' }}</span>
                            </button>

                            <!-- Tombol Batalkan Transfer ke Saldo Kartu RFID -->
                            <button
                                v-else-if="currentVoucher.is_redeemed && currentVoucher.is_rfid_converted && !currentVoucher.is_expired"
                                type="button"
                                @click="revertFromRfid(currentVoucher)"
                                :disabled="isTransferring"
                                class="w-full py-2 px-3 min-h-[44px] sm:min-h-0 rounded-xl font-bold text-xs bg-rose-50 hover:bg-rose-100 text-rose-700 dark:bg-rose-950/40 dark:hover:bg-rose-900/50 dark:text-rose-300 border border-rose-200 dark:border-rose-800/60 transition-all flex items-center justify-center gap-1.5 cursor-pointer"
                            >
                                <span>{{ isTransferring ? 'Memproses...' : 'Batalkan Transfer Saldo RFID' }}</span>
                            </button>

                            <!-- Petunjuk Penukaran -->
                            <p class="text-[11px] text-slate-500 dark:text-slate-400">
                                Tunjukkan kode ini kepada petugas di <strong>Koperasi Sekolah</strong> untuk ditukarkan dengan reward Anda.
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Pesan jika target tercapai tapi belum diterbitkan oleh Admin, ATAU belum tercapai -->
            <div v-else class="bg-card-subtle rounded-2xl border border-dashed border-theme p-8 text-center space-y-3">
                <div class="w-16 h-16 rounded-2xl flex items-center justify-center mx-auto shadow-xs" :class="isTargetReached ? 'bg-emerald-100 dark:bg-emerald-950/40 text-emerald-600 dark:text-emerald-400' : 'bg-amber-100 dark:bg-amber-950/40 text-amber-600 dark:text-amber-400'">
                    <svg v-if="isTargetReached" class="w-8 h-8" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <IconVoucher v-else class="w-8 h-8" aria-hidden="true" />
                </div>
                
                <template v-if="isTargetReached">
                    <h3 class="text-base font-black text-slate-800 dark:text-slate-100">
                        Target Habit Bulan {{ periodName }} Berhasil Anda Capai! ({{ achievedPercentage }}%)
                    </h3>
                    <p class="text-xs sm:text-sm text-slate-500 dark:text-slate-400 max-w-lg mx-auto">
                        Alhamdulillah, pencapaian habit Anda telah memenuhi target sekolah ({{ targetPercentage }}%). Voucher apresiasi koperasi sedang dalam proses penerbitan resmi oleh <strong>Admin / Manajemen Sekolah</strong>. Begitu diterbitkan oleh Admin, kartu voucher Anda akan langsung aktif di sini.
                    </p>
                </template>

                <template v-else>
                    <h3 class="text-base font-bold text-slate-800 dark:text-slate-100">
                        Voucher Belum Tersedia untuk Bulan {{ periodName }}
                    </h3>
                    <p class="text-xs sm:text-sm text-slate-500 dark:text-slate-400 max-w-md mx-auto">
                        Pencapaian habit Anda saat ini <strong>{{ achievedPercentage }}%</strong>. Anda membutuhkan <strong>{{ pointsNeeded }} poin</strong> ({{ percentageNeeded }}%) lagi untuk memenuhi target sekolah ({{ targetPercentage }}%).
                    </p>
                    <div class="pt-2">
                        <a
                            :href="route('habit.form')"
                            class="inline-flex items-center justify-center gap-2 px-4 py-2 min-h-[44px] sm:min-h-0 rounded-xl bg-primary-600 hover:bg-primary-700 text-white font-bold text-xs shadow-xs transition-all cursor-pointer"
                        >
                            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0115.75 21H5.25A2.25 2.25 0 013 18.75V8.25A2.25 2.25 0 015.25 6H10" />
                            </svg>
                            <span>Isi Habit Sekarang</span>
                        </a>
                    </div>
                </template>
            </div>

            <!-- ── SECTION 3: RIWAYAT VOUCHER TERDAHULU ──────────────────────────── -->
            <div class="bg-sidebar rounded-2xl border border-theme shadow-xs p-5 sm:p-6 space-y-4">
                <div class="flex items-center justify-between pb-3 border-b border-subtle">
                    <div>
                        <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">
                            Riwayat Voucher Apresiasi Anda
                        </h3>
                        <p class="text-xs text-slate-400">
                            Daftar seluruh voucher habit yang pernah Anda dapatkan dari sekolah.
                        </p>
                    </div>
                    <span class="text-xs font-bold px-2.5 py-1 rounded-full bg-card-subtle text-slate-600 dark:text-slate-300 border border-theme">
                        {{ voucherHistory.length }} Voucher
                    </span>
                </div>

                <div v-if="voucherHistory.length > 0" class="grid grid-cols-1 gap-3">
                    <div
                        v-for="v in voucherHistory"
                        :key="v.id"
                        class="p-4 rounded-2xl bg-card-subtle/80 hover:bg-card-subtle border border-theme transition-all space-y-2.5 shadow-2xs cursor-pointer group"
                        @click="openVoucherModal(v)"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-black text-primary-600 dark:text-primary-400">
                                Periode {{ v.period }}
                            </span>
                            <span
                                :class="[
                                    'inline-flex items-center text-[10px] font-bold px-2.5 py-0.5 rounded-full border',
                                    getVoucherStatusBadge(v).cls,
                                ]"
                            >
                                {{ getVoucherStatusBadge(v).label }}
                            </span>
                        </div>

                        <div>
                            <p class="text-xs font-bold text-slate-800 dark:text-slate-100 group-hover:text-primary-600 transition-colors">
                                {{ v.reward_title }}
                            </p>
                            <p class="text-[11px] font-black text-amber-600 dark:text-amber-400 mt-0.5">
                                {{ v.reward_value }}
                            </p>
                        </div>

                        <div class="flex items-center justify-between text-[11px] text-slate-400 pt-1 border-t border-subtle">
                            <span class="font-mono font-bold">{{ v.voucher_code }}</span>
                            <span>Pencapaian: <strong>{{ v.achieved_percentage }}%</strong></span>
                        </div>
                    </div>
                </div>

                <div v-else class="text-center py-6 text-xs text-slate-400">
                    Belum ada riwayat voucher terdahulu. Terus tingkatkan pembiasaan habit harian Anda!
                </div>
            </div>

            <!-- ── SECTION 4: SYARAT & KETENTUAN PENUKARAN ───────────────────────── -->
            <div class="bg-card-subtle rounded-2xl border border-theme p-4 sm:p-5 space-y-2 text-xs text-slate-600 dark:text-slate-400">
                <h4 class="font-bold text-slate-800 dark:text-slate-200 flex items-center gap-1.5">
                    <svg class="w-4 h-4 shrink-0 text-primary-600 dark:text-primary-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z" />
                    </svg>
                    <span>Informasi &amp; Ketentuan Penukaran Voucher:</span>
                </h4>
                <div class="whitespace-pre-line leading-relaxed text-[11px]">
                    {{ schoolSettings.terms }}
                </div>
            </div>
            </div>

            <!-- ── MODAL RINCIAN VOUCHER (JIKA DIKLIK DARI RIWAYAT) ──────────────── -->
            <Modal :show="isModalOpen && !!selectedVoucherForModal" max-width="lg" @close="closeVoucherModal">
                <div v-if="selectedVoucherForModal" class="p-5 sm:p-6 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b border-subtle">
                        <h4 class="text-sm font-bold text-slate-800 dark:text-slate-100 flex items-center gap-2">
                            <IconVoucher class="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" aria-hidden="true" />
                            <span>Rincian Voucher</span>
                            <span class="text-xs px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300 border border-amber-200 dark:border-amber-800/60 font-bold">
                                {{ selectedVoucherForModal.period }}
                            </span>
                        </h4>
                        <button
                            type="button"
                            @click="closeVoucherModal"
                            aria-label="Tutup modal"
                            class="min-h-[44px] min-w-[44px] sm:min-h-0 sm:min-w-0 p-1.5 rounded-xl text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 flex items-center justify-center cursor-pointer transition-colors"
                        >
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <div class="space-y-3">
                        <div class="p-4 rounded-2xl bg-amber-500/10 border border-amber-500/30 text-center space-y-2">
                            <span class="text-[10px] font-bold uppercase text-slate-400">KODE VOUCHER</span>
                            <div class="flex justify-center">
                                <Barcode128 :value="selectedVoucherForModal.voucher_code" :height="38" />
                            </div>
                            <div class="font-mono text-lg font-black text-slate-800 dark:text-slate-100 tracking-wider">
                                {{ selectedVoucherForModal.voucher_code }}
                            </div>
                            <p class="text-xs font-bold text-amber-600 dark:text-amber-400 pt-1">
                                {{ selectedVoucherForModal.reward_value }}
                            </p>
                        </div>

                        <div class="space-y-2 text-xs">
                            <div class="flex justify-between gap-2 py-1 border-b border-subtle">
                                <span class="text-slate-500 dark:text-slate-400">Judul Penghargaan:</span>
                                <span class="font-bold text-slate-800 dark:text-slate-200 text-right">{{ selectedVoucherForModal.title }}</span>
                            </div>
                            <div class="flex items-center justify-between gap-2 py-1 border-b border-subtle">
                                <span class="text-slate-500 dark:text-slate-400">Status Penukaran:</span>
                                <span
                                    :class="[
                                        'inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border',
                                        getVoucherStatusBadge(selectedVoucherForModal).cls,
                                    ]"
                                >
                                    {{ getVoucherStatusBadge(selectedVoucherForModal).label }}
                                </span>
                            </div>
                            <div class="flex justify-between gap-2 py-1 border-b border-subtle">
                                <span class="text-slate-500 dark:text-slate-400">Tempat Penukaran:</span>
                                <span class="font-bold text-slate-800 dark:text-slate-200">Koperasi Sekolah</span>
                            </div>
                            <div class="flex justify-between gap-2 py-1 border-b border-subtle">
                                <span class="text-slate-500 dark:text-slate-400">Pencapaian Habit:</span>
                                <span class="font-bold text-slate-800 dark:text-slate-200">
                                    {{ selectedVoucherForModal.achieved_percentage }}% (Target: {{ selectedVoucherForModal.target_percentage }}%)
                                </span>
                            </div>
                            <div class="flex justify-between gap-2 py-1 border-b border-subtle">
                                <span class="text-slate-500 dark:text-slate-400">Masa Berlaku:</span>
                                <span class="font-bold text-slate-800 dark:text-slate-200">
                                    s/d {{ formatDate(selectedVoucherForModal.valid_until) }}
                                </span>
                            </div>
                            <div v-if="selectedVoucherForModal.is_redeemed && (selectedVoucherForModal.claimed_at || selectedVoucherForModal.redeemed_by_name)" class="flex justify-between gap-2 py-1 border-b border-subtle">
                                <span class="text-slate-500 dark:text-slate-400">Waktu Ditukarkan:</span>
                                <span class="font-bold text-slate-800 dark:text-slate-200 text-right">
                                    {{ selectedVoucherForModal.claimed_at || '-' }}
                                    <span v-if="selectedVoucherForModal.redeemed_by_name" class="font-normal text-slate-500 dark:text-slate-400">
                                        ({{ selectedVoucherForModal.redeemed_by_name }})
                                    </span>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-subtle">
                        <button
                            v-if="selectedVoucherForModal.is_redeemed && selectedVoucherForModal.is_rfid_converted && !selectedVoucherForModal.is_expired"
                            type="button"
                            :disabled="isTransferring"
                            @click="revertFromRfid(selectedVoucherForModal, true)"
                            class="px-4 py-2 min-h-[44px] sm:min-h-0 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 dark:bg-rose-950/40 dark:hover:bg-rose-900/50 dark:text-rose-300 border border-rose-200 dark:border-rose-800/60 text-xs font-bold cursor-pointer"
                        >
                            {{ isTransferring ? 'Memproses...' : 'Batalkan Transfer RFID' }}
                        </button>
                        <button
                            type="button"
                            @click="copyVoucherCode(selectedVoucherForModal.voucher_code)"
                            class="px-4 py-2 min-h-[44px] sm:min-h-0 rounded-xl bg-primary-600 hover:bg-primary-700 text-white text-xs font-bold cursor-pointer"
                        >
                            Salin Kode Voucher
                        </button>
                    </div>
                </div>
            </Modal>

        </PageContainer>

        <!-- ── VERSI CETAK RINGKAS 3 x 10 CM (Hanya tampil saat print) ──────── -->
        <div
            v-if="currentVoucher"
            class="print-voucher-ticket hidden print:flex items-stretch justify-between border border-slate-900 rounded-xl bg-white text-black overflow-hidden"
        >
            <div class="flex-1 flex flex-col justify-between p-2 pr-2.5 min-w-0">
                <div>
                    <div class="text-[7px] font-extrabold uppercase tracking-wider text-slate-700 leading-tight">
                        SAHABAT SDAM · KOPERASI SEKOLAH
                    </div>
                    <div class="text-[10px] font-black leading-tight truncate mt-0.5">
                        {{ currentVoucher.reward_value }}
                    </div>
                </div>
                <div class="text-[8px] leading-tight space-y-0.5">
                    <div class="truncate">
                        <span class="text-slate-600">Nama:</span>
                        <strong class="ml-0.5">{{ user.name }}</strong>
                    </div>
                    <div class="flex items-center justify-between gap-2 text-[7.5px] text-slate-700">
                        <span>Periode: {{ currentVoucher.period }}</span>
                        <span>s/d {{ formatDate(currentVoucher.valid_until) }}</span>
                    </div>
                </div>
            </div>
            <div class="w-[4.1cm] shrink-0 border-l border-dashed border-slate-500 flex flex-col items-center justify-center px-2 py-1.5 bg-white">
                <Barcode128 :value="currentVoucher.voucher_code" :height="32" />
                <div class="mt-1 font-mono text-[7.5px] font-bold tracking-wider text-black text-center break-all leading-none">
                    {{ currentVoucher.voucher_code }}
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
@media print {
    @page {
        size: auto;
        margin: 5mm;
    }

    :global(body *) {
        visibility: hidden !important;
    }

    .print-voucher-ticket,
    .print-voucher-ticket :deep(*) {
        visibility: visible !important;
    }

    .print-voucher-ticket {
        position: fixed !important;
        top: 0 !important;
        left: 0 !important;
        width: 10cm !important;
        height: 3cm !important;
        box-sizing: border-box !important;
        background: white !important;
        color: black !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
}
</style>
