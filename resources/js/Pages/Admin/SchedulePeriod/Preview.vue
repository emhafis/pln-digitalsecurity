<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import Card from '@/Components/Admin/Card.vue';
import Badge from '@/Components/Admin/Badge.vue';
import Button from '@/Components/Admin/Button.vue';
import FlashMessage from '@/Components/Admin/FlashMessage.vue';
import InputError from '@/Components/Admin/InputError.vue';
import InputLabel from '@/Components/Admin/InputLabel.vue';

const props = defineProps({
    token: { type: String, required: true },
    preview: { type: Object, required: true },
    shiftOptions: { type: Object, default: () => ({}) },
    postOptions: { type: Object, default: () => ({}) },
});

const rows = ref((props.preview.rows ?? []).map((row) => ({ ...row })));
const localErrors = ref([...(props.preview.errors ?? [])]);

const confirmForm = useForm({});
const discardForm = useForm({});

const confirmOpen = ref(false);
const discardOpen = ref(false);

const editing = ref(null);
const editForm = ref({
    shift_id: '',
    security_post_id: '',
    error: null,
    processing: false,
});

const statusLabels = {
    draft: 'Draft',
    active: 'Aktif',
    completed: 'Selesai',
};

const periods = computed(() => props.preview.periods ?? []);
const isBulk = computed(() => periods.value.length > 1);

const summary = computed(() => {
    const dates = new Set(rows.value.map((row) => row.date));
    const members = periods.value.reduce((total, period) => total + (Number(period.members_count) || 0), 0);
    const units = new Set(periods.value.map((period) => period.unit_id));

    return {
        units: units.size,
        teams: periods.value.length,
        members,
        days: dates.size,
        total: rows.value.length,
    };
});

const editedCount = computed(() => rows.value.filter((row) => row.edited).length);
const conflictCount = computed(() => rows.value.filter((row) => row.action === 'conflict').length);
const hasConflicts = computed(() => conflictCount.value > 0);
const canConfirm = computed(
    () => localErrors.value.length === 0
        && !hasConflicts.value
        && rows.value.length > 0
        && !confirmForm.processing,
);

const groupedRows = computed(() => {
    const dates = new Map();

    for (const row of rows.value) {
        if (!dates.has(row.date)) {
            dates.set(row.date, {
                date: row.date,
                date_label: row.date_label,
                weekday: row.weekday,
                periods: new Map(),
            });
        }

        const day = dates.get(row.date);

        if (!day.periods.has(row.period_id)) {
            day.periods.set(row.period_id, {
                period_id: row.period_id,
                period_name: row.period_name,
                team_name: row.team_name,
                unit_name: row.unit_name,
                rows: [],
            });
        }

        day.periods.get(row.period_id).rows.push(row);
    }

    return [...dates.values()]
        .sort((a, b) => a.date.localeCompare(b.date))
        .map((day) => {
            const periodGroups = [...day.periods.values()]
                .sort((a, b) => a.team_name.localeCompare(b.team_name))
                .map((group) => ({
                    ...group,
                    rows: [...group.rows].sort((a, b) => a.full_name.localeCompare(b.full_name)),
                }));

            return {
                ...day,
                periodGroups,
                count: periodGroups.reduce((total, group) => total + group.rows.length, 0),
            };
        });
});

const selectedShift = computed(() => {
    if (!editing.value) {
        return null;
    }

    return shiftOptionsFor(editing.value.unit_id)
        .find((option) => String(option.value) === String(editForm.value.shift_id)) ?? null;
});

const isDayOffSelected = computed(() => Boolean(selectedShift.value?.is_day_off));

watch(isDayOffSelected, (dayOff) => {
    if (dayOff) {
        editForm.value.security_post_id = '';
    }
});

function shiftOptionsFor(unitId) {
    return props.shiftOptions?.[String(unitId)] ?? [];
}

function postOptionsFor(unitId) {
    return props.postOptions?.[String(unitId)] ?? [];
}

