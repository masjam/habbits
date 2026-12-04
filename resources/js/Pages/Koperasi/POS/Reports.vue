<script setup>
import { ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import PosLayout from '@/Layouts/PosLayout.vue'

const props = defineProps({
    activeTab: { type: String, default: 'profit_loss' },
    profitLoss: { type: Object, default: () => ({ rows: [], totals: {} }) },
    stockHistory: { type: Object, default: () => ({ summary: {}, logs: { data: [], links: [] } }) },
    memberReport: { type: Object, default: () => ({ summary_rows: [], detail_rows: [] }) },
    cashFlow: { type: Object, default: () => ({ expenses: [], closing: null }) },
    reconciliation: { type: Object, default: () => ({ total_wallet_balance: 0, total_ledger_logs: 0, difference: 0, is_balanced: true }) },
    depositDebt: { type: Object, default: () => ({ topups: [], active_bon_total: 0, paid_bon_in_range: 0 }) },
    categories: { type: Array, default: () => [] },
    productsList: { type: Array, default: () => [] },
    customerOptions: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
})

const tab = ref(props.activeTab || 'profit_loss')
const form = ref({
    year: props.filters.year || new Date().getFullYear(),
    month: props.filters.month || 'all',
    start_date: props.filters.start_date || '',
    end_date: props.filters.end_date || '',
    cash_date: props.filters.cash_date || new Date().toISOString().slice(0, 10),
    category: props.filters.category || 'all',
    product_id: props.filters.product_id || 'all',
    log_type: props.filters.log_type || 'all',
    customer_key: props.filters.customer_key || 'all',
})

const expenseForm = useForm({
    expense_date: props.filters.cash_date || new Date().toISOString().slice(0, 10),
    category: 'Operasional',
    description: '',
    amount: 0,
    payment_method: 'cash',
})

const closingForm = useForm({
    closing_date: props.filters.cash_date || new Date().toISOString().slice(0, 10),
    opening_balance: props.cashFlow?.opening_balance || 0,
    actual_cash: props.cashFlow?.closing?.actual_cash || props.cashFlow?.expected_cash || 0,
    notes: props.cashFlow?.closing?.notes || '',
})

const submitExpense = () => {
    expenseForm.expense_date = form.value.cash_date
    expenseForm.post(route('koperasi.reports.expenses.store'), {
        preserveScroll: true,
        onSuccess: () => {
            expenseForm.description = ''
            expenseForm.amount = 0
        },
    })
}

const submitClosing = () => {
    closingForm.closing_date = form.value.cash_date
    closingForm.post(route('koperasi.reports.close-cashier'), {
        preserveScroll: true,
    })
}

const applyFilters = (nextTab = tab.value) => {
    tab.value = nextTab
    router.get(route('koperasi.reports'), {
        tab: nextTab,
        ...form.value,
    }, { preserveState: true, preserveScroll: true })
}

const formatRupiah = (val) => new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
}).format(Number(val) || 0)

const exportUrl = () => {
    if (tab.value === 'profit_loss') {
        return route('koperasi.reports.export.profit-loss', { year: form.value.year, month: form.value.month })
    }
    if (tab.value === 'stock_history') {
        return route('koperasi.reports.export.stock-history', {
            start_date: form.value.start_date,
            end_date: form.value.end_date,
            category: form.value.category,
            product_id: form.value.product_id,
            log_type: form.value.log_type,
        })
    }
    if (tab.value === 'cash_flow') {
        return route('koperasi.reports.export.cash-flow', { cash_date: form.value.cash_date })
    }
    if (tab.value === 'deposit_debt') {
        return route('koperasi.reports.export.deposit-debt', {
            start_date: form.value.start_date,
            end_date: form.value.end_date,
        })
    }
    return route('koperasi.reports.export.member-transactions', {
        start_date: form.value.start_date,
        end_date: form.value.end_date,
        customer_key: form.value.customer_key,
    })
}

