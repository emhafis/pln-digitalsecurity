<script setup>
import { computed, ref, watch } from 'vue';
import InputLabel from '@/Components/Admin/InputLabel.vue';
import InputError from '@/Components/Admin/InputError.vue';
import TextInput from '@/Components/Admin/TextInput.vue';
import SearchSelect from '@/Components/Admin/SearchSelect.vue';
import Select from '@/Components/Admin/Select.vue';

const props = defineProps({
    form: { type: Object, required: true },
    units: { type: Array, default: () => [] },
    shifts: { type: Array, default: () => [] },
    posts: { type: Array, default: () => [] },
    isUsed: { type: Boolean, default: false },
    periodMembersCount: { type: Number, default: 0 },
    schedulesCount: { type: Number, default: 0 },
});

const emit = defineEmits(['submit']);

const step = ref(1);

const statusOptions = [
    { value: '1', label: 'Aktif' },
    { value: '0', label: 'Nonaktif' },
];

function newRow(dayOrder) {
    return {
        day_order: dayOrder,
        code: '',
        code_manual: false,
        shift_id: '',
        security_post_id: '',
    };
}

const rows = computed(() => (Array.isArray(props.form.details) ? props.form.details : []));
const cycleLength = computed(() => rows.value.length);

function normalizeRows() {
    if (!Array.isArray(props.form.details)) props.form.details = [];
    if (props.form.details.length === 0) props.form.details.push(newRow(1));
    props.form.details.forEach((detail, index) => {
        detail.day_order = index + 1;
        if (detail.code === null || detail.code === undefined) detail.code = '';
        if (detail.shift_id === null || detail.shift_id === undefined) detail.shift_id = '';
        if (detail.security_post_id === null || detail.security_post_id === undefined) detail.security_post_id = '';
        if (typeof detail.code_manual !== 'boolean') detail.code_manual = Boolean(detail.code);
    });
    props.form.cycle_length = props.form.details.length;
}

normalizeRows();

const unitShifts = computed(() => props.shifts.filter(
    (shift) => String(shift.unit_id) === String(props.form.unit_id)
));

const unitPosts = computed(() => props.posts.filter(
    (post) => String(post.unit_id) === String(props.form.unit_id)
));

const shiftOptions = computed(() => [
    { value: '', label: 'Pilih shift...' },
    ...unitShifts.value.map((shift) => ({
        value: String(shift.id),
        label: `${shift.label}${shift.time_label ? ' (' + shift.time_label + ')' : ''}`,
    })),
]);

const postOptions = computed(() => [
    { value: '', label: 'Pilih pos jaga...' },
    ...unitPosts.value.map((post) => ({
        value: String(post.id),
        label: post.label,
    })),
]);

const selectedUnitLabel = computed(
    () => props.units.find((unit) => String(unit.value) === String(props.form.unit_id))?.label ?? '-'
);

function shiftFor(row) {
    return unitShifts.value.find((item) => String(item.id) === String(row.shift_id));
}

function postFor(row) {
    return unitPosts.value.find((item) => String(item.id) === String(row.security_post_id));
}

function isDayOffRow(row) {
    const shift = shiftFor(row);
    return !!shift?.is_day_off || shift?.type === 'day_off';
}

function firstAlpha(value) {
    const parts = String(value || '').trim().split(/[\s\-\/]+/).filter(Boolean);
    for (const part of parts) {
        const clean = part.replace(/[^A-Za-z0-9]/g, '');
        if (clean) return clean[0].toUpperCase();
    }
    return 'X';
}

function normalizePostName(name) {
    let out = String(name || '').trim();
    out = out.replace(/^\s*pos\b[\s\-:]*/i, '');
    const unitName = String(selectedUnitLabel.value || '').trim();
    if (unitName && unitName !== '-') {
        out = out.split(unitName).join(' ');
    }
    out = out.replace(/\b(unit|ulp|uip|ultg|up2b|up3|uiw)\b/ig, ' ');
    return out.trim();
}

function generateCode(row) {
    const shift = shiftFor(row);
    if (!shift) return '';
    const shiftName = String(shift.name || shift.label || '');
    const lower = shiftName.toLowerCase();
    const dayOff = isDayOffRow(row) || ['lepas', 'libur', 'off'].some((w) => lower.includes(w));
    if (dayOff) return 'L';

    const post = postFor(row);
    if (!post) return '';
    const shiftLetter = firstAlpha(shiftName);
    const postLetter = firstAlpha(normalizePostName(post.name || post.label || ''));
    return (shiftLetter + postLetter).toUpperCase().slice(0, 2);
}