function periodRowCount(periodId) {
    return rows.value.filter((row) => row.period_id === periodId).length;
}

function statusLabel(status) {
    return statusLabels[status] ?? status;
}

function actionMeta(row) {
    if (row.action === 'conflict') {
        return { label: 'Konflik', variant: 'red' };
    }

    if (row.edited) {
        return { label: 'Dikoreksi', variant: 'amber' };
    }

    return { label: 'Rencana', variant: 'emerald' };
}

function openEdit(row) {
    if (row.action === 'conflict') {
        return;
    }

    editing.value = row;
    editForm.value = {
        shift_id: row.shift_id ? String(row.shift_id) : '',
        security_post_id: row.security_post_id ? String(row.security_post_id) : '',
        error: null,
        processing: false,
    };
}

function closeEdit() {
    if (editForm.value.processing) {
        return;
    }

    editing.value = null;
}

async function submitEdit() {
    if (!editing.value || !editForm.value.shift_id) {
        return;
    }

    editForm.value.error = null;
    editForm.value.processing = true;

    try {
        const response = await axios.patch(`/admin/schedule-period/preview/${props.token}/row`, {
            key: editing.value.key,
            shift_id: Number(editForm.value.shift_id),
            security_post_id: editForm.value.security_post_id === ''
                ? null
                : Number(editForm.value.security_post_id),
        });

        const index = rows.value.findIndex((row) => row.key === response.data.row.key);

        if (index !== -1) {
            rows.value[index] = response.data.row;
        }

        editing.value = null;
    } catch (error) {
        const errors = error?.response?.data?.errors;
        editForm.value.error = errors
            ? Object.values(errors).flat()[0]
            : (error?.response?.data?.message ?? 'Gagal menyimpan koreksi jadwal.');
    } finally {
        editForm.value.processing = false;
    }
}

function submitConfirm() {
    if (!canConfirm.value) {
        return;
    }

    confirmForm.post(`/admin/schedule-period/preview/${props.token}/confirm`, {
        preserveScroll: true,
        onSuccess: () => {
            confirmOpen.value = false;
        },
    });
}

function submitDiscard() {
    discardForm.delete(`/admin/schedule-period/preview/${props.token}`, {
        preserveScroll: true,
        onSuccess: () => {
            discardOpen.value = false;
        },
    });
}
</script>

