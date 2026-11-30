<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageContainer from '@/Components/UI/PageContainer.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import StatCard from '@/Components/Dashboard/StatCard.vue';
import Badge from '@/Components/UI/Badge.vue';
import Modal from '@/Components/UI/Modal.vue';
import { useToast } from '@/Composables/useToast';

const props = defineProps({
    holidays: { type: Array, default: () => [] },
    year: { type: Number, required: true },
    stats: { type: Object, default: () => ({ total: 0, active: 0, online: 0, manual: 0 }) },
});

const toast = useToast();
const selectedYear = ref(props.year);
const isSyncing = ref(false);
const isModalOpen = ref(false);
const isEditMode = ref(false);

const yearOptions = computed(() => {
    const cur = new Date().getFullYear();
    return [cur - 1, cur, cur + 1, cur + 2];
});

const form = useForm({
    id: null,
    date: '',
    name: '',
    is_active: true,
});

const changeYear = () => {
    router.get(route('admin.holidays.index'), { year: selectedYear.value }, { preserveState: true, preserveScroll: true });
};

const syncOnline = () => {
    if (isSyncing.value) return;
    isSyncing.value = true;
    router.post(
        route('admin.holidays.sync'),
        { year: selectedYear.value },
        {
            preserveScroll: true,
            onFinish: () => {
                isSyncing.value = false;
            },
        }
    );
};

const openModal = (holiday = null) => {
    form.clearErrors();
    isEditMode.value = !!holiday;
    if (holiday) {
        form.id = holiday.id;
        form.date = String(holiday.date || '').split('T')[0];
        form.name = holiday.name || '';
        form.is_active = Boolean(holiday.is_active);
    } else {
        form.reset();
        form.id = null;
        form.is_active = true;
    }
    isModalOpen.value = true;
};

const closeModal = () => {
    isModalOpen.value = false;
    form.reset();
    form.clearErrors();
};

const submit = () => {
    if (isEditMode.value) {
        form.put(route('admin.holidays.update', form.id), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
            onError: (errors) => toast.error(Object.values(errors)[0] || 'Gagal memperbarui hari libur.'),
        });
    } else {
        form.post(route('admin.holidays.store'), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
            onError: (errors) => toast.error(Object.values(errors)[0] || 'Gagal menambahkan hari libur.'),
        });
    }
};

const deleteHoliday = (id) => {
    if (confirm('Hapus data hari libur ini?')) {
        router.delete(route('admin.holidays.destroy', id), { preserveScroll: true });
    }
};

const formatDate = (dateStr) => {
    try {
        const clean = String(dateStr).split('T')[0];
        return new Date(`${clean}T00:00:00`).toLocaleDateString('id-ID', {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
        });
    } catch {
        return dateStr;
    }
};
</script>