function maybeAutoCode(row) {
    if (row.code_manual && String(row.code || '').trim() !== '') return;
    const code = generateCode(row);
    if (!row.code_manual || String(row.code || '').trim() === '') {
        row.code = code;
        row.code_manual = false;
    }
}

function onCodeInput(row, value) {
    if (isDayOffRow(row)) {
        row.code = 'L';
        row.code_manual = false;
        return;
    }
    const normalized = String(value || '').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 2);
    row.code = normalized;
    row.code_manual = normalized !== '';
    if (!row.code_manual) maybeAutoCode(row);
}

function onShiftChange(row, value) {
    row.shift_id = value;
    if (isDayOffRow(row)) {
        row.security_post_id = '';
        row.code = 'L';
        row.code_manual = false;
        return;
    }
    maybeAutoCode(row);
}

function onPostChange(row, value) {
    row.security_post_id = value;
    maybeAutoCode(row);
}

function addDay() {
    if (props.isUsed) return;
    props.form.details.push(newRow(props.form.details.length + 1));
    normalizeRows();
}

function removeDay(index) {
    if (props.isUsed) return;
    if (props.form.details.length <= 1) return;
    props.form.details.splice(index, 1);
    normalizeRows();
}

const preview = computed(() => rows.value.map((row, index) => {
    const shift = shiftFor(row);
    const post = postFor(row);
    return {
        day: index + 1,
        code: row.code || '-',
        label: shift?.label ?? 'Belum dipilih',
        time: shift?.time_label ?? null,
        post: isDayOffRow(row) ? '-' : (post?.label ?? 'Belum dipilih'),
    };
}));

const selectedCount = computed(
    () => rows.value.filter((row) => row.shift_id !== '' && row.shift_id !== null).length
);

function hasUnavailableShift(row) {
    if (row.shift_id === '' || row.shift_id === null) return false;
    return !unitShifts.value.some((shift) => String(shift.id) === String(row.shift_id));
}

function hasUnavailablePost(row) {
    if (row.security_post_id === '' || row.security_post_id === null) return false;
    return !unitPosts.value.some((post) => String(post.id) === String(row.security_post_id));
}

watch(() => props.form.unit_id, (value, previous) => {
    if (previous === undefined || String(value) === String(previous)) return;
    rows.value.forEach((row) => {
        row.shift_id = '';
        row.security_post_id = '';
        row.code = '';
        row.code_manual = false;
    });
});

watch(rows, () => {
    props.form.cycle_length = rows.value.length;
    rows.value.forEach((row) => {
        if (isDayOffRow(row)) {
            row.security_post_id = '';
            if (row.code !== 'L') {
                row.code = 'L';
                row.code_manual = false;
            }
        }
        if (!row.code_manual && !row.code) maybeAutoCode(row);
    });
}, { deep: true, immediate: true });

watch(() => props.form.errors, (errors) => {
    if (!errors) return;
    const step1Keys = ['unit_id', 'name', 'description', 'is_active'];
    if (step1Keys.some((k) => errors[k])) { step.value = 1; return; }
    if (Object.keys(errors).some((k) => k === 'details' || k.startsWith('details.'))) { step.value = 2; }
}, { deep: true });

const canGoNext = computed(() => String(props.form.unit_id || '') !== '' && String(props.form.name || '').trim() !== '');

function nextStep() {
    if (!canGoNext.value) {
        step.value = 1;
        return;
    }
    normalizeRows();
    step.value = 2;
}

function prevStep() {
    step.value = 1;
}
</script>