const months = [
    { val: 'all', label: 'Semua Bulan (Tahunan)' },
    { val: '01', label: 'Januari' }, { val: '02', label: 'Februari' }, { val: '03', label: 'Maret' },
    { val: '04', label: 'April' }, { val: '05', label: 'Mei' }, { val: '06', label: 'Juni' },
    { val: '07', label: 'Juli' }, { val: '08', label: 'Agustus' }, { val: '09', label: 'September' },
    { val: '10', label: 'Oktober' }, { val: '11', label: 'November' }, { val: '12', label: 'Desember' },
]
</script>

<template>
    <Head title="Laporan Koperasi — Koperasi Rabbani" />

    <PosLayout>
        <div class="flex-1 w-full overflow-y-auto bg-slate-50">
            <div class="w-full py-5 px-4 sm:px-6 space-y-5">
            <!-- Header -->
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 class="text-xl sm:text-2xl font-black text-slate-900">Pusat Laporan Koperasi Rabbani</h1>
                    <p class="text-xs text-slate-500">Laporan Laba/Rugi, Riwayat Perubahan Stok & Opname, serta Rekap Transaksi Member</p>
                </div>
                <a
                    :href="exportUrl()"
                    class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-md shadow-emerald-600/20"
                >
                    <span>Export Excel (.xlsx)</span>
                </a>
            </div>

            <!-- Tabs -->
            <div class="flex flex-wrap gap-2 bg-white p-1.5 rounded-2xl border border-slate-200 shadow-xs">
                <button
                    type="button"
                    @click="applyFilters('profit_loss')"
                    class="px-4 py-2 rounded-xl text-xs font-bold transition-all"
                    :class="tab === 'profit_loss' ? 'bg-emerald-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100'"
                >
                    Laba / Rugi Bulanan & Tahunan
                </button>
                <button
                    type="button"
                    @click="applyFilters('stock_history')"
                    class="px-4 py-2 rounded-xl text-xs font-bold transition-all"
                    :class="tab === 'stock_history' ? 'bg-emerald-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100'"
                >
                    Perubahan Stok & Opname
                </button>
                <button
                    type="button"
                    @click="applyFilters('member_transactions')"
                    class="px-4 py-2 rounded-xl text-xs font-bold transition-all"
                    :class="tab === 'member_transactions' ? 'bg-emerald-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100'"
                >
                    Transaksi per Member / Pegawai
                </button>
                <button
                    type="button"
                    @click="applyFilters('cash_flow')"
                    class="px-4 py-2 rounded-xl text-xs font-bold transition-all"
                    :class="tab === 'cash_flow' ? 'bg-emerald-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100'"
                >
                    Arus Kas &amp; Tutup Kasir
                </button>
                <button
                    type="button"
                    @click="applyFilters('deposit_debt')"
                    class="px-4 py-2 rounded-xl text-xs font-bold transition-all"
                    :class="tab === 'deposit_debt' ? 'bg-emerald-600 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100'"
                >
                    Deposit &amp; Piutang
                </button>
            </div>

            <!-- ══ TAB 1: LABA / RUGI ══ -->
            <template v-if="tab === 'profit_loss'">
                <form @submit.prevent="applyFilters('profit_loss')" class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs flex flex-wrap gap-3 items-end text-xs">
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Tahun</label>
                        <input v-model.number="form.year" type="number" min="2024" max="2035" class="w-28 px-3 py-2 rounded-xl border border-slate-200 font-bold" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Periode Bulan</label>
                        <select v-model="form.month" class="px-3 py-2 rounded-xl border border-slate-200 font-semibold">
                            <option v-for="m in months" :key="m.val" :value="m.val">{{ m.label }}</option>
                        </select>
                    </div>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold">Terapkan</button>
                </form>

                <div class="grid grid-cols-1 sm:grid-cols-5 gap-4">
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">Omzet Bersih</p>
                        <p class="text-xl font-black text-slate-900 mt-1">{{ formatRupiah(profitLoss.totals.net_sales) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">HPP / Modal Barang</p>
                        <p class="text-xl font-black text-slate-700 mt-1">{{ formatRupiah(profitLoss.totals.cogs) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">Laba Kotor</p>
                        <p class="text-xl font-black text-emerald-600 mt-1">{{ formatRupiah(profitLoss.totals.gross_profit) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">Laba Bersih Operasional</p>
                        <p class="text-xl font-black mt-1" :class="profitLoss.totals.net_profit >= 0 ? 'text-teal-600' : 'text-rose-600'">
                            {{ formatRupiah(profitLoss.totals.net_profit) }}
                        </p>
                    </div>
                    <div class="bg-emerald-50/70 rounded-2xl p-4 border border-emerald-200 shadow-xs">
                        <p class="text-xs font-semibold text-emerald-800">Jumlah Donasi (Sisa Voucher)</p>
                        <p class="text-xl font-black text-emerald-700 mt-1">{{ formatRupiah(profitLoss.totals.donation_income || 0) }}</p>
                    </div>
                </div>

                <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs text-slate-600">
                            <thead class="bg-slate-50 text-slate-500 uppercase font-bold text-[10px] border-b border-slate-200">
                                <tr>
                                    <th class="px-4 py-3">Bulan</th>
                                    <th class="px-4 py-3 text-right">TRX</th>
                                    <th class="px-4 py-3 text-right">Omzet Kotor</th>
                                    <th class="px-4 py-3 text-right">Potongan</th>
                                    <th class="px-4 py-3 text-right">HPP / Modal</th>
                                    <th class="px-4 py-3 text-right">Laba Kotor</th>
                                    <th class="px-4 py-3 text-right">Selisih Opname</th>
                                    <th class="px-4 py-3 text-right">Beban Ops</th>
                                    <th class="px-4 py-3 text-right">Beban Reward</th>
                                    <th class="px-4 py-3 text-right">Jumlah Donasi</th>
                                    <th class="px-4 py-3 text-right">Laba Bersih</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="r in profitLoss.rows" :key="r.month" class="hover:bg-slate-50/70">
                                    <td class="px-4 py-3 font-bold text-slate-900">{{ r.label }}</td>
                                    <td class="px-4 py-3 text-right font-mono">{{ r.trx_count }}</td>
                                    <td class="px-4 py-3 text-right">{{ formatRupiah(r.gross_sales) }}</td>
                                    <td class="px-4 py-3 text-right text-amber-600">{{ formatRupiah(r.voucher_discount) }}</td>
                                    <td class="px-4 py-3 text-right">{{ formatRupiah(r.cogs) }}</td>
                                    <td class="px-4 py-3 text-right font-bold text-emerald-600">{{ formatRupiah(r.gross_profit) }}</td>
                                    <td class="px-4 py-3 text-right" :class="r.opname_impact < 0 ? 'text-rose-600' : 'text-slate-600'">
                                        {{ formatRupiah(r.opname_impact) }}
                                    </td>
                                    <td class="px-4 py-3 text-right text-rose-600">{{ formatRupiah(r.operating_expenses) }}</td>
                                    <td class="px-4 py-3 text-right text-amber-700">{{ formatRupiah(r.reward_expense) }}</td>
                                    <td class="px-4 py-3 text-right font-semibold text-emerald-700">{{ formatRupiah(r.donation_income || 0) }}</td>
                                    <td class="px-4 py-3 text-right font-black" :class="r.net_profit >= 0 ? 'text-teal-700' : 'text-rose-600'">
                                        {{ formatRupiah(r.net_profit) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </template>

            <!-- ══ TAB 2: PERUBAHAN STOK & OPNAME ══ -->
            <template v-else-if="tab === 'stock_history'">
                <form @submit.prevent="applyFilters('stock_history')" class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs grid grid-cols-1 sm:grid-cols-6 gap-3 items-end text-xs">
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Dari Tanggal</label>
                        <input v-model="form.start_date" type="date" class="w-full px-3 py-2 rounded-xl border border-slate-200" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Sampai Tanggal</label>
                        <input v-model="form.end_date" type="date" class="w-full px-3 py-2 rounded-xl border border-slate-200" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Kategori</label>
                        <select v-model="form.category" class="w-full px-3 py-2 rounded-xl border border-slate-200">
                            <option value="all">Semua Kategori</option>
                            <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Barang</label>
                        <select v-model="form.product_id" class="w-full px-3 py-2 rounded-xl border border-slate-200">
                            <option value="all">Semua Barang</option>
                            <option v-for="p in productsList" :key="p.id" :value="String(p.id)">{{ p.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Jenis Mutasi</label>
                        <select v-model="form.log_type" class="w-full px-3 py-2 rounded-xl border border-slate-200">
                            <option value="all">Semua Jenis</option>
                            <option value="opname">Stok Opname</option>
                            <option value="restock">Restock / Kulakan</option>
                            <option value="damage">Rusak / Hilang</option>
                            <option value="expired">Kedaluwarsa</option>
                            <option value="correction">Koreksi</option>
                        </select>
                    </div>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold">Filter</button>
                </form>

                <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">Total Catatan Mutasi</p>
                        <p class="text-xl font-black text-slate-900 mt-1">{{ stockHistory.summary.total_logs }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">Penambahan Stok (+)</p>
                        <p class="text-xl font-black text-emerald-600 mt-1">+{{ stockHistory.summary.total_plus }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">Pengurangan Stok (-)</p>
                        <p class="text-xl font-black text-rose-600 mt-1">{{ stockHistory.summary.total_minus }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs font-semibold text-slate-500">Dampak Nilai Modal</p>
                        <p class="text-xl font-black mt-1" :class="stockHistory.summary.net_value_impact >= 0 ? 'text-emerald-600' : 'text-rose-600'">
                            {{ formatRupiah(stockHistory.summary.net_value_impact) }}
                        </p>
                    </div>
                </div>

                <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs text-slate-600">
                            <thead class="bg-slate-50 text-slate-500 uppercase font-bold text-[10px] border-b border-slate-200">
                                <tr>
                                    <th class="px-4 py-3">Waktu</th>
                                    <th class="px-4 py-3">Barang / Kategori</th>
                                    <th class="px-4 py-3">Jenis</th>
                                    <th class="px-4 py-3 text-right">Awal</th>
                                    <th class="px-4 py-3 text-right">Selisih</th>
                                    <th class="px-4 py-3 text-right">Akhir</th>
                                    <th class="px-4 py-3 text-right">Nilai Selisih</th>
                                    <th class="px-4 py-3">Petugas / Catatan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="l in stockHistory.logs.data" :key="l.id" class="hover:bg-slate-50/70">
                                    <td class="px-4 py-3 whitespace-nowrap">{{ l.created_at }}</td>
                                    <td class="px-4 py-3">
                                        <div class="font-bold text-slate-900">{{ l.product_name }}</div>
                                        <div class="text-[11px] text-slate-400">{{ l.category }}</div>
                                    </td>
                                    <td class="px-4 py-3 uppercase font-bold text-[11px]">{{ l.type }}</td>
                                    <td class="px-4 py-3 text-right font-mono">{{ l.stock_before }}</td>
                                    <td class="px-4 py-3 text-right font-mono font-bold" :class="l.difference >= 0 ? 'text-emerald-600' : 'text-rose-600'">
                                        {{ l.difference > 0 ? '+' + l.difference : l.difference }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono font-bold text-slate-900">{{ l.stock_after }}</td>
                                    <td class="px-4 py-3 text-right font-bold" :class="l.value_impact >= 0 ? 'text-emerald-600' : 'text-rose-600'">
                                        {{ formatRupiah(l.value_impact) }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-semibold text-slate-800">{{ l.staff_name }}</div>
                                        <div class="text-[11px] text-slate-400">{{ l.notes || '-' }}</div>
                                    </td>
                                </tr>
                                <tr v-if="stockHistory.logs.data.length === 0">
                                    <td colspan="8" class="px-4 py-8 text-center text-slate-400">Belum ada catatan perubahan stok pada filter ini.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div v-if="stockHistory.logs.links && stockHistory.logs.links.length > 3" class="px-4 py-3 border-t border-slate-100 flex justify-center gap-1">
                        <template v-for="(link, i) in stockHistory.logs.links" :key="i">
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                class="px-3 py-1 rounded text-xs font-bold"
                                :class="link.active ? 'bg-emerald-600 text-white' : 'bg-slate-100 hover:bg-slate-200 text-slate-700'"
                                v-html="link.label"
                            />
                            <span v-else class="px-3 py-1 rounded text-xs text-slate-400" v-html="link.label"></span>
                        </template>
                    </div>
                </div>
            </template>

            <!-- ══ TAB 3: TRANSAKSI PER MEMBER / PEGAWAI ══ -->
            <template v-else-if="tab === 'member_transactions'">
                <form @submit.prevent="applyFilters('member_transactions')" class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs grid grid-cols-1 sm:grid-cols-4 gap-3 items-end text-xs">
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Dari Tanggal</label>
                        <input v-model="form.start_date" type="date" class="w-full px-3 py-2 rounded-xl border border-slate-200" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Sampai Tanggal</label>
                        <input v-model="form.end_date" type="date" class="w-full px-3 py-2 rounded-xl border border-slate-200" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Pegawai / Member</label>
                        <select v-model="form.customer_key" class="w-full px-3 py-2 rounded-xl border border-slate-200">
                            <option value="all">Semua Pelanggan (Rekap)</option>
                            <option v-for="opt in customerOptions" :key="opt.key" :value="opt.key">{{ opt.label }}</option>
                        </select>
                    </div>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold">Tampilkan</button>
                </form>

                <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs text-slate-600">
                            <thead class="bg-slate-50 text-slate-500 uppercase font-bold text-[10px] border-b border-slate-200">
                                <tr>
                                    <th class="px-4 py-3">Pelanggan</th>
                                    <th class="px-4 py-3">Kategori</th>
                                    <th class="px-4 py-3 text-right">TRX</th>
                                    <th class="px-4 py-3 text-right">Total Belanja</th>
                                    <th class="px-4 py-3 text-right">Voucher</th>
                                    <th class="px-4 py-3 text-right">RFID</th>
                                    <th class="px-4 py-3 text-right">Tunai</th>
                                    <th class="px-4 py-3 text-right">Sisa BON</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="r in memberReport.summary_rows" :key="r.key" class="hover:bg-slate-50/70">
                                    <td class="px-4 py-3">
                                        <div class="font-bold text-slate-900">{{ r.customer_name }}</div>
                                        <div class="font-mono text-[11px] text-slate-400">{{ r.customer_code }}</div>
                                    </td>
                                    <td class="px-4 py-3">{{ r.customer_group }}</td>
                                    <td class="px-4 py-3 text-right font-mono font-bold">{{ r.trx_count }}</td>
                                    <td class="px-4 py-3 text-right font-black text-slate-900">{{ formatRupiah(r.total_spent) }}</td>
                                    <td class="px-4 py-3 text-right text-emerald-600">{{ formatRupiah(r.total_voucher) }}</td>
                                    <td class="px-4 py-3 text-right">{{ formatRupiah(r.total_rfid) }}</td>
                                    <td class="px-4 py-3 text-right">{{ formatRupiah(r.total_cash) }}</td>
                                    <td class="px-4 py-3 text-right font-bold" :class="r.unpaid_bon > 0 ? 'text-amber-600' : 'text-slate-400'">
                                        {{ formatRupiah(r.unpaid_bon) }}
                                    </td>
                                </tr>
                                <tr v-if="memberReport.summary_rows.length === 0">
                                    <td colspan="8" class="px-4 py-8 text-center text-slate-400">Tidak ada transaksi pada periode ini.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Rincian Transaksi jika 1 pelanggan dipilih -->
                <div v-if="memberReport.detail_rows.length > 0" class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                    <div class="px-4 py-3 bg-slate-50 border-b border-slate-200 text-xs font-black text-slate-700">
                        Rincian Nota Transaksi Pelanggan Terpilih
                    </div>
                    <div class="divide-y divide-slate-100 text-xs">
                        <div v-for="d in memberReport.detail_rows" :key="d.id" class="p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                            <div>
                                <div class="font-mono font-bold text-slate-900">{{ d.transaction_code }} <span class="text-slate-400 font-normal">• {{ d.created_at }}</span></div>
                                <div class="text-[11px] text-slate-500 mt-0.5">
                                    {{ d.items.map(it => `${it.name} x${it.qty}`).join(', ') || '-' }}
                                </div>
                            </div>
                            <div class="text-right">
                                <div class="font-black text-slate-900">{{ formatRupiah(d.total_amount) }}</div>
                                <div class="text-[10px] uppercase font-bold text-slate-500">{{ d.payment_method }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- ══ TAB 4: ARUS KAS & TUTUP KASIR ══ -->
            <template v-else-if="tab === 'cash_flow'">
                <form @submit.prevent="applyFilters('cash_flow')" class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs flex flex-wrap gap-3 items-end text-xs">
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Tanggal Arus Kas</label>
                        <input v-model="form.cash_date" type="date" class="px-3 py-2 rounded-xl border border-slate-200" />
                    </div>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-slate-900 text-white font-bold">Tampilkan</button>
                </form>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Penjualan Tunai (Net)</p>
                        <p class="text-xl font-black text-emerald-600 mt-1">{{ formatRupiah(cashFlow.cash_sales) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Top Up + Pelunasan BON Tunai</p>
                        <p class="text-xl font-black text-sky-700 mt-1">{{ formatRupiah((cashFlow.cash_topups || 0) + (cashFlow.cash_bon_payments || 0)) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Kas Seharusnya di Laci</p>
                        <p class="text-xl font-black text-slate-900 mt-1">{{ formatRupiah(cashFlow.expected_cash) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Arus Kas Bank / QRIS / Transfer</p>
                        <p class="text-xl font-black text-indigo-700 mt-1">{{ formatRupiah(cashFlow.net_bank_flow) }}</p>
                    </div>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                    <!-- Form Catat Pengeluaran -->
                    <form @submit.prevent="submitExpense" class="bg-white rounded-2xl p-5 border border-slate-200 shadow-xs space-y-3 text-xs">
                        <h3 class="text-sm font-black text-slate-900">Catat Pengeluaran Operasional</h3>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block font-bold text-slate-600 mb-1">Kategori</label>
                                <input v-model="expenseForm.category" type="text" required class="w-full px-3 py-2 rounded-xl border border-slate-200" />
                            </div>
                            <div>
                                <label class="block font-bold text-slate-600 mb-1">Sumber Dana</label>
                                <select v-model="expenseForm.payment_method" class="w-full px-3 py-2 rounded-xl border border-slate-200">
                                    <option value="cash">Kas Laci (Tunai)</option>
                                    <option value="transfer">Bank / Transfer</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="block font-bold text-slate-600 mb-1">Keterangan</label>
                            <input v-model="expenseForm.description" type="text" required placeholder="Beli kantong plastik / biaya antar..." class="w-full px-3 py-2 rounded-xl border border-slate-200" />
                        </div>
                        <div class="flex items-end gap-3">
                            <div class="flex-1">
                                <label class="block font-bold text-slate-600 mb-1">Nominal (Rp)</label>
                                <input v-model.number="expenseForm.amount" type="number" min="1" required class="w-full px-3 py-2 rounded-xl border border-slate-200 font-mono" />
                            </div>
                            <button type="submit" :disabled="expenseForm.processing" class="px-4 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold">
                                Simpan Pengeluaran
                            </button>
                        </div>
                    </form>

                    <!-- Form Tutup Kasir -->
                    <form @submit.prevent="submitClosing" class="bg-white rounded-2xl p-5 border border-slate-200 shadow-xs space-y-3 text-xs">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-black text-slate-900">Tutup Kasir Harian</h3>
                            <span v-if="cashFlow.closing" class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                Ditutup {{ cashFlow.closing.closed_at }}
                            </span>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block font-bold text-slate-600 mb-1">Saldo Awal Laci (Rp)</label>
                                <input v-model.number="closingForm.opening_balance" type="number" min="0" required class="w-full px-3 py-2 rounded-xl border border-slate-200 font-mono" />
                            </div>
                            <div>
                                <label class="block font-bold text-slate-600 mb-1">Kas Fisik Dihitung (Rp)</label>
                                <input v-model.number="closingForm.actual_cash" type="number" min="0" required class="w-full px-3 py-2 rounded-xl border border-slate-200 font-mono" />
                            </div>
                        </div>
                        <div>
                            <label class="block font-bold text-slate-600 mb-1">Catatan Tutup Kasir</label>
                            <input v-model="closingForm.notes" type="text" placeholder="Catatan serah terima / selisih..." class="w-full px-3 py-2 rounded-xl border border-slate-200" />
                        </div>
                        <div class="flex items-center justify-between pt-1">
                            <span class="text-slate-600">
                                Selisih: <strong :class="cashFlow.closing?.difference < 0 ? 'text-rose-600' : 'text-emerald-700'">{{ formatRupiah(cashFlow.closing?.difference ?? 0) }}</strong>
                            </span>
                            <button type="submit" :disabled="closingForm.processing" class="px-4 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold">
                                Simpan Tutup Kasir
                            </button>
                        </div>
                    </form>
                </div>
            </template>

            <!-- ══ TAB 5: DEPOSIT & PIUTANG + REKONSILIASI ══ -->
            <template v-else-if="tab === 'deposit_debt'">
                <form @submit.prevent="applyFilters('deposit_debt')" class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs flex flex-wrap gap-3 items-end text-xs">
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Dari Tanggal</label>
                        <input v-model="form.start_date" type="date" class="px-3 py-2 rounded-xl border border-slate-200" />
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Sampai Tanggal</label>
                        <input v-model="form.end_date" type="date" class="px-3 py-2 rounded-xl border border-slate-200" />
                    </div>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-slate-900 text-white font-bold">Terapkan</button>
                </form>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Total Saldo Dompet (User + Member)</p>
                        <p class="text-xl font-black text-slate-900 mt-1">{{ formatRupiah(reconciliation.total_wallet_balance) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Total Mutasi Ledger (Balance Logs)</p>
                        <p class="text-xl font-black text-sky-700 mt-1">{{ formatRupiah(reconciliation.total_ledger_logs) }}</p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Selisih Rekonsiliasi Saldo</p>
                        <p class="text-xl font-black mt-1" :class="reconciliation.is_balanced ? 'text-emerald-600' : 'text-rose-600'">
                            {{ formatRupiah(reconciliation.difference) }}
                        </p>
                    </div>
                    <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-xs">
                        <p class="text-xs text-slate-500 font-semibold">Total Piutang BON Aktif</p>
                        <p class="text-xl font-black text-amber-600 mt-1">{{ formatRupiah(depositDebt.active_bon_total) }}</p>
                    </div>
                </div>

                <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse text-xs">
                            <thead>
                                <tr class="bg-slate-50 border-b border-slate-200 text-slate-600 font-bold">
                                    <th class="px-4 py-3">Referensi</th>
                                    <th class="px-4 py-3">Pelanggan</th>
                                    <th class="px-4 py-3">Metode</th>
                                    <th class="px-4 py-3 text-right">Nominal Top Up</th>
                                    <th class="px-4 py-3">Waktu</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="t in depositDebt.topups" :key="t.id" class="hover:bg-slate-50/70">
                                    <td class="px-4 py-2.5 font-mono font-bold text-slate-900">{{ t.reference_id }}</td>
                                    <td class="px-4 py-2.5">{{ t.customer_name }} <span class="text-slate-400">({{ t.customer_code }})</span></td>
                                    <td class="px-4 py-2.5 uppercase font-semibold">{{ t.payment_method }}</td>
                                    <td class="px-4 py-2.5 text-right font-bold text-sky-700">{{ formatRupiah(t.amount) }}</td>
                                    <td class="px-4 py-2.5 text-slate-500">{{ t.created_at }}</td>
                                </tr>
                                <tr v-if="!depositDebt.topups?.length">
                                    <td colspan="5" class="px-4 py-8 text-center text-slate-400">Belum ada data top up pada rentang tanggal ini.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </template>
            </div>
        </div>
    </PosLayout>
</template>
