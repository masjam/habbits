<script setup>
import { ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PosLayout from '@/Layouts/PosLayout.vue';
import StatCard from '@/Components/Dashboard/StatCard.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import { formatNumber, formatRupiah } from '@/utils/formatters';
import { useToast } from '@/Composables/useToast';

const props = defineProps({
    vouchers: { type: Object, required: true },
    filters: { type: Object, default: () => ({ period: 'all', status: 'all', search: '' }) },
    stats: { type: Object, default: () => ({ total: 0, active: 0, claimed: 0, expired: 0, active_value: 0 }) },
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

const statusBadge = (v) => {
    if (v.is_redeemed) return { label: 'Sudah Ditebus', cls: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300' };
    if (v.is_expired) return { label: 'Kedaluwarsa', cls: 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300' };
    return { label: 'Siap Ditukar', cls: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300' };
};
</script>

<template>
    <Head title="Voucher Habit Pegawai — Koperasi" />

    <PosLayout title="Voucher Habit Pegawai">
        <div class="flex-1 w-full overflow-y-auto bg-slate-50 dark:bg-slate-950">
            <div class="w-full py-5 px-4 sm:px-6 space-y-5">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">Voucher Habit Pegawai</h1>
                        <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                            Pantau voucher reward habit yang terbit, siap ditukarkan di kasir POS, atau dikonversi ke saldo RFID.
                        </p>
                    </div>
                    <Link
                        :href="route('koperasi.pos')"
                        class="inline-flex items-center justify-center px-4 py-2 rounded-xl bg-teal-600 hover:bg-teal-700 text-white text-xs font-bold transition-colors"
                    >
                        Buka Mesin Kasir POS
                    </Link>
                </div>

                <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <StatCard label="Total Voucher" :value="formatNumber(stats.total)" subtext="Sesuai filter aktif" tone="primary" />
                    <StatCard label="Siap Ditukar" :value="formatNumber(stats.active)" :subtext="`Nilai ${formatRupiah(stats.active_value)}`" tone="good" />
                    <StatCard label="Sudah Ditebus" :value="formatNumber(stats.claimed)" subtext="Sudah dipakai transaksi" tone="neutral" />
                    <StatCard label="Kedaluwarsa" :value="formatNumber(stats.expired)" subtext="Melewati batas berlaku" :tone="stats.expired > 0 ? 'warn' : 'good'" />
                </div>

                <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-4">
                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-3">
                        <div class="sm:col-span-6">
                            <input
                                v-model="searchQuery"
                                type="text"
                                placeholder="Cari nama pegawai, NIP, atau kode voucher..."
                                class="w-full px-3 py-2 text-xs rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-100"
                            />
                        </div>
                        <div class="sm:col-span-3">
                            <select
                                v-model="selectedPeriod"
                                class="w-full px-3 py-2 text-xs rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-100"
                            >
                                <option value="all">Semua Periode</option>
                                <option v-for="p in availablePeriods" :key="p.period" :value="p.period">{{ p.label }}</option>
                            </select>
                        </div>
                        <div class="sm:col-span-3">
                            <select
                                v-model="selectedStatus"
                                class="w-full px-3 py-2 text-xs rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 text-slate-800 dark:text-slate-100"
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
                    <div class="overflow-x-auto">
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
                                            class="px-2.5 py-1 rounded-lg font-mono font-bold bg-slate-100 dark:bg-slate-800 hover:bg-teal-50 dark:hover:bg-teal-950/40 text-slate-800 dark:text-slate-200 cursor-pointer"
                                            title="Klik untuk menyalin kode"
                                        >
                                            {{ copiedCode === v.voucher_code ? 'Tersalin ✓' : v.voucher_code }}
                                        </button>
                                    </td>
                                    <td class="px-5 py-3 font-medium text-slate-600 dark:text-slate-300">{{ v.period }}</td>
                                    <td class="px-5 py-3 font-bold text-slate-800 dark:text-slate-100 tabular-nums">{{ formatRupiah(v.nominal) }}</td>
                                    <td class="px-5 py-3 text-slate-600 dark:text-slate-300">{{ v.valid_until || '-' }}</td>
                                    <td class="px-5 py-3 text-center">
                                        <span class="px-2.5 py-1 rounded-full text-[11px] font-bold" :class="statusBadge(v).cls">
                                            {{ statusBadge(v).label }}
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
                    <div v-if="vouchers.links?.length" class="p-4 border-t border-slate-100 dark:border-slate-800">
                        <Pagination :links="vouchers.links" />
                    </div>
                </div>
            </div>
        </div>
    </PosLayout>
</template>