<template>
    <AdminLayout title="Preview Jadwal">
        <div class="space-y-6">
            <PageHeader
                title="Preview Jadwal"
                :breadcrumb="[
                    { label: 'Penjadwalan', href: '/admin/schedule-period' },
                    { label: 'Preview Jadwal' },
                ]"
            />

            <FlashMessage />

            <div
                v-if="localErrors.length > 0"
                class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
            >
                <p class="font-semibold">Preview belum dapat disimpan:</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    <li v-for="(error, index) in localErrors" :key="index">{{ error }}</li>
                </ul>
                <p class="mt-2 text-xs">
                    Perbaiki konfigurasi periode, lalu ulangi proses pembuatan periode. Draft pada preview ini dapat
                    dibatalkan agar tidak menghalangi pembuatan ulang.
                </p>
            </div>

            <InputError :messages="confirmForm.errors?.preview" />

            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <div class="rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <p class="text-xs text-gray-500">Unit</p>
                    <p class="mt-1 text-xl font-semibold text-gray-900">{{ summary.units }}</p>
                </div>
                <div class="rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <p class="text-xs text-gray-500">Regu</p>
                    <p class="mt-1 text-xl font-semibold text-gray-900">{{ summary.teams }}</p>
                </div>
                <div class="rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <p class="text-xs text-gray-500">Anggota</p>
                    <p class="mt-1 text-xl font-semibold text-gray-900">{{ summary.members }}</p>
                </div>
                <div class="rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <p class="text-xs text-gray-500">Jumlah Hari</p>
                    <p class="mt-1 text-xl font-semibold text-gray-900">{{ summary.days }}</p>
                </div>
                <div class="rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <p class="text-xs text-gray-500">Total Jadwal</p>
                    <p class="mt-1 text-xl font-semibold text-blue-700">{{ summary.total }}</p>
                </div>
            </div>

            <Card>
                <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-800">Ringkasan Periode</h3>
                        <p class="mt-0.5 text-xs text-gray-500">
                            {{ summary.total }} jadwal direncanakan pada {{ periods.length }} periode.
                            <template v-if="editedCount > 0">
                                {{ editedCount }} baris telah dikoreksi dari rotasi awal.
                            </template>
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            variant="secondary"
                            :disabled="discardForm.processing"
                            @click="discardOpen = !discardOpen"
                        >
                            Batalkan Preview
                        </Button>
                        <Button
                            :disabled="!canConfirm || rows.length === 0"
                            @click="confirmOpen = !confirmOpen"
                        >
                            Buat Jadwal
                        </Button>
                    </div>
                </div>

                <div
                    v-if="discardOpen"
                    class="mt-4 rounded-lg border border-red-200 bg-red-50/70 px-4 py-3"
                >
                    <p class="text-sm font-semibold text-gray-800">Batalkan preview ini?</p>
                    <p class="mt-1 text-xs text-gray-600">
                        Draft periode yang belum memiliki jadwal akan dihapus. Tindakan ini tidak dapat dibatalkan.
                    </p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <Button
                            variant="danger"
                            :disabled="discardForm.processing"
                            @click="submitDiscard"
                        >
                            {{ discardForm.processing ? 'Membatalkan...' : 'Ya, Batalkan' }}
                        </Button>
                        <Button
                            variant="secondary"
                            :disabled="discardForm.processing"
                            @click="discardOpen = false"
                        >
                            Kembali
                        </Button>
                    </div>
                </div>

                <div
                    v-if="confirmOpen"
                    class="mt-4 rounded-lg border border-blue-200 bg-blue-50/70 px-4 py-3"
                >
                    <p class="text-sm font-semibold text-gray-800">Konfirmasi Buat Jadwal</p>
                    <p class="mt-1 text-xs text-gray-600">
                        {{ summary.total }} jadwal akan dibuat untuk {{ summary.teams }} regu
                        ({{ summary.days }} hari).
                        <template v-if="editedCount > 0">
                            {{ editedCount }} jadwal menggunakan koreksi shift/pos jaga dari preview.
                        </template>
                        Jadwal manual yang sudah ada tidak akan ditimpa.
                    </p>
                    <p class="mt-2 text-xs text-gray-600">
                        Status periode setelah disimpan:
                        <span
                            v-for="period in periods"
                            :key="period.id"
                            class="ml-2 inline-flex items-center rounded-full bg-white px-2 py-0.5 text-xs font-medium text-gray-700 ring-1 ring-gray-200"
                        >
                            {{ period.team_name }}: {{ statusLabel(period.intended_status) }}
                        </span>
                    </p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <Button :disabled="confirmForm.processing" @click="submitConfirm">
                            {{ confirmForm.processing ? 'Menyimpan...' : 'Ya, Buat Jadwal' }}
                        </Button>
                        <Button
                            variant="secondary"
                            :disabled="confirmForm.processing"
                            @click="confirmOpen = false"
                        >
                            Batal
                        </Button>
                    </div>
                </div>

                <div
                    v-if="hasConflicts"
                    class="mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700"
                >
                    Terdapat {{ conflictCount }} jadwal yang bertentangan dengan periode lain. Preview tidak dapat
                    disimpan sampai konfigurasi diperbaiki.
                </div>

                <div class="mt-4 grid gap-3 lg:grid-cols-2">
                    <div
                        v-for="period in periods"
                        :key="period.id"
                        class="rounded-lg border border-gray-200 bg-gray-50/60 px-4 py-3"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="text-sm font-semibold text-gray-800">{{ period.name }}</p>
                                <p class="mt-0.5 text-xs text-gray-500">
                                    {{ period.team_name }} - {{ period.unit_name }} - {{ period.post_name }}
                                </p>
                            </div>
                            <Badge variant="blue">{{ statusLabel(period.intended_status) }}</Badge>
                        </div>
                        <dl class="mt-2 grid grid-cols-2 gap-2 text-xs text-gray-600">
                            <div>
                                <dt class="text-gray-400">Rentang</dt>
                                <dd class="mt-0.5">{{ period.start_date_label }} - {{ period.end_date_label }}</dd>
                            </div>
                            <div>
                                <dt class="text-gray-400">Anggota</dt>
                                <dd class="mt-0.5">{{ period.members_count }} orang</dd>
                            </div>
                            <div>
                                <dt class="text-gray-400">Jumlah Hari</dt>
                                <dd class="mt-0.5">{{ period.days_count }} hari</dd>
                            </div>
                            <div>
                                <dt class="text-gray-400">Jadwal Preview</dt>
                                <dd class="mt-0.5">{{ periodRowCount(period.id) }} baris</dd>
                            </div>
                        </dl>
                    </div>
                </div>
            </Card>

            <Card>
                <div class="mb-3">
                    <h3 class="text-sm font-semibold text-gray-800">Jadwal yang Akan Dibuat</h3>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Periksa shift dan pos jaga. Gunakan tombol Koreksi untuk mengubah satu baris tanpa mengubah
                        pola rotasi. Jadwal belum tersimpan sampai Anda menekan "Buat Jadwal".
                    </p>
                </div>

                <div v-if="rows.length === 0" class="rounded-md border border-gray-200 bg-gray-50 px-4 py-8 text-center text-sm text-gray-500">
                    Tidak ada jadwal pada preview. Periksa konfigurasi regu dan pola rotasi.
                </div>

                <div v-else class="space-y-4">
                    <div
                        v-for="day in groupedRows"
                        :key="day.date"
                        class="overflow-hidden rounded-lg border border-gray-200"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-2.5">
                            <div class="flex items-baseline gap-2">
                                <p class="text-sm font-semibold text-gray-800">{{ day.date_label }}</p>
                                <p class="text-xs text-gray-500">{{ day.weekday }}</p>
                            </div>
                            <p class="text-xs text-gray-500">{{ day.count }} jadwal</p>
                        </div>

                        <div
                            v-for="group in day.periodGroups"
                            :key="`${day.date}-${group.period_id}`"
                            class="border-t border-gray-100 first:border-t-0"
                        >
                            <div
                                v-if="isBulk"
                                class="flex flex-wrap items-center justify-between gap-2 bg-white px-4 py-2"
                            >
                                <p class="text-xs font-semibold text-gray-700">
                                    {{ group.team_name }}
                                    <span class="font-normal text-gray-400">- {{ group.period_name }}</span>
                                </p>
                                <p class="text-xs text-gray-400">{{ group.unit_name }}</p>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[720px] text-left text-sm">
                                    <thead class="bg-gray-50/70">
                                        <tr>
                                            <th class="px-4 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Satpam</th>
                                            <th class="px-4 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Hari Pola</th>
                                            <th class="px-4 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Shift</th>
                                            <th class="px-4 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Pos Jaga</th>
                                            <th class="px-4 py-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Status</th>
                                            <th class="px-4 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr
                                            v-for="row in group.rows"
                                            :key="row.key"
                                            class="border-t border-gray-100 odd:bg-white even:bg-gray-50/50"
                                        >
                                            <td class="px-4 py-2.5">
                                                <p class="text-gray-700">{{ row.full_name }}</p>
                                                <p class="text-xs text-gray-400">{{ row.pattern_name ?? '-' }}</p>
                                            </td>
                                            <td class="px-4 py-2.5 text-gray-600">
                                                {{ row.pattern_day_order ?? '-' }}
                                            </td>
                                            <td class="px-4 py-2.5">
                                                <div class="flex items-start gap-2">
                                                    <span
                                                        class="mt-1.5 inline-block h-2.5 w-2.5 shrink-0 rounded-full border border-gray-200"
                                                        :style="{ backgroundColor: row.shift_color || '#e5e7eb' }"
                                                    />
                                                    <div>
                                                        <p class="text-gray-700">{{ row.shift_name ?? '-' }}</p>
                                                        <p v-if="row.shift_time" class="text-xs text-gray-400">{{ row.shift_time }}</p>
                                                        <p
                                                            v-if="row.edited && row.original_shift_name && row.original_shift_name !== row.shift_name"
                                                            class="text-xs text-amber-600"
                                                        >
                                                            Semula: {{ row.original_shift_name }}
                                                        </p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-4 py-2.5">
                                                <p class="text-gray-600">{{ row.post_name ?? '—' }}</p>
                                                <p
                                                    v-if="row.edited && row.original_post_name !== row.post_name"
                                                    class="text-xs text-amber-600"
                                                >
                                                    Semula: {{ row.original_post_name ?? '—' }}
                                                </p>
                                            </td>
                                            <td class="px-4 py-2.5">
                                                <Badge :variant="actionMeta(row).variant">
                                                    {{ actionMeta(row).label }}
                                                </Badge>
                                            </td>
                                            <td class="px-4 py-2.5 text-right">
                                                <button
                                                    type="button"
                                                    class="inline-flex items-center justify-center rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                                                    :disabled="row.action === 'conflict'"
                                                    @click="openEdit(row)"
                                                >
                                                    Koreksi
                                                </button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </Card>

            <div
                v-if="editing"
                class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/40 p-4"
                @click.self="closeEdit"
            >
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="edit-preview-title"
                    class="w-full max-w-lg rounded-lg bg-white p-5 shadow-xl"
                >
                    <h3 id="edit-preview-title" class="text-sm font-semibold text-gray-800">Koreksi Jadwal Preview</h3>
                    <p class="mt-1 text-xs text-gray-500">
                        {{ editing.full_name }} — {{ editing.date_label }} ({{ editing.weekday }})
                    </p>
                    <p class="mt-0.5 text-xs text-gray-400">
                        {{ editing.pattern_name ?? 'Tanpa pola' }} · Hari pola {{ editing.pattern_day_order ?? '-' }}
                    </p>

                    <div class="mt-4 space-y-4">
                        <div>
                            <InputLabel for="preview_shift_id" value="Shift" :required="true" />
                            <select
                                id="preview_shift_id"
                                v-model="editForm.shift_id"
                                :disabled="editForm.processing"
                                class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                            >
                                <option value="" disabled>Pilih shift</option>
                                <option
                                    v-for="option in shiftOptionsFor(editing.unit_id)"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <div>
                            <InputLabel for="preview_post_id" value="Pos Jaga" />
                            <select
                                id="preview_post_id"
                                v-model="editForm.security_post_id"
                                :disabled="editForm.processing || isDayOffSelected"
                                class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm disabled:bg-gray-100 disabled:text-gray-400"
                            >
                                <option value="">Tanpa pos jaga</option>
                                <option
                                    v-for="option in postOptionsFor(editing.unit_id)"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </option>
                            </select>
                            <p v-if="isDayOffSelected" class="mt-1 text-xs text-gray-500">
                                Shift libur/lepas dinas tidak membutuhkan pos jaga.
                            </p>
                        </div>

                        <div
                            v-if="editForm.error"
                            class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700"
                            role="alert"
                        >
                            {{ editForm.error }}
                        </div>
                    </div>

                    <div class="mt-5 flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" :disabled="editForm.processing" @click="closeEdit">
                            Batal
                        </Button>
                        <Button
                            :disabled="editForm.processing || !editForm.shift_id"
                            @click="submitEdit"
                        >
                            {{ editForm.processing ? 'Menyimpan...' : 'Simpan Koreksi' }}
                        </Button>
                    </div>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>