<template>
    <div class="space-y-5">
        <div class="flex items-center gap-3">
            <button type="button" class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-xs font-medium" :class="step === 1 ? 'bg-blue-600 text-white' : 'bg-blue-50 text-blue-700'" @click="prevStep">
                <span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-white/20 text-[11px]">1</span>
                Info Pola
            </button>
            <div class="h-px w-8 bg-slate-200"></div>
            <button type="button" class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-xs font-medium" :class="step === 2 ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600'" @click="nextStep">
                <span class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-white/20 text-[11px]">2</span>
                Urutan Rotasi
            </button>
        </div>

        <div v-show="step === 1" class="space-y-5">
            <div class="grid gap-4 sm:grid-cols-3">
                <div>
                    <InputLabel value="Unit" :required="true" />
                    <SearchSelect
                        v-if="!isUsed"
                        v-model="form.unit_id"
                        :options="units"
                        placeholder="Pilih unit..."
                        search-placeholder="Cari unit..."
                    />
                    <TextInput v-else :model-value="selectedUnitLabel" disabled />
                    <InputError :messages="form.errors?.unit_id" />
                </div>

                <div>
                    <InputLabel value="Nama Pola" :required="true" />
                    <TextInput id="name" v-model="form.name" placeholder="Rotasi ULP..." />
                    <InputError :messages="form.errors?.name" />
                </div>

                <div>
                    <InputLabel value="Status" />
                    <Select
                        id="is_active"
                        :model-value="form.is_active ? '1' : '0'"
                        :options="statusOptions"
                        @update:model-value="form.is_active = $event === '1'"
                    />
                    <InputError :messages="form.errors?.is_active" />
                </div>

                <div class="sm:col-span-3">
                    <InputLabel value="Deskripsi" />
                    <textarea
                        id="description"
                        v-model="form.description"
                        rows="3"
                        placeholder="Keterangan singkat pola rotasi..."
                        class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500"
                    />
                    <InputError :messages="form.errors?.description" />
                </div>
            </div>

            <!-- <div class="rounded-md border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600">
                Jumlah hari rotasi dihitung otomatis dari urutan rotasi (langkah berikutnya). Saat ini: <span class="font-semibold text-slate-800">{{ cycleLength }} hari</span>.
            </div> -->
        </div>

        <div v-show="step === 2" class="space-y-5">
            <div v-if="isUsed" class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-700">
                Pola ini sudah digunakan oleh {{ periodMembersCount }} anggota periode dan
                {{ schedulesCount }} jadwal. Jumlah hari rotasi dan unit tidak dapat diubah.
                Perubahan detail hanya mengubah template, bukan jadwal yang sudah tersimpan.
            </div>

            <div class="rounded-lg border border-gray-200">
                <div class="flex flex-col gap-2 border-b border-gray-200 bg-gray-50/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-sm font-semibold text-gray-800">Urutan Rotasi</p>
                        <p class="mt-0.5 text-xs text-gray-500">
                            {{ selectedCount }} dari {{ cycleLength }} hari terisi. {{ unitShifts.length }} shift aktif dan {{ unitPosts.length }} pos jaga tersedia.
                        </p>
                    </div>
                    <div class="text-xs text-slate-500">Jumlah hari rotasi: <span class="font-semibold text-slate-800">{{ cycleLength }}</span> (otomatis)</div>
                </div>
                <InputError :messages="form.errors?.details" class="px-4 pt-2" />
                <InputError :messages="form.errors?.cycle_length" class="px-4 pt-1" />

                <div v-if="!form.unit_id" class="px-4 py-8 text-center text-sm text-gray-500">
                    Pilih unit terlebih dahulu pada langkah Info Pola.
                </div>

                <div v-else-if="unitShifts.length === 0" class="px-4 py-8 text-center text-sm text-gray-500">
                    Belum ada shift aktif pada unit ini.
                    <a href="/admin/shift/create" class="font-medium text-blue-600 hover:text-blue-700">Tambah shift terlebih dahulu.</a>
                </div>

                <div v-else class="divide-y divide-gray-100">
                    <div
                        v-for="(row, index) in rows"
                        :key="index"
                        class="grid gap-3 px-4 py-3 sm:grid-cols-[72px_96px_minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-start"
                    >
                        <div class="pt-2 text-sm font-medium text-gray-700">Hari {{ index + 1 }}</div>
                        <div>
                            <p class="mb-1 text-xs font-medium text-gray-500">Kode</p>
                            <TextInput
                                :model-value="row.code"
                                maxlength="2"
                                placeholder="PG"
                                class="uppercase"
                                @update:model-value="(v) => onCodeInput(row, v)"
                            />
                            <!-- <p class="mt-1 text-[11px] text-slate-400">Otomatis (bisa diubah)</p> -->
                            <InputError :messages="form.errors['details.' + index + '.code']" />
                        </div>
                        <div>
                            <p class="mb-1 text-xs font-medium text-gray-500">Shift</p>
                            <Select
                                :model-value="row.shift_id === null ? '' : String(row.shift_id)"
                                :options="shiftOptions"
                                @update:model-value="onShiftChange(row, $event)"
                            />
                            <p v-if="hasUnavailableShift(row)" class="mt-1 text-xs text-amber-600">Shift yang tersimpan sudah nonaktif atau tidak tersedia. Pilih shift aktif pengganti.</p>
                            <InputError :messages="form.errors['details.' + index + '.shift_id']" />
                            <InputError :messages="form.errors['details.' + index + '.day_order']" />
                        </div>
                        <div>
                            <p class="mb-1 text-xs font-medium text-gray-500">Pos Jaga</p>
                            <Select
                                :model-value="row.security_post_id === null ? '' : String(row.security_post_id)"
                                :options="postOptions"
                                :disabled="isDayOffRow(row)"
                                @update:model-value="onPostChange(row, $event)"
                            />
                            <p v-if="isDayOffRow(row)" class="mt-1 text-xs text-gray-500">Shift Libur: kode default L, pos dikosongkan.</p>
                            <p v-else-if="hasUnavailablePost(row)" class="mt-1 text-xs text-amber-600">Pos jaga yang tersimpan tidak tersedia. Pilih pos pengganti.</p>
                            <InputError :messages="form.errors['details.' + index + '.security_post_id']" />
                        </div>
                        <div class="pt-6">
                            <button
                                type="button"
                                class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-red-200 text-red-500 transition hover:bg-red-50 hover:text-red-700 disabled:cursor-not-allowed disabled:opacity-40"
                                :disabled="isUsed || rows.length <= 1"
                                title="Hapus hari"
                                aria-label="Hapus hari"
                                @click="removeDay(index)"
                            >
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true">
                                    <path fill-rule="evenodd" d="M8.75 1A2.75 2.75 0 0 0 6 3.75v.443c-.795.077-1.584.176-2.365.298a.75.75 0 1 0 .23 1.482l.149-.022 1.005 11.36A2.75 2.75 0 0 0 7.76 19.75h4.48a2.75 2.75 0 0 0 2.741-2.439l1.005-11.36.149.022a.75.75 0 0 0 .23-1.482A41.03 41.03 0 0 0 14 4.193V3.75A2.75 2.75 0 0 0 11.25 1h-2.5ZM10 4c.84 0 1.673.025 2.5.075V3.75c0-.69-.56-1.25-1.25-1.25h-2.5c-.69 0-1.25.56-1.25 1.25v.325C8.327 4.025 9.16 4 10 4ZM8.58 7.72a.75.75 0 0 0-1.5.06l.3 7.5a.75.75 0 1 0 1.5-.06l-.3-7.5Zm4.34.06a.75.75 0 1 0-1.5-.06l-.3 7.5a.75.75 0 1 0 1.5.06l.3-7.5Z" clip-rule="evenodd" />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="border-t border-gray-100 px-4 py-3">
                    <button
                        type="button"
                        class="inline-flex w-full items-center justify-center gap-2 rounded-md bg-blue-600 px-4 py-2.5 text-xs font-medium text-white transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                        :disabled="isUsed"
                        @click="addDay"
                    >
                        + Tambah Hari
                    </button>
                    <p v-if="isUsed" class="mt-2 text-[11px] text-amber-700">Tambah/hapus hari dikunci karena pola sudah digunakan.</p>
                </div>
            </div>

            <div class="rounded-lg border border-blue-100 bg-blue-50/50">
                <div class="border-b border-blue-100 px-4 py-3">
                    <p class="text-sm font-semibold text-gray-800">Preview Pola</p>
                    <p class="mt-0.5 text-xs text-gray-500">Urutan kode hari sesuai rotasi.</p>
                </div>
                <div class="px-4 py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <template v-for="(item, index) in preview" :key="item.day">
                            <span
                                class="inline-flex min-w-[2.25rem] items-center justify-center rounded-md border border-blue-200 bg-white px-2 py-1.5 text-xs font-semibold text-slate-700"
                                :title="`Hari ${item.day}: ${item.label}${item.post && item.post !== '-' ? ' - ' + item.post : ''}`"
                            >
                                {{ item.code || '-' }}
                            </span>
                            <span v-if="index < preview.length - 1" class="text-xs text-slate-300">-</span>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        <div class="flex items-center justify-between gap-2 border-t border-gray-100 pt-4">
            <div class="text-xs text-slate-500">Langkah {{ step }} dari 2</div>
            <div class="flex items-center gap-2">
                <slot name="cancel" />
                <button
                    v-if="step === 1"
                    type="button"
                    class="inline-flex items-center justify-center gap-2 rounded-md bg-blue-600 px-4 py-2 text-xs text-white transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
                    :disabled="!canGoNext"
                    @click="nextStep"
                >
                    Lanjut
                </button>
                <template v-else>
                    <button
                        type="button"
                        class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50"
                        @click="prevStep"
                    >
                        Kembali
                    </button>
                    <button
                        type="submit"
                        class="inline-flex items-center justify-center gap-2 rounded-md bg-blue-600 px-4 py-2 text-xs text-white transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="form.processing || rows.length < 1"
                    >
                        Simpan
                    </button>
                </template>
            </div>
        </div>
    </div>
</template>
