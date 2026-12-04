<script setup>
import { ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PosLayout from '@/Layouts/PosLayout.vue';
import PageContainer from '@/Components/UI/PageContainer.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import StatCard from '@/Components/Dashboard/StatCard.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import { formatNumber, formatRupiah, getVoucherStatusBadge } from '@/utils/formatters';
import { useToast } from '@/Composables/useToast';

const props = defineProps({
    vouchers: { type: Object, required: true },
    filters: { type: Object, default: () => ({ period: 'all', status: 'all', search: '' }) },
    stats: { type: Object, default: () => ({ total: 0, active: 0, claimed: 0, converted: 0, spent: 0, expired: 0, active_value: 0, converted_value: 0, spent_value: 0, donation_value: 0, school_receivable: 0 }) },
    periodSummary: { type: Array, default: () => [] },
    availablePeriods: { type: Array, default: () => [] },
});

const toast = useToast();
const searchQuery = ref(props.filters?.search || '');
const selectedPeriod = ref(props.filters?.period || 'all');
const selectedStatus = ref(props.filters?.status || 'all');
const copiedCode = ref(null);

const applyFilters = (replace = false) => {
    router.get(route('koperasi.vouchers'), {
        period: selectedPeriod.value !== 'all' ? selectedPeriod.value : undefined,
        status: selectedStatus.value !== 'all' ? selectedStatus.value : undefined,
        search: searchQuery.value || undefined,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace,
    });
};

let searchTimer = null;
watch(searchQuery, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => applyFilters(true), 350);
});

watch([selectedPeriod, selectedStatus], () => {
    applyFilters();
});

const copyCode = async (code) => {
    if (!code || typeof navigator === 'undefined' || !navigator.clipboard) return;
    try {
        await navigator.clipboard.writeText(code);
        copiedCode.value = code;
        toast.success(`Kode ${code} disalin.`);
        setTimeout(() => { copiedCode.value = null; }, 2000);
    } catch {}
};
</script>

