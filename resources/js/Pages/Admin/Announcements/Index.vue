<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageContainer from '@/Components/UI/PageContainer.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { useToast } from '@/Composables/useToast';

const props = defineProps({
    announcement_text: { type: String, default: '' },
});

const toast = useToast();

const form = useForm({
    announcement_text: props.announcement_text || '',
});

const submit = () => {
    form.post(route('admin.announcements.update'), {
        preserveScroll: true,
        onError: (errors) => toast.error(Object.values(errors)[0] || 'Gagal menyimpan pengumuman.'),
    });
};

const clearAnnouncement = () => {
    form.announcement_text = '';
    submit();
};
</script>

<template>
    <AuthenticatedLayout>
        <Head title="Buat Pengumuman" />

        <PageContainer size="lg">
            <PageHeader
                title="Buat Pengumuman"
                description="Tulis pengumuman resmi yang akan tampil di panel kanan Dashboard Pegawai."
            />

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                <form
                    @submit.prevent="submit"
                    class="lg:col-span-7 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-5 space-y-4"
                >
                    <div class="space-y-1.5">
                        <label for="announcement_text" class="block text-xs font-bold text-slate-700 dark:text-slate-200">
                            Isi Pengumuman
                        </label>
                        <textarea
                            id="announcement_text"
                            v-model="form.announcement_text"
                            rows="6"
                            maxlength="2000"
                            placeholder="Contoh: Batas akhir pengisian habit bulan ini adalah tanggal 5 bulan berikutnya..."
                            class="w-full rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/60 dark:bg-slate-800/60 px-3.5 py-2.5 text-sm text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500"
                        />
                        <div class="flex items-center justify-between text-[11px] text-slate-400">
                            <span>Kosongkan isi teks jika ingin menyembunyikan kotak pengumuman dari dashboard.</span>
                            <span class="tabular-nums">{{ form.announcement_text.length }}/2000</span>
                        </div>
                        <p v-if="form.errors.announcement_text" class="text-xs font-semibold text-rose-500">
                            {{ form.errors.announcement_text }}
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-slate-100 dark:border-slate-800">
                        <button
                            v-if="form.announcement_text"
                            type="button"
                            @click="clearAnnouncement"
                            :disabled="form.processing"
                            class="px-4 py-2 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 transition-colors disabled:opacity-50 cursor-pointer"
                        >
                            Kosongkan
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="px-4 py-2 rounded-xl text-xs font-bold bg-primary-600 hover:bg-primary-700 text-white transition-colors disabled:opacity-50 cursor-pointer"
                        >
                            {{ form.processing ? 'Menyimpan...' : 'Simpan Pengumuman' }}
                        </button>
                    </div>
                </form>

                <div class="lg:col-span-5 space-y-3">
                    <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200/80 dark:border-slate-800 p-5 space-y-3">
                        <h2 class="text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                            Pratinjau di Dashboard Pegawai
                        </h2>
                        <div
                            v-if="form.announcement_text.trim()"
                            class="bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800/50 rounded-2xl p-3.5"
                        >
                            <div class="text-xs font-bold text-amber-900 dark:text-amber-200">Pengumuman</div>
                            <p class="text-xs text-amber-800 dark:text-amber-300 mt-1 whitespace-pre-line">
                                {{ form.announcement_text.trim() }}
                            </p>
                        </div>
                        <div
                            v-else
                            class="rounded-2xl border border-dashed border-slate-200 dark:border-slate-700 p-4 text-center text-xs text-slate-400"
                        >
                            Tidak ada pengumuman aktif. Kotak pengumuman tidak akan tampil di Dashboard Pegawai.
                        </div>
                    </div>
                </div>
            </div>
        </PageContainer>
    </AuthenticatedLayout>
</template>
