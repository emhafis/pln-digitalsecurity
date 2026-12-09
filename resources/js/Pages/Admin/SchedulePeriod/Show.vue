<script setup>
import { computed, ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { ChevronDownIcon } from '@heroicons/vue/24/outline';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import Card from '@/Components/Admin/Card.vue';
import Badge from '@/Components/Admin/Badge.vue';
import Button from '@/Components/Admin/Button.vue';
import FlashMessage from '@/Components/Admin/FlashMessage.vue';
import InputLabel from '@/Components/Admin/InputLabel.vue';
import InputError from '@/Components/Admin/InputError.vue';
import DeleteSchedulePeriodModal from './Partials/DeleteSchedulePeriodModal.vue';

const props = defineProps({
    period: { type: Object, required: true },
    schedules: { type: Array, default: () => [] },
    shiftOptions: { type: Array, default: () => [] },
    postOptions: { type: Array, default: () => [] },
    isLocked: { type: Boolean, default: false },
    isManual: { type: Boolean, default: false },
});

const securityFilter = ref('');
const editing = ref(null);
const confirming = ref(false);
const detailsOpen = ref(false);

const form = useForm({ shift_id: '', security_post_id: '', notes: '' });

const deleteModalOpen = ref(false);
const deleteLoading = ref(false);
const deleteSummary = ref(null);
const deleteError = ref('');
const deleteForm = useForm({ password: '' });

const securityOptions = computed(() => [
    { value: '', label: 'Semua satpam' },
    ...props.period.members.map((member) => ({ value: String(member.security_id), label: member.full_name })),
]);

const filteredSchedules = computed(() => props.schedules.filter(
    (row) => securityFilter.value === '' || String(row.security_id) === securityFilter.value
));

const replacementOptions = computed(() => [
    { value: '', label: 'Pilih shift pengganti' },
    ...props.shiftOptions.filter((option) => props.isManual || option.value !== editing.value?.shift_id),
]);

const replacementLabel = computed(
    () => props.shiftOptions.find((option) => String(option.value) === String(form.shift_id))?.label ?? '-'
);

const replacementPostLabel = computed(
    () => props.postOptions.find((option) => String(option.value) === String(form.security_post_id))?.label ?? '-'
);

const formShiftIsDayOff = computed(
    () => props.shiftOptions.find((option) => String(option.value) === String(form.shift_id))?.type === 'day_off'
);

const canProceed = computed(() =>
    Boolean(form.shift_id)
    && form.notes.trim().length > 0
    && (!props.isManual || formShiftIsDayOff.value || Boolean(form.security_post_id))
);

watch(() => form.shift_id, () => {
    if (formShiftIsDayOff.value) {
        form.security_post_id = '';
    }
});

function openEdit(row) {
    editing.value = row;
    confirming.value = false;
    form.reset();
    form.clearErrors();

    if (props.isManual) {
        form.shift_id = row.shift_id ? String(row.shift_id) : '';
        form.security_post_id = row.security_post_id ? String(row.security_post_id) : '';
    }
}

function closeEdit() {
    editing.value = null;
    confirming.value = false;
}

function submit() {
    form.put(`/admin/schedule-period/${props.period.id}/schedule/${editing.value.id}`, {
        preserveScroll: true,
        onSuccess: closeEdit,
        onError: () => {
            confirming.value = false;
        },
    });
}

const info = computed(() => [
    { label: 'Nama Periode', value: props.period.name },
    { label: 'Unit', value: props.period.unit_name },
    { label: 'Pos Jaga', value: props.period.post_name },
    { label: 'Regu', value: props.period.team_name },
    { label: 'Tanggal Mulai', value: props.period.start_date_label },
    { label: 'Tanggal Selesai', value: props.period.end_date_label },
    { label: 'Status', value: props.period.status_label, badge: true },
    { label: 'Jumlah Anggota', value: `${props.period.members.length} anggota` },
    { label: 'Jadwal Tersimpan', value: `${props.period.schedules_count} jadwal` },
    { label: 'Dibuat', value: props.period.created_at },
    { label: 'Diperbarui', value: props.period.updated_at },
]);

function statusVariant(status) {
    if (status === 'active') {
        return 'emerald';
    }

    if (status === 'completed') {
        return 'blue';
    }

    return 'gray';
}

async function openDeleteModal() {
    deleteModalOpen.value = true;
    deleteLoading.value = true;
    deleteSummary.value = null;
    deleteError.value = '';
    deleteForm.reset();
    deleteForm.clearErrors();

    try {
        const response = await axios.get(`/admin/schedule-period/${props.period.id}/delete-summary`);
        deleteSummary.value = response.data;
        if (response.data?.is_locked) {
            deleteError.value = response.data.locked_reason || 'Periode tidak dapat dihapus karena sudah selesai atau dikunci.';
        }
    } catch (error) {
        deleteError.value = error?.response?.data?.message || 'Gagal memuat rincian data yang akan dihapus.';
    } finally {
        deleteLoading.value = false;
    }
}

function closeDeleteModal() {
    if (deleteForm.processing) return;
    deleteModalOpen.value = false;
    deleteSummary.value = null;
    deleteError.value = '';
    deleteForm.reset();
    deleteForm.clearErrors();
}

function submitDelete() {
    if (deleteForm.processing) return;
    deleteError.value = '';
    deleteForm.clearErrors();
    deleteForm.delete(`/admin/schedule-period/${props.period.id}`, {
        preserveScroll: true,
        onError: (errors) => {
            if (errors?.period) deleteError.value = errors.period;
        },
    });
}
</script>

<template>
    <AdminLayout title="Detail Penjadwalan">
        <div class="space-y-6">
            <PageHeader
                title="Penjadwalan"
                :breadcrumb="[
                    { label: 'Penjadwalan', href: '/admin/schedule-period' },
                    { label: 'Detail' },
                ]"
            >
                <template #actions>
                    <Link
                        v-if="!isManual"
                        :href="`/admin/schedule-period/${props.period.id}/generate`"
                        class="inline-flex items-center justify-center gap-2 rounded-md bg-emerald-600 px-4 py-2 text-xs text-white transition hover:bg-emerald-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 focus-visible:ring-offset-2"
                    >
                        Generate Jadwal
                    </Link>
                    <Link
                        :href="`/admin/schedule-period/${props.period.id}/edit`"
                        class="inline-flex items-center justify-center gap-2 rounded-md bg-blue-600 px-4 py-2 text-xs text-white transition hover:bg-blue-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2"
                    >
                        Edit
                    </Link>
                    <Button v-if="!isLocked" variant="danger" @click="openDeleteModal">Hapus</Button>
                    <span
                        v-else
                        class="inline-flex items-center justify-center rounded-md border border-gray-200 bg-gray-50 px-4 py-2 text-xs text-gray-500"
                        title="Periode selesai/dikunci tidak dapat dihapus"
                    >
                        Terkunci
                    </span>
                    <Link
                        href="/admin/schedule-period"
                        class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gray-400 focus-visible:ring-offset-2"
                    >
                        Kembali
                    </Link>
                </template>
            </PageHeader>

            <FlashMessage />

            <div
                v-if="period.has_schedules"
                class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-700"
            >
                Periode ini sudah memiliki jadwal. Unit, pos, regu, tanggal, dan snapshot anggota terkunci
                untuk menjaga konsistensi jadwal yang sudah tersimpan.
            </div>

            
  <Card>
    <form @submit.prevent="submit">