<template>
    <AuthenticatedLayout>
        <Head title="Hari Libur & Hari Efektif" />

        <PageContainer size="xl">
            <PageHeader
                title="Hari Libur & Hari Efektif"
                description="Kelola hari libur nasional (sinkronisasi online) dan libur instansi manual. Sabtu & Minggu otomatis dihitung sebagai libur mingguan."
            >
                <template #actions>
                    <select
                        v-model="selectedYear"
                        @change="changeYear"
                        class="px-3 py-2 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-xs font-bold text-slate-700 dark:text-slate-200"
                    >
                        <option v-for="y in yearOptions" :key="y" :value="y">Tahun {{ y }}</option>
                    </select>
                    <button
                        type="button"
                        @click="syncOnline"
                        :disabled="isSyncing"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-bold transition-colors disabled:opacity-50 cursor-pointer"
                    >
                        <span>{{ isSyncing ? 'Menyinkronkan...' : 'Sinkron Libur Online' }}</span>
                    </button>
                    <button
                        type="button"
                        @click="openModal()"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-primary-600 hover:bg-primary-700 text-white text-xs font-bold transition-colors cursor-pointer"
                    >
                        <span>+ Tambah Manual</span>
                    </button>
                </template>
            </PageHeader>

            <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5">
                <StatCard label="Total Hari Libur" :value="String(stats.total)" :subtext="`Tahun ${year}`" tone="primary" />
                <StatCard label="Aktif Diterapkan" :value="String(stats.active)" subtext="Mengurangi hari efektif" tone="good" />
                <StatCard label="Sinkron Online" :value="String(stats.online)" subtext="Libur nasional API" tone="neutral" />
                <StatCard label="Input Manual" :value="String(stats.manual)" subtext="Libur sekolah / instansi" tone="warn" />
            </div>

            <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="border-b border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-800/40 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                <th class="px-5 py-3">Tanggal</th>
                                <th class="px-5 py-3">Keterangan Hari Libur</th>
                                <th class="px-5 py-3 text-center">Sumber</th>
                                <th class="px-5 py-3 text-center">Status</th>
                                <th class="px-5 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800 text-sm">
                            <tr v-if="holidays.length === 0">
                                <td colspan="5" class="px-5 py-10 text-center text-xs text-slate-500 dark:text-slate-400">
                                    Belum ada data hari libur untuk tahun {{ year }}. Klik <strong>Sinkron Libur Online</strong> atau <strong>+ Tambah Manual</strong>.
                                </td>
                            </tr>
                            <tr
                                v-for="item in holidays"
                                :key="item.id"
                                class="hover:bg-slate-50/60 dark:hover:bg-slate-800/30 transition-colors"
                            >
                                <td class="px-5 py-3.5 font-semibold text-slate-800 dark:text-slate-200 whitespace-nowrap">
                                    {{ formatDate(item.date) }}
                                </td>
                                <td class="px-5 py-3.5 font-medium text-slate-700 dark:text-slate-300">
                                    {{ item.name }}
                                </td>
                                <td class="px-5 py-3.5 text-center">
                                    <Badge :tone="item.source === 'online' ? 'info' : 'warn'">
                                        {{ item.source === 'online' ? 'Online' : 'Manual' }}
                                    </Badge>
                                </td>
                                <td class="px-5 py-3.5 text-center">
                                    <Badge :tone="item.is_active ? 'good' : 'neutral'">
                                        {{ item.is_active ? 'Aktif' : 'Nonaktif' }}
                                    </Badge>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap space-x-2">
                                    <button
                                        type="button"
                                        @click="openModal(item)"
                                        class="px-2.5 py-1 rounded-lg text-xs font-bold text-primary-700 dark:text-primary-300 bg-primary-50 dark:bg-primary-950/40 hover:bg-primary-100 dark:hover:bg-primary-900/50 cursor-pointer"
                                    >
                                        Edit
                                    </button>
                                    <button
                                        type="button"
                                        @click="deleteHoliday(item.id)"
                                        class="px-2.5 py-1 rounded-lg text-xs font-bold text-rose-700 dark:text-rose-300 bg-rose-50 dark:bg-rose-950/40 hover:bg-rose-100 dark:hover:bg-rose-900/50 cursor-pointer"
                                    >
                                        Hapus
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </PageContainer>

        <Modal :show="isModalOpen" max-width="md" @close="closeModal">
            <form @submit.prevent="submit" class="p-5 sm:p-6 space-y-4">
                <h3 class="text-base font-bold text-slate-900 dark:text-slate-100">
                    {{ isEditMode ? 'Edit Hari Libur' : 'Tambah Hari Libur Manual' }}
                </h3>
                <div class="space-y-1">
                    <label class="block text-xs font-bold text-slate-600 dark:text-slate-300">Tanggal</label>
                    <input
                        type="date"
                        v-model="form.date"
                        required
                        class="w-full text-sm rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 py-2 text-slate-800 dark:text-slate-100"
                    />
                    <p v-if="form.errors.date" class="text-xs text-rose-500 font-semibold">{{ form.errors.date }}</p>
                </div>
                <div class="space-y-1">
                    <label class="block text-xs font-bold text-slate-600 dark:text-slate-300">Keterangan</label>
                    <input
                        type="text"
                        v-model="form.name"
                        required
                        placeholder="Contoh: Libur Awal Ramadhan / Cuti Bersama"
                        class="w-full text-sm rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 py-2 text-slate-800 dark:text-slate-100"
                    />
                    <p v-if="form.errors.name" class="text-xs text-rose-500 font-semibold">{{ form.errors.name }}</p>
                </div>
                <label class="flex items-center gap-2 text-xs font-bold text-slate-700 dark:text-slate-300">
                    <input type="checkbox" v-model="form.is_active" class="w-4 h-4 rounded border-slate-300 text-primary-600" />
                    <span>Aktif (dikecualikan dari hari efektif kerja)</span>
                </label>
                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        @click="closeModal"
                        class="px-4 py-2 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="px-4 py-2 rounded-xl text-xs font-bold bg-primary-600 hover:bg-primary-700 text-white disabled:opacity-50 cursor-pointer"
                    >
                        {{ form.processing ? 'Menyimpan...' : 'Simpan' }}
                    </button>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