<template>
    <Head title="Voucher Habit Pegawai — Koperasi" />

    <PosLayout title="Voucher Habit Pegawai">
        <div class="flex-1 w-full overflow-y-auto bg-slate-50 dark:bg-slate-950 px-4 sm:px-6 pt-5">
            <PageContainer size="xl">
                <PageHeader
                    title="Voucher Habit Pegawai"
                    subtitle="Pantau voucher reward habit yang terbit, siap ditukarkan di kasir POS, atau dikonversi ke saldo RFID."
                >
                    <template #actions>
                        <Link
                            :href="route('koperasi.pos')"
                            class="inline-flex items-center justify-center px-4 py-2 min-h-[44px] sm:min-h-0 rounded-xl bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold transition-colors"
                        >
                            Buka Mesin Kasir POS
                        </Link>
                    </template>
                </PageHeader>

                <div class="grid grid-cols-2 lg:grid-cols-5 gap-3">
                    <StatCard label="Total Terbit" :value="formatNumber(stats.total)" subtext="Sesuai filter periode" tone="primary" />
                    <StatCard label="Siap Ditukar" :value="formatNumber(stats.active)" :subtext="`Nilai ${formatRupiah(stats.active_value)}`" tone="good" />
                    <StatCard label="Konversi RFID" :value="formatNumber(stats.converted)" :subtext="`Deposit non-tunai ${formatRupiah(stats.converted_value || 0)}`" tone="neutral" />
                    <StatCard label="Dipakai Belanja" :value="formatNumber(stats.spent)" :subtext="`Terpakai ${formatRupiah(stats.spent_value || 0)}`" tone="neutral" />
                    <StatCard label="Tagihan Bendahara Sekolah" :value="formatRupiah(stats.school_receivable || 0)" :subtext="`Termasuk Donasi Sisa ${formatRupiah(stats.donation_value || 0)}`" tone="warn" />
                </div>

                <div v-if="periodSummary.length > 0" class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <div class="lg:col-span-2 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 overflow-hidden">
                        <div class="px-5 py-3 border-b border-slate-100 dark:border-slate-800 text-xs font-bold text-slate-700 dark:text-slate-200">
                            Tagihan ke Bendahara Sekolah per Periode
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50/70 dark:bg-slate-800/40 border-b border-slate-200 dark:border-slate-800 text-slate-500 font-bold">
                                        <th class="px-4 py-2.5">Periode</th>
                                        <th class="px-4 py-2.5 text-right">Terbit</th>
                                        <th class="px-4 py-2.5 text-right">Konversi Saldo</th>
                                        <th class="px-4 py-2.5 text-right">Dipakai Belanja</th>
                                        <th class="px-4 py-2.5 text-right">Sisa → Donasi</th>
                                        <th class="px-4 py-2.5 text-right">Total Tagihan Sekolah</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <tr v-for="row in periodSummary" :key="row.period">
                                        <td class="px-4 py-2 font-mono font-bold text-slate-800 dark:text-slate-100">{{ row.period }}</td>
                                        <td class="px-4 py-2 text-right">{{ row.total }}</td>
                                        <td class="px-4 py-2 text-right">{{ formatRupiah(row.converted_value || 0) }}</td>
                                        <td class="px-4 py-2 text-right">{{ formatRupiah(row.spent_value || 0) }}</td>
                                        <td class="px-4 py-2 text-right text-emerald-600 font-semibold">{{ formatRupiah(row.donation_value || 0) }}</td>
                                        <td class="px-4 py-2 text-right font-bold text-amber-700 dark:text-amber-400">{{ formatRupiah(row.school_receivable) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 overflow-hidden">
                        <div class="px-5 py-3 border-b border-slate-100 dark:border-slate-800 text-xs font-bold text-emerald-700 dark:text-emerald-400">
                            Jumlah Donasi (Sisa & Kedaluwarsa Voucher)
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse text-xs">
                                <thead>
                                    <tr class="bg-slate-50/70 dark:bg-slate-800/40 border-b border-slate-200 dark:border-slate-800 text-slate-500 font-bold">
                                        <th class="px-4 py-2.5">Periode</th>
                                        <th class="px-4 py-2.5 text-right">Kedaluwarsa</th>
                                        <th class="px-4 py-2.5 text-right">Jumlah Donasi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <tr v-for="row in periodSummary" :key="`don-${row.period}`">
                                        <td class="px-4 py-2 font-mono font-bold text-slate-800 dark:text-slate-100">{{ row.period }}</td>
                                        <td class="px-4 py-2 text-right text-rose-600">{{ row.expired }}</td>
                                        <td class="px-4 py-2 text-right font-bold text-emerald-600">{{ formatRupiah(row.donation_value || 0) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-4">
                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-3">
                        <div class="sm:col-span-6">
                            <input
                                v-model="searchQuery"
                                type="text"
                                placeholder="Cari nama pegawai, NIP, atau kode voucher..."
                                class="w-full px-3 py-2 min-h-[44px] sm:min-h-0 text-xs rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-100"
                            />
                        </div>
                        <div class="sm:col-span-3">
                            <select
                                v-model="selectedPeriod"
                                class="w-full px-3 py-2 min-h-[44px] sm:min-h-0 text-xs rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-100"
                            >
                                <option value="all">Semua Periode</option>
                                <option v-for="p in availablePeriods" :key="p.period" :value="p.period">{{ p.label }}</option>
                            </select>
                        </div>
                        <div class="sm:col-span-3">
                            <select
                                v-model="selectedStatus"
                                class="w-full px-3 py-2 min-h-[44px] sm:min-h-0 text-xs rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-100"
                            >
                                <option value="all">Semua Status</option>
                                <option value="active">Siap Ditukar</option>
                                <option value="claimed">Sudah Ditebus</option>
                                <option value="expired">Kedaluwarsa</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 overflow-hidden">
                    <div class="hidden md:block overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-800/40 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                    <th class="px-5 py-3">Pegawai</th>
                                    <th class="px-5 py-3">Kode Voucher</th>
                                    <th class="px-5 py-3">Periode</th>
                                    <th class="px-5 py-3">Nominal</th>
                                    <th class="px-5 py-3">Berlaku s/d</th>
                                    <th class="px-5 py-3 text-center">Status</th>
                                    <th class="px-5 py-3 text-right">Info Penebusan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-xs">
                                <tr v-if="!vouchers.data?.length">
                                    <td colspan="7" class="px-5 py-10 text-center text-slate-400">
                                        Belum ada data voucher yang sesuai filter.
                                    </td>
                                </tr>
                                <tr
                                    v-for="v in vouchers.data"
                                    :key="v.id"
                                    class="hover:bg-slate-50/60 dark:hover:bg-slate-800/30 transition-colors"
                                >
                                    <td class="px-5 py-3">
                                        <div class="font-bold text-slate-800 dark:text-slate-100">{{ v.user_name }}</div>
                                        <div class="text-[11px] text-slate-400">{{ v.user_divisi }} · {{ v.user_nip }}</div>
                                    </td>
                                    <td class="px-5 py-3">
                                        <button
                                            type="button"
                                            @click="copyCode(v.voucher_code)"
                                            class="px-2.5 py-1 min-h-[44px] sm:min-h-0 rounded-xl font-mono font-bold bg-slate-100 dark:bg-slate-800 hover:bg-teal-50 dark:hover:bg-teal-950/40 text-slate-800 dark:text-slate-200 cursor-pointer"
                                            title="Klik untuk menyalin kode"
                                        >
                                            {{ copiedCode === v.voucher_code ? 'Disalin' : v.voucher_code }}
                                        </button>
                                    </td>
                                    <td class="px-5 py-3 font-medium text-slate-600 dark:text-slate-300">{{ v.period }}</td>
                                    <td class="px-5 py-3 font-bold text-slate-800 dark:text-slate-100 tabular-nums">{{ formatRupiah(v.nominal) }}</td>
                                    <td class="px-5 py-3 text-slate-600 dark:text-slate-300">{{ v.valid_until || '-' }}</td>
                                    <td class="px-5 py-3 text-center">
                                        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-bold border" :class="getVoucherStatusBadge(v).cls">
                                            {{ getVoucherStatusBadge(v).label }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-3 text-right text-[11px] text-slate-500 dark:text-slate-400">
                                        <template v-if="v.is_redeemed">
                                            <div>{{ v.claimed_at || '-' }}</div>
                                            <div v-if="v.transaction_code" class="font-mono text-teal-600 dark:text-teal-400">{{ v.transaction_code }}</div>
                                        </template>
                                        <span v-else>-</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Mobile Cards -->
                    <div class="md:hidden divide-y divide-slate-100 dark:divide-slate-800">
                        <div v-if="!vouchers.data?.length" class="p-6 text-center text-xs text-slate-500 dark:text-slate-400">
                            Belum ada data voucher yang sesuai filter.
                        </div>
                        <div v-for="v in vouchers.data" :key="`mv-${v.id}`" class="p-4 space-y-2.5">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="font-bold text-sm text-slate-900 dark:text-slate-100 truncate">{{ v.user_name }}</div>
                                    <div class="text-xs text-slate-500 dark:text-slate-400">{{ v.user_divisi }} · {{ v.user_nip }}</div>
                                </div>
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border shrink-0" :class="getVoucherStatusBadge(v).cls">
                                    {{ getVoucherStatusBadge(v).label }}
                                </span>
                            </div>
                            <div class="flex items-center justify-between gap-2 text-xs bg-slate-50 dark:bg-slate-800/60 p-2.5 rounded-xl">
                                <button
                                    type="button"
                                    @click="copyCode(v.voucher_code)"
                                    class="px-2.5 py-1 min-h-[44px] sm:min-h-0 rounded-xl font-mono font-bold bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-200 truncate cursor-pointer"
                                    title="Klik untuk menyalin kode"
                                >
                                    {{ copiedCode === v.voucher_code ? 'Disalin' : v.voucher_code }}
                                </button>
                                <span class="font-bold text-emerald-700 dark:text-emerald-400 tabular-nums shrink-0">{{ formatRupiah(v.nominal) }}</span>
                            </div>
                            <div class="flex items-center justify-between gap-2 text-[11px] text-slate-500 dark:text-slate-400">
                                <span>Periode: <strong class="text-slate-700 dark:text-slate-300">{{ v.period }}</strong></span>
                                <span>Berlaku s/d {{ v.valid_until || '-' }}</span>
                            </div>
                            <div v-if="v.is_redeemed" class="flex items-center justify-between gap-2 text-[11px] text-slate-500 dark:text-slate-400 pt-1 border-t border-slate-100 dark:border-slate-800">
                                <span>{{ v.claimed_at || '-' }}</span>
                                <span v-if="v.transaction_code" class="font-mono font-semibold text-teal-600 dark:text-teal-400">{{ v.transaction_code }}</span>
                            </div>
                        </div>
                    </div>

                    <div v-if="vouchers.links?.length" class="p-4 border-t border-slate-100 dark:border-slate-800">
                        <Pagination :links="vouchers.links" />
                    </div>
                </div>
            </PageContainer>
        </div>
    </PosLayout>
</template>