<button
        type="button"
        class="flex w-full items-start justify-between gap-4 text-left"
        @click="detailsOpen = !detailsOpen"
    >
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-sm font-semibold text-gray-900">Informasi Periode</h3>
                <Badge :variant="statusVariant(period.status)">{{ period.status_label }}</Badge>
                <Badge :variant="isManual ? 'emerald' : 'gray'">{{ isManual ? 'Manual' : 'Rotasi' }}</Badge>
            </div>
            <p class="mt-1 text-xs text-gray-500">
                {{ period.unit_name }} · {{ period.post_name }} · {{ period.team_name }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                {{ period.start_date_label }} - {{ period.end_date_label }} · {{ period.members.length }} anggota · {{ period.schedules_count }} jadwal
            </p>
        </div>
        <span class="mt-0.5 inline-flex shrink-0 items-center gap-1 text-xs font-medium text-blue-600">
            {{ detailsOpen ? 'Sembunyikan' : 'Lihat detail' }}
            <ChevronDownIcon class="h-4 w-4 transition-transform" :class="{ 'rotate-180': detailsOpen }" />
        </span>
    </button>

    <div v-if="detailsOpen" class="mt-5 space-y-6 border-t border-gray-100 pt-5">
        <!-- Periode -->
        <section>
            <div class="mb-3">
                <h3 class="text-sm font-semibold text-gray-900">Informasi Periode</h3>
                <p class="mt-1 text-xs text-gray-500">Identitas dan masa berlaku periode penjagaan.</p>
            </div>

            <div class="grid grid-cols-1 gap-x-10 sm:grid-cols-2">
                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Nama Periode</p>
                    <p class="mt-1.5 text-sm font-medium text-gray-900">{{ period.name }}</p>
                </div>

                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Status</p>
                    <div class="mt-1.5">
                        <Badge :variant="statusVariant(period.status)">{{ period.status_label }}</Badge>
                    </div>
                </div>

                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Metode</p>
                    <p class="mt-1.5 text-sm text-gray-800">{{ isManual ? 'Manual (tanpa pola rotasi)' : 'Rotasi otomatis' }}</p>
                </div>

                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Tanggal Mulai</p>
                    <p class="mt-1.5 text-sm text-gray-800">{{ period.start_date_label }}</p>
                </div>

                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Tanggal Selesai</p>
                    <p class="mt-1.5 text-sm text-gray-800">{{ period.end_date_label }}</p>
                </div>
            </div>
        </section>

        <!-- Penugasan -->
        <section>
            <div class="mb-3 border-t border-gray-100 pt-5">
                <h3 class="text-sm font-semibold text-gray-900">Penugasan</h3>
                <p class="mt-1 text-xs text-gray-500">Unit, pos jaga, dan regu yang bertugas.</p>
            </div>

            <div class="grid grid-cols-1 gap-x-10 sm:grid-cols-2">
                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Unit</p>
                    <p class="mt-1.5 text-sm text-gray-800">{{ period.unit_name }}</p>
                </div>

                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Pos Jaga</p>
                    <p class="mt-1.5 text-sm text-gray-800">{{ period.post_name }}</p>
                </div>

                <div class="border-t border-gray-100 py-3 sm:col-span-2">
                    <p class="text-xs text-gray-500">Regu</p>
                    <p class="mt-1.5 text-sm text-gray-800">{{ period.team_name }}</p>
                </div>
            </div>
        </section>

        <!-- Ringkasan -->
        <section>
            <div class="mb-3 border-t border-gray-100 pt-5">
                <h3 class="text-sm font-semibold text-gray-900">Ringkasan Aktivitas</h3>
                <p class="mt-1 text-xs text-gray-500">Data anggota dan jadwal yang telah tercatat.</p>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div class="rounded-md border border-gray-200 p-4">
                    <p class="text-xs text-gray-500">Jumlah Anggota</p>
                    <p class="mt-2 text-xl font-semibold tabular-nums text-gray-900">{{ period.members.length }}</p>
                    <p class="mt-1 text-xs text-gray-500">Anggota terdaftar</p>
                </div>

                <div class="rounded-md border border-gray-200 p-4">
                    <p class="text-xs text-gray-500">Jadwal Tersimpan</p>
                    <p class="mt-2 text-xl font-semibold tabular-nums text-gray-900">{{ period.schedules_count }}</p>
                    <p class="mt-1 text-xs text-gray-500">Jadwal tercatat</p>
                </div>
            </div>
        </section>

        <!-- Riwayat -->
        <section>
            <div class="mb-3 border-t border-gray-100 pt-5">
                <h3 class="text-sm font-semibold text-gray-900">Riwayat Data</h3>
            </div>

            <div class="grid grid-cols-1 gap-x-10 sm:grid-cols-2">
                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Dibuat</p>
                    <p class="mt-1.5 text-sm text-gray-700">{{ period.created_at }}</p>
                </div>

                <div class="border-t border-gray-100 py-3">
                    <p class="text-xs text-gray-500">Diperbarui</p>
                    <p class="mt-1.5 text-sm text-gray-700">{{ period.updated_at }}</p>
                </div>
            </div>
        </section>
    </div>
                </form>
</Card>


              <Card>
                <form @submit.prevent="submit">
<div class="mb-4 flex items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-800">Snapshot Anggota</h3>
                        <p class="mt-0.5 text-xs text-gray-500">
                            Data tersimpan saat periode dibuat, bukan pembacaan keanggotaan regu terkini.
                        </p>
                    </div>
                </div>

                <div class="overflow-hidden rounded-md border border-gray-200">
                    <div class="max-h-72 overflow-auto [contain:layout]">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 z-10 bg-gray-50 shadow-[inset_0_-1px_0_#e5e7eb]">
                                <tr>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">No</th>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Nama Satpam</th>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">NIK</th>
                                    <th v-if="!isManual" class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Pola Rotasi</th>
                                    <th v-if="!isManual" class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Siklus</th>
                                    <th v-if="!isManual" class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Offset</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(member, index) in period.members"
                                    :key="member.id"
                                    class="border-t border-gray-100 odd:bg-white even:bg-gray-50/60"
                                >
                                    <td class="px-4 py-2.5 text-gray-600">{{ index + 1 }}</td>
                                    <td class="px-4 py-2.5 text-gray-700">{{ member.full_name }}</td>
                                    <td class="px-4 py-2.5 text-gray-600">{{ member.registration_number ?? '-' }}</td>
                                    <td v-if="!isManual" class="px-4 py-2.5 text-gray-600">{{ member.pattern_name ?? 'Tanpa pola' }}</td>
                                    <td v-if="!isManual" class="px-4 py-2.5 text-gray-600">
                                        {{ member.pattern_cycle_length ? `${member.pattern_cycle_length} hari` : '-' }}
                                    </td>
                                    <td v-if="!isManual" class="px-4 py-2.5 text-gray-600">{{ member.start_offset }}</td>
                                </tr>
                                <tr v-if="period.members.length === 0">
                                    <td :colspan="isManual ? 3 : 6" class="px-4 py-8 text-center text-sm text-gray-500">
                                        Belum ada anggota pada snapshot periode ini.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                </form>
            </Card>

              <Card>
                <form @submit.prevent="submit">
<div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-800">Jadwal Tersimpan</h3>
                        <p class="mt-0.5 text-xs text-gray-500">
                            Penyesuaian manual hanya mengubah satu baris jadwal dan tidak ditimpa saat generate ulang.
                        </p>
                    </div>
                    <div class="w-full sm:w-64">
                        <label for="security-filter" class="sr-only">Filter satpam</label>
                        <select
                            id="security-filter"
                            v-model="securityFilter"
                            class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                        >
                            <option v-for="option in securityOptions" :key="option.value" :value="option.value">
                                {{ option.label }}
                            </option>
                        </select>
                    </div>
                </div>

                <div
                    v-if="isLocked"
                    class="mb-4 rounded-md border border-blue-200 bg-blue-50 px-4 py-3 text-xs text-blue-700"
                >
                    Periode sudah selesai. Jadwal terkunci dan tidak dapat disesuaikan.
                </div>

                <InputError :messages="form.errors?.schedule" class="mb-3" />

                <div class="overflow-hidden rounded-md border border-gray-200">
                    <div class="max-h-[28rem] overflow-auto [contain:layout]">
                        <table class="w-full min-w-[720px] text-left text-sm">
                            <thead class="sticky top-0 z-10 bg-gray-50 shadow-[inset_0_-1px_0_#e5e7eb]">
                                <tr>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Tanggal</th>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Satpam</th>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Shift</th>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Pos Jaga</th>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Sumber</th>
                                    <th class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">Terakhir Diubah</th>
                                    <th v-if="!isLocked" class="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500">
                                        <span class="sr-only">Aksi</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in filteredSchedules"
                                    :key="row.id"
                                    class="border-t border-gray-100 odd:bg-white even:bg-gray-50/60"
                                >
                                    <td class="px-4 py-2.5 text-gray-700">{{ row.date_label }}</td>
                                    <td class="px-4 py-2.5 text-gray-700">{{ row.full_name }}</td>
                                    <td class="px-4 py-2.5 text-gray-700">
                                        {{ row.shift_name ?? '-' }}
                                        <span v-if="row.shift_time" class="block text-xs text-gray-500">{{ row.shift_time }}</span>
                                    </td>
                                    <td class="px-4 py-2.5 text-gray-700">{{ row.post_name ?? '-' }}</td>
                                    <td class="px-4 py-2.5">
                                        <Badge :variant="row.source === 'manual' ? 'emerald' : (row.source === 'adjustment' ? 'amber' : 'gray')">
                                            {{ row.source === 'manual' ? 'Manual' : (row.source === 'adjustment' ? 'Penyesuaian' : 'Dihasilkan Sistem') }}
                                        </Badge>
                                        <span v-if="row.notes" class="mt-1 block text-xs text-gray-500">{{ row.notes }}</span>
                                    </td>
                                    <td class="px-4 py-2.5 text-xs text-gray-600">
                                        <template v-if="row.updated_by_name">
                                            {{ row.updated_by_name }}
                                            <span class="block text-gray-500">{{ row.updated_at }}</span>
                                        </template>
                                        <template v-else>-</template>
                                    </td>
                                    <td v-if="!isLocked" class="px-4 py-2.5 text-right">
                                        <Button variant="secondary" @click="openEdit(row)">
                                            Edit<span class="sr-only"> jadwal {{ row.full_name }} {{ row.date_label }}</span>
                                        </Button>
                                    </td>
                                </tr>
                                <tr v-if="filteredSchedules.length === 0">
                                    <td :colspan="isLocked ? 6 : 7" class="px-4 py-8 text-center text-sm text-gray-500">
                                        Belum ada jadwal tersimpan.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                </form>
            </Card>
        </div>

        <DeleteSchedulePeriodModal
            :open="deleteModalOpen"
            :loading="deleteLoading"
            :processing="deleteForm.processing"
            :summary="deleteSummary"
            :password="deleteForm.password"
            :error="deleteError"
            :password-error="deleteForm.errors?.password"
            :period-error="deleteForm.errors?.period"
            @update:password="deleteForm.password = $event"
            @close="closeDeleteModal"
            @confirm="submitDelete"
        />

        <div
            v-if="editing"
            class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/40 p-4"
            @click.self="closeEdit"
            @keydown.esc="closeEdit"
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="edit-schedule-title"
                class="w-full max-w-lg rounded-lg bg-white p-5 shadow-xl"
            >
                <h3 id="edit-schedule-title" class="text-sm font-semibold text-gray-800">Edit Jadwal</h3>
                <p class="mt-1 text-xs text-gray-500">{{ editing.full_name }} — {{ editing.date_label }}</p>

                <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                    <div class="rounded-md border border-gray-200 p-3">
                        <dt class="text-xs text-gray-500">Shift sebelumnya</dt>
                        <dd class="mt-1 font-medium text-gray-800">{{ editing.shift_name ?? '-' }}</dd>
                        <dd v-if="editing.shift_time" class="text-xs text-gray-500">{{ editing.shift_time }}</dd>
                    </div>
                    <div class="rounded-md border border-emerald-200 bg-emerald-50/50 p-3">
                        <dt class="text-xs text-gray-500">Shift pengganti</dt>
                        <dd class="mt-1 font-medium text-gray-800">{{ replacementLabel }}</dd>
                    </div>
                    <div v-if="isManual" class="rounded-md border border-gray-200 p-3">
                        <dt class="text-xs text-gray-500">Pos jaga sebelumnya</dt>
                        <dd class="mt-1 font-medium text-gray-800">{{ editing.post_name ?? '-' }}</dd>
                    </div>
                    <div v-if="isManual && !formShiftIsDayOff" class="rounded-md border border-emerald-200 bg-emerald-50/50 p-3">
                        <dt class="text-xs text-gray-500">Pos jaga pengganti</dt>
                        <dd class="mt-1 font-medium text-gray-800">{{ replacementPostLabel }}</dd>
                    </div>
                </dl>

                <div class="mt-4 space-y-4">
                    <div>
                        <InputLabel for="shift_id" :value="isManual ? 'Shift' : 'Shift Pengganti'" />
                        <select
                            id="shift_id"
                            v-model="form.shift_id"
                            :disabled="confirming"
                            class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                        >
                            <option v-for="option in replacementOptions" :key="option.value" :value="option.value">
                                {{ option.label }}
                            </option>
                        </select>
                        <InputError :messages="form.errors?.shift_id" />
                    </div>
                    <div v-if="isManual">
                        <div v-if="formShiftIsDayOff" class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-600">
                            Lepas Dinas tidak memerlukan pos jaga.
                        </div>
                        <template v-else>
                            <InputLabel for="security_post_id" value="Pos Jaga" />
                            <select
                                id="security_post_id"
                                v-model="form.security_post_id"
                                :disabled="confirming"
                                class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                            >
                                <option value="">Pilih pos jaga</option>
                                <option v-for="option in postOptions" :key="option.value" :value="String(option.value)">
                                    {{ option.label }}
                                </option>
                            </select>
                            <InputError :messages="form.errors?.security_post_id" />
                        </template>
                    </div>
                    <div>
                        <InputLabel for="notes" value="Alasan Perubahan" />
                        <textarea
                            id="notes"
                            v-model="form.notes"
                            rows="3"
                            maxlength="1000"
                            :disabled="confirming"
                            class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                            placeholder="Penyesuaian kebutuhan operasional"
                        />
                        <InputError :messages="form.errors?.notes" />
                    </div>
                </div>

                <div
                    v-if="confirming"
                    class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-700"
                    role="alert"
                >
                    <template v-if="isManual">
                        Ubah jadwal {{ editing.full_name }} menjadi {{ replacementLabel }}<template v-if="!formShiftIsDayOff"> di {{ replacementPostLabel }}</template>?
                        Jadwal akan ditandai sebagai penyesuaian; periode ini tetap berjalan manual.
                    </template>
                    <template v-else>
                        Ubah shift {{ editing.shift_name ?? '-' }} menjadi {{ replacementLabel }}? Jadwal akan bertanda
                        Manual dan tidak ditimpa saat generate ulang.
                    </template>
                </div>

                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" :disabled="form.processing" @click="confirming ? (confirming = false) : closeEdit()">
                        {{ confirming ? 'Kembali' : 'Batal' }}
                    </Button>
                    <Button
                        v-if="!confirming"
                        :disabled="!canProceed"
                        @click="confirming = true"
                    >
                        Lanjutkan
                    </Button>
                    <Button v-else :disabled="form.processing" @click="submit">
                        {{ form.processing ? 'Menyimpan...' : 'Ya, Simpan' }}
                    </Button>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>


