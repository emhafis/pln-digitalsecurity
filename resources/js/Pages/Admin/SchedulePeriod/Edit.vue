<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import { CheckIcon, ClipboardIcon, DocumentDuplicateIcon, MapPinIcon, PencilSquareIcon, PlusIcon, XMarkIcon } from '@heroicons/vue/24/outline';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import Card from '@/Components/Admin/Card.vue';
import Button from '@/Components/Admin/Button.vue';
import FlashMessage from '@/Components/Admin/FlashMessage.vue';
import InputLabel from '@/Components/Admin/InputLabel.vue';
import InputError from '@/Components/Admin/InputError.vue';
import TextInput from '@/Components/Admin/TextInput.vue';
import Select from '@/Components/Admin/Select.vue';
import SchedulePeriodForm from './Partials/SchedulePeriodForm.vue';

const props = defineProps({
    period: { type: Object, required: true },
    units: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    patterns: { type: Array, default: () => [] },
    securities: { type: Array, default: () => [] },
    previousPeriods: { type: Array, default: () => [] },
    today: { type: String, default: '' },
    shifts: { type: Array, default: () => [] },
    posts: { type: Array, default: () => [] },
    schedules: { type: Array, default: () => [] },
});

const isMatrixEditor = Boolean(props.period.has_schedules);
const initialDate = props.period.start_date || props.today || '';

const form = useForm(isMatrixEditor
    ? {
        unit_id: props.period.unit_id,
        security_team_id: props.period.security_team_id,
        month: Number(initialDate.slice(5, 7)) || 1,
        year: Number(initialDate.slice(0, 4)) || 2000,
        name: props.period.name ?? '',
        status: props.period.status ?? 'active',
    }
    : {
        unit_id: props.period.unit_id,
        security_team_id: props.period.security_team_id,
        month: Number(initialDate.slice(5, 7)) || 1,
        year: Number(initialDate.slice(0, 4)) || 2000,
        name: props.period.name,
        start_date: props.period.start_date,
        end_date: props.period.end_date,
        status: props.period.status,
        members: (props.period.members ?? []).map((member) => ({
            security_id: String(member.security_id),
            schedule_pattern_id: member.schedule_pattern_id ? String(member.schedule_pattern_id) : '',
            start_offset: Number(member.start_offset) || 0,
            rotation_day: (Number(member.start_offset) || 0) + 1,
        })),
    });

const monthOptions = [
    { value: 1, label: 'Januari' },
    { value: 2, label: 'Februari' },
    { value: 3, label: 'Maret' },
    { value: 4, label: 'April' },
    { value: 5, label: 'Mei' },
    { value: 6, label: 'Juni' },
    { value: 7, label: 'Juli' },
    { value: 8, label: 'Agustus' },
    { value: 9, label: 'September' },
    { value: 10, label: 'Oktober' },
    { value: 11, label: 'November' },
    { value: 12, label: 'Desember' },
];

const statusOptions = computed(() => {
    const options = [
        { value: 'active', label: 'Aktif' },
        { value: 'completed', label: 'Selesai' },
    ];

    if (props.period.status === 'draft') {
        options.unshift({ value: 'draft', label: 'Draft (lama)' });
    }

    return options;
});

const monthNames = monthOptions.map((item) => item.label);

function pad(value) {
    return String(value).padStart(2, '0');
}

const unitLabel = computed(() => props.period.unit_name
    || props.units.find((unit) => Number(unit.value) === Number(form.unit_id))?.label
    || '-');
const teamLabel = computed(() => props.period.team_name
    || props.teams.find((team) => Number(team.value) === Number(form.security_team_id))?.label
    || '-');

const matrixMembers = computed(() =>
    [...(props.period.members ?? [])]
        .map((member) => ({
            security_id: Number(member.security_id),
            full_name: member.full_name || '-',
            registration_number: member.registration_number || '',
        }))
        .sort((a, b) => a.full_name.localeCompare(b.full_name))
);

const dates = computed(() => {
    if (!isMatrixEditor || !props.period.start_date || !props.period.end_date) return [];

    const [sy, sm, sd] = props.period.start_date.split('-').map(Number);
    const [ey, em, ed] = props.period.end_date.split('-').map(Number);
    const cursor = new Date(sy, sm - 1, sd);
    const end = new Date(ey, em - 1, ed);
    const rows = [];
    let index = 0;

    while (cursor <= end) {
        const year = cursor.getFullYear();
        const month = cursor.getMonth() + 1;
        const day = cursor.getDate();
        const date = `${year}-${pad(month)}-${pad(day)}`;

        rows.push({
            date,
            day,
            index,
            label: `${pad(day)} ${monthNames[month - 1].slice(0, 3)}`,
            weekday: cursor.toLocaleDateString('id-ID', { weekday: 'short' }),
        });

        cursor.setDate(cursor.getDate() + 1);
        index += 1;
    }

    return rows;
});

const unitShifts = computed(() =>
    props.shifts.filter((shift) => Number(shift.unit_id) === Number(form.unit_id))
);

const unitPosts = computed(() =>
    props.posts.filter((post) => Number(post.unit_id) === Number(form.unit_id))
);

const cells = reactive({});
const validationError = ref('');
const confirmOpen = ref(false);

const selection = reactive({ securityId: null, start: null, end: null });
const copyBuffer = ref(null);
const drag = reactive({ active: false, securityId: null, anchor: null, moved: false });
const contextMenu = reactive({ open: false, x: 0, y: 0, securityId: null, dateIndex: null });
const contextMenuRef = ref(null);
const notice = reactive({ message: '', type: 'success' });
let noticeTimer = null;

const editor = reactive({
    open: false,
    securityId: null,
    date: '',
    memberName: '',
    shift_id: '',
    security_post_id: '',
    error: '',
});

function hydrateCells() {
    Object.keys(cells).forEach((key) => delete cells[key]);

    (props.schedules ?? []).forEach((row) => {
        if (!row?.security_id || !row?.date) return;
        if (row.shift_id === null || row.shift_id === undefined || row.shift_id === '') return;

        cells[cellKey(row.security_id, row.date)] = {
            shift_id: Number(row.shift_id),
            security_post_id: row.security_post_id !== null && row.security_post_id !== undefined && row.security_post_id !== ''
                ? Number(row.security_post_id)
                : null,
        };
    });
}

if (isMatrixEditor) {
    hydrateCells();
}

function cellKey(securityId, date) {
    return `${securityId}|${date}`;
}

function cellFor(securityId, date) {
    return cells[cellKey(securityId, date)] || null;
}

function shiftById(id) {
    return unitShifts.value.find((shift) => Number(shift.value) === Number(id)) || null;
}

function postById(id) {
    if (id === null || id === undefined || id === '') return null;

    return unitPosts.value.find((post) => Number(post.value) === Number(id)) || null;
}

function shiftCellClass(shift) {
    if (!shift) {
        return 'border-gray-200 bg-red-900 text-white hover:border-blue-200 hover:bg-blue-50 hover:text-blue-700';
    }

    switch (shift.name) {
        case 'Pagi': return 'border-blue-200 bg-blue-50 text-blue-800 hover:bg-blue-100';
        case 'Siang': return 'border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100';
        case 'Malam': return 'border-indigo-200 bg-indigo-50 text-indigo-800 hover:bg-indigo-100';
        case 'Stand By': return 'border-violet-200 bg-violet-50 text-violet-800 hover:bg-violet-100';
        case 'Lepas Dinas': return 'border-gray-200 bg-gray-100 text-gray-600 hover:bg-gray-200';
        default: return 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100';
    }
}

function shiftChipClass(shift) {
    if (!shift) return 'bg-gray-100 text-gray-500';

    switch (shift.name) {
        case 'Pagi': return 'bg-blue-100 text-blue-700';
        case 'Siang': return 'bg-amber-100 text-amber-700';
        case 'Malam': return 'bg-indigo-100 text-indigo-700';
        case 'Stand By': return 'bg-violet-100 text-violet-700';
        case 'Lepas Dinas': return 'bg-gray-200 text-gray-700';
        default: return 'bg-slate-100 text-slate-700';
    }
}

function shiftCode(shift) {
    return shift?.code || shift?.name?.slice(0, 1) || '?';
}

function shiftPalette() {
    return {
        idle: 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 hover:bg-gray-50',
        active: 'border-emerald-500 bg-emerald-50 text-emerald-900 ring-2 ring-emerald-500/30',
        badge: 'bg-gray-100 text-gray-600',
        check: 'text-emerald-600',
    };
}

function shiftOptionClass(shift) {
    const palette = shiftPalette(shift);

    return Number(editor.shift_id) === Number(shift.value) ? palette.active : palette.idle;
}

const totalCellCount = computed(() => matrixMembers.value.length * dates.value.length);
const filledCellCount = computed(() => {
    let count = 0;

    matrixMembers.value.forEach((member) => {
        dates.value.forEach((date) => {
            if (cellFor(member.security_id, date.date)?.shift_id) count += 1;
        });
    });

    return count;
});
const incompleteCellCount = computed(() => totalCellCount.value - filledCellCount.value);

function showNotice(message, type = 'success') {
    if (noticeTimer) clearTimeout(noticeTimer);
    notice.message = message;
    notice.type = type;
    noticeTimer = setTimeout(() => { notice.message = ''; }, 2600);
}

function clearSelectionState() {
    selection.securityId = null;
    selection.start = null;
    selection.end = null;
    copyBuffer.value = null;
}

function hasSelection() {
    return selection.securityId !== null && selection.start !== null && selection.end !== null;
}

function selectionFrom() { return Math.min(selection.start, selection.end); }
function selectionTo() { return Math.max(selection.start, selection.end); }

function isCellSelected(member, date) {
    if (!hasSelection() || selection.securityId !== member.security_id) return false;

    return date.index >= selectionFrom() && date.index <= selectionTo();
}

function onCellMouseDown(event, member, date) {
    if (event.button !== 0) return;

    drag.active = true;
    drag.securityId = member.security_id;
    drag.anchor = date.index;
    drag.moved = false;
    selection.securityId = member.security_id;
    selection.start = date.index;
    selection.end = date.index;
    event.preventDefault();
    event.currentTarget?.focus?.({ preventScroll: true });
}

function onCellMouseEnter(member, date) {
    if (!drag.active || drag.securityId !== member.security_id) return;

    if (date.index !== drag.anchor) drag.moved = true;
    selection.securityId = member.security_id;
    selection.start = drag.anchor;
    selection.end = date.index;
}

function onCellMouseUp(event, member, date) {
    if (!drag.active || drag.securityId !== member.security_id) return;

    const wasDrag = drag.moved || selection.start !== selection.end;
    const sameCell = drag.anchor === date.index;
    drag.active = false;

    if (!wasDrag && sameCell) openEditor(member, date);
}

function onCellClick(event, member, date) {
    if (event.detail === 0) {
        selection.securityId = member.security_id;
        selection.start = date.index;
        selection.end = date.index;
        openEditor(member, date);
    }
}

function handleGlobalMouseUp() { drag.active = false; }

function copySelection() {
    if (!hasSelection()) return false;

    const securityId = selection.securityId;
    const from = selectionFrom();
    const to = selectionTo();
    const items = [];

    for (let index = from; index <= to; index += 1) {
        const date = dates.value[index];
        const cell = cells[cellKey(securityId, date.date)];

        if (!cell?.shift_id) {
            showNotice('Rentang yang dipilih masih memiliki jadwal kosong.', 'warning');
            return true;
        }

        const shift = shiftById(cell.shift_id);

        if (shift?.type === 'day_off') {
            items.push({ shift_id: Number(cell.shift_id), security_post_id: null });
        } else if (!cell.security_post_id) {
            showNotice('Ada shift kerja tanpa pos jaga pada rentang tersebut.', 'warning');
            return true;
        } else {
            items.push({ shift_id: Number(cell.shift_id), security_post_id: Number(cell.security_post_id) });
        }
    }

    copyBuffer.value = { sourceSecurityId: securityId, from, to, items };
    showNotice(`${items.length} jadwal berhasil disalin.`);

    return true;
}

function pasteSelection() {
    if (!copyBuffer.value || !hasSelection()) return false;

    const targetSecurityId = selection.securityId;
    const targetStart = selectionFrom();
    const items = copyBuffer.value.items;
    const availableCount = dates.value.length - targetStart;
    const applyCount = Math.min(items.length, availableCount);

    if (applyCount <= 0) {
        showNotice('Tidak ada tanggal tersedia untuk menempel jadwal.', 'warning');
        return true;
    }

    const targetEnd = targetStart + applyCount - 1;
    let filledTargets = 0;

    for (let index = targetStart; index <= targetEnd; index += 1) {
        const date = dates.value[index];
        if (cells[cellKey(targetSecurityId, date.date)]?.shift_id) filledTargets += 1;
    }

    if (filledTargets > 0) {
        const confirmed = window.confirm(`Ada ${filledTargets} jadwal pada rentang tujuan yang sudah terisi. Timpa jadwal tersebut?`);
        if (!confirmed) return true;
    }

    for (let index = targetStart; index <= targetEnd; index += 1) {
        const date = dates.value[index];
        const item = items[index - targetStart];
        cells[cellKey(targetSecurityId, date.date)] = { shift_id: item.shift_id, security_post_id: item.security_post_id };
    }

    selection.start = targetStart;
    selection.end = targetEnd;

    if (applyCount < items.length) {
        showNotice(`${applyCount} dari ${items.length} jadwal berhasil ditempel. Sisa ${items.length - applyCount} jadwal tidak diterapkan karena batas akhir periode.`);
    } else {
        showNotice(`${applyCount} jadwal berhasil ditempel.`);
    }

    return true;
}

function openContextMenu(event, member, date) {
    if (editor.open || confirmOpen.value) return;
    event.preventDefault();
    const margin = 8;
    const width = 196;
    const height = 100;
    contextMenu.securityId = member.security_id;
    contextMenu.dateIndex = date.index;
    contextMenu.x = Math.max(margin, Math.min(event.clientX, window.innerWidth - width - margin));
    contextMenu.y = Math.max(margin, Math.min(event.clientY, window.innerHeight - height - margin));
    contextMenu.open = true;
}

function closeContextMenu() { contextMenu.open = false; }
function canCopyFromMenu() { return hasSelection(); }
function canPasteFromMenu() { return Boolean(copyBuffer.value?.items?.length); }
function contextCopy() { closeContextMenu(); copySelection(); }
function contextPaste() {
    if (!contextMenu.open) return;
    const securityId = contextMenu.securityId;
    const index = contextMenu.dateIndex;
    closeContextMenu();
    if (securityId === null || index === null) return;
    selection.securityId = securityId;
    selection.start = index;
    selection.end = index;
    pasteSelection();
}

function handlePointerDown(event) {
    if (!contextMenu.open) return;
    if (contextMenuRef.value && contextMenuRef.value.contains(event.target)) return;
    closeContextMenu();
}

function isEditableElement(element) {
    if (!element) return false;
    const tag = element.tagName;

    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || element.isContentEditable || element.getAttribute('role') === 'combobox';
}

function handleKeydown(event) {
    if (event.key === 'Escape' && contextMenu.open) { closeContextMenu(); return; }
    if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
    if (editor.open || confirmOpen.value) return;
    if (isEditableElement(document.activeElement)) return;

    const key = event.key.toLowerCase();
    if (key === 'c') { if (copySelection()) event.preventDefault(); }
    else if (key === 'v') { if (pasteSelection()) event.preventDefault(); }
}

onMounted(() => {
    if (!isMatrixEditor) return;
    window.addEventListener('keydown', handleKeydown);
    window.addEventListener('mouseup', handleGlobalMouseUp);
    document.addEventListener('pointerdown', handlePointerDown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
    window.removeEventListener('mouseup', handleGlobalMouseUp);
    document.removeEventListener('pointerdown', handlePointerDown);
    if (noticeTimer) clearTimeout(noticeTimer);
});

function openEditor(member, date) {
    const existing = cellFor(member.security_id, date.date);
    editor.open = true;
    editor.securityId = member.security_id;
    editor.date = date.date;
    editor.memberName = member.full_name;
    editor.shift_id = existing?.shift_id ? String(existing.shift_id) : '';
    editor.security_post_id = existing?.security_post_id ? String(existing.security_post_id) : '';
    editor.error = '';
}

const editorShift = computed(() => unitShifts.value.find((shift) => Number(shift.value) === Number(editor.shift_id)) || null);
const editorIsDayOff = computed(() => editorShift.value?.type === 'day_off');
const editorPostOptions = computed(() => unitPosts.value.map((post) => ({ value: String(post.value), label: post.label, post_code: post.post_code })));

function selectShift(id) {
    editor.shift_id = String(id);

    if (editorShift.value?.type === 'day_off') {
        editor.security_post_id = '';
        saveCell();
    }
}

function selectPost(value) {
    editor.security_post_id = String(value);
    saveCell();
}

function saveCell() {
    editor.error = '';

    if (!editor.shift_id) { editor.error = 'Pilih shift terlebih dahulu.'; return; }
    if (!editorIsDayOff.value && !editor.security_post_id) { editor.error = 'Pos jaga wajib dipilih untuk shift kerja.'; return; }

    cells[cellKey(editor.securityId, editor.date)] = {
        shift_id: Number(editor.shift_id),
        security_post_id: editorIsDayOff.value ? null : Number(editor.security_post_id),
    };
    editor.open = false;
}

function clearCell() {
    delete cells[cellKey(editor.securityId, editor.date)];
    editor.open = false;
}

function closeEditor() { editor.open = false; }

function buildScheduleRows() {
    const rows = [];

    matrixMembers.value.forEach((member) => {
        dates.value.forEach((date) => {
            const cell = cellFor(member.security_id, date.date);
            if (!cell?.shift_id) return;

            rows.push({
                security_id: member.security_id,
                date: date.date,
                shift_id: Number(cell.shift_id),
                security_post_id: cell.security_post_id ? Number(cell.security_post_id) : null,
            });
        });
    });

    return rows;
}

function validateBeforeSubmit() {
    validationError.value = '';

    if (matrixMembers.value.length === 0) { validationError.value = 'Periode ini tidak memiliki anggota.'; return false; }
    if (totalCellCount.value === 0) { validationError.value = 'Tidak ada jadwal yang dapat diisi.'; return false; }
    if (filledCellCount.value !== totalCellCount.value) {
        validationError.value = `Masih ada ${incompleteCellCount.value} jadwal yang belum diisi.`;
        return false;
    }

    return true;
}

function requestSubmit() {
    if (!validateBeforeSubmit()) return;
    confirmOpen.value = true;
}

function submitMatrix() {
    confirmOpen.value = false;

    form
        .transform((data) => ({
            unit_id: Number(data.unit_id),
            security_team_id: data.security_team_id ? Number(data.security_team_id) : null,
            month: Number(data.month),
            year: Number(data.year),
            name: data.name,
            status: data.status,
            schedules: buildScheduleRows(),
        }))
        .put(`/admin/schedule-period/${props.period.id}`, { preserveScroll: true });
}

function submitRotation() {
    form.transform((data) => ({
        ...data,
        members: (data.members ?? []).map((member) => ({
            security_id: member.security_id ? Number(member.security_id) : null,
            schedule_pattern_id: member.schedule_pattern_id ? Number(member.schedule_pattern_id) : null,
            start_offset: Number(member.start_offset) || 0,
        })),
    })).put(`/admin/schedule-period/${props.period.id}`);
}

function onSubmit() {
    if (isMatrixEditor) {
        requestSubmit();

        return;
    }

    submitRotation();
}
</script>
<template>
    <AdminLayout title="Edit Penjadwalan">
        <div class="space-y-6">
            <PageHeader
                section="Pengaturan"
                :title="isMatrixEditor ? 'Edit Jadwal' : 'Penjadwalan'"
                :description="isMatrixEditor ? 'Perbarui jadwal periode ini. Perubahan disimpan langsung ke periode yang sama.' : ''"
                :breadcrumb="[
                    { label: 'Penjadwalan', href: '/admin/schedule-period' },
                    { label: 'Detail', href: `/admin/schedule-period/${props.period.id}` },
                    { label: 'Edit' },
                ]"
            />

            <FlashMessage />

            <Card>
                <form @submit.prevent="onSubmit">
                    <template v-if="isMatrixEditor">
                        <div class="space-y-5">
                            <div class="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <InputLabel value="Unit" :required="true" />
                                    <TextInput :model-value="unitLabel" disabled />
                                    <p class="mt-1 text-[11px] text-gray-400">Unit dikunci karena periode sudah memiliki jadwal.</p>
                                </div>
                                <div>
                                    <InputLabel value="Regu" :required="true" />
                                    <TextInput :model-value="teamLabel" disabled />
                                    <p class="mt-1 text-[11px] text-gray-400">Regu dikunci karena periode sudah memiliki jadwal.</p>
                                </div>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <div>
                                    <InputLabel value="Bulan" :required="true" />
                                    <Select :model-value="String(form.month)" :options="monthOptions.map((item) => ({ value: String(item.value), label: item.label }))" disabled />
                                </div>
                                <div>
                                    <InputLabel value="Tahun" :required="true" />
                                    <TextInput :model-value="form.year" type="number" disabled />
                                </div>
                                <div>
                                    <InputLabel value="Status" :required="true" />
                                    <Select v-model="form.status" :options="statusOptions" />
                                    <InputError :messages="form.errors?.status" />
                                </div>
                                <div>
                                    <InputLabel value="Nama Periode" :required="true" />
                                    <TextInput v-model="form.name" />
                                    <InputError :messages="form.errors?.name" />
                                </div>
                            </div>

                            <div class="rounded-md border border-blue-100 bg-blue-50/50 px-4 py-3 text-xs text-blue-800">
                                Periode: {{ props.period.start_date }} s/d {{ props.period.end_date }}.
                                Perubahan hanya diterapkan pada jadwal yang diubah.
                            </div>

                            <div v-if="matrixMembers.length === 0" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                                Periode ini tidak memiliki anggota.
                            </div>

                            <template v-else>
                                <div class="flex flex-wrap items-center gap-2 text-xs">
                                    <span class="rounded-full bg-gray-100 px-3 py-1 text-gray-700">{{ matrixMembers.length }} Satpam</span>
                                    <span class="rounded-full bg-gray-100 px-3 py-1 text-gray-700">{{ dates.length }} Hari</span>
                                    <span class="rounded-full px-3 py-1" :class="incompleteCellCount === 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'">
                                        Terisi {{ filledCellCount }} / {{ totalCellCount }}
                                    </span>
                                    <span v-if="incompleteCellCount > 0" class="rounded-full bg-amber-100 px-3 py-1 text-amber-700">Belum diisi {{ incompleteCellCount }}</span>
                                </div>

                                <p class="text-[11px] text-gray-400">Tarik mouse pada satu kolom Satpam untuk memilih beberapa tanggal, lalu tekan Ctrl+C untuk menyalin dan Ctrl+V untuk menempel.</p>

                                <InputError :messages="form.errors?.schedules" />
                                <div v-if="validationError" class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">{{ validationError }}</div>

                                <div class="overflow-auto rounded-lg border border-gray-200" style="max-height: 70vh">
                                    <table class="min-w-max w-full select-none border-separate border-spacing-0 text-xs">
                                        <thead>
                                            <tr>
                                                <th class="sticky left-0 top-0 z-30 min-w-[132px] border-b border-r border-gray-200 bg-gray-50 px-4 py-3 text-left font-semibold text-gray-700">Tanggal</th>
                                                <th v-for="member in matrixMembers" :key="member.security_id" class="sticky top-0 z-20 min-w-[168px] border-b border-r border-gray-200 bg-gray-50 px-3 py-3 text-left font-semibold text-gray-700 last:border-r-0">
                                                    <span class="block truncate" :title="member.full_name">{{ member.full_name }}</span>
                                                    <span v-if="member.registration_number" class="block truncate text-[11px] font-normal text-gray-500">{{ member.registration_number }}</span>
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr v-for="date in dates" :key="date.date" class="group">
                                                <td class="sticky left-0 z-10 whitespace-nowrap border-b border-r border-gray-200 bg-white px-4 py-2.5 group-last:border-b-0">
                                                    <span class="block text-sm font-semibold text-gray-700">{{ date.label }}</span>
                                                    <span class="block text-[11px] text-gray-400">{{ date.weekday }}</span>
                                                </td>
                                                <td
                                                    v-for="member in matrixMembers"
                                                    :key="member.security_id + '-' + date.date"
                                                    class="relative min-w-[168px] border-b border-r border-gray-100 bg-white px-2 py-2 align-middle group-last:border-b-0 last:border-r-0"
                                                    @contextmenu.prevent="openContextMenu($event, member, date)"
                                                >
                                                    <span v-if="isCellSelected(member, date)" class="pointer-events-none absolute inset-0 z-10 bg-blue-400/15"></span>
                                                    <button
                                                        type="button"
                                                        class="group/cell flex min-h-[56px] w-full items-center rounded-lg border px-3 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-1"
                                                        :class="shiftCellClass(shiftById(cellFor(member.security_id, date.date)?.shift_id))"
                                                        @mousedown="onCellMouseDown($event, member, date)"
                                                        @mouseenter="onCellMouseEnter(member, date)"
                                                        @mouseup="onCellMouseUp($event, member, date)"
                                                        @click="onCellClick($event, member, date)"
                                                        :title="cellFor(member.security_id, date.date)?.shift_id ? 'Ubah jadwal' : 'Pilih jadwal'"
                                                    >
                                                        <template v-if="cellFor(member.security_id, date.date)?.shift_id">
                                                            <span class="min-w-0 flex-1">
                                                                <span class="flex items-center gap-2">
                                                                    <span class="inline-flex shrink-0 items-center rounded-md px-2 py-0.5 text-[10px] font-semibold" :class="shiftChipClass(shiftById(cellFor(member.security_id, date.date).shift_id))">
                                                                        {{ shiftById(cellFor(member.security_id, date.date).shift_id)?.name }}
                                                                    </span>
                                                                </span>
                                                                <span v-if="cellFor(member.security_id, date.date).security_post_id && shiftById(cellFor(member.security_id, date.date).shift_id)?.type !== 'day_off'" class="mt-1 flex items-start gap-1 text-[11px] text-gray-500" :title="postById(cellFor(member.security_id, date.date).security_post_id)?.label ?? postById(cellFor(member.security_id, date.date).security_post_id)?.name">
                                                                    <span class="min-w-0 truncate">{{ postById(cellFor(member.security_id, date.date).security_post_id)?.label ?? postById(cellFor(member.security_id, date.date).security_post_id)?.name }}</span>
                                                                </span>
                                                                <span v-else-if="shiftById(cellFor(member.security_id, date.date).shift_id)?.type !== 'day_off'" class="mt-1 flex items-center gap-1 text-[11px] text-gray-400">
                                                                    <MapPinIcon class="h-3 w-3 shrink-0" />
                                                                    <span class="truncate">Pos belum dipilih</span>
                                                                </span>
                                                            </span>
                                                            <PencilSquareIcon class="ml-2 h-4 w-4 shrink-0 text-gray-400 opacity-0 transition group-hover/cell:opacity-100 group-focus-visible/cell:opacity-100" />
                                                        </template>
                                                        <template v-else>
                                                            <span class="flex w-full items-center justify-center gap-2 text-[11px] font-medium">
                                                                <PlusIcon class="h-4 w-4" />
                                                            </span>
                                                        </template>
                                                    </button>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </template>

                            <div class="flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                                <p class="text-xs text-gray-500">Simpan perubahan jadwal periode ini. Hanya jadwal yang berubah yang akan diperbarui.</p>
                                <div class="flex justify-end gap-2">
                                    <Link :href="`/admin/schedule-period/${props.period.id}`" class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50">Batal</Link>
                                    <Button type="submit" :disabled="form.processing || matrixMembers.length === 0 || incompleteCellCount > 0">
                                        {{ form.processing ? 'Menyimpan...' : 'Simpan Perubahan' }}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    </template>

                    <template v-else>
                        <SchedulePeriodForm
                            :form="form"
                            :units="units"
                            :teams="teams"
                            :patterns="patterns"
                            :securities="securities"
                            :previous-periods="previousPeriods"
                            :today="today"
                            :is-edit="true"
                            :has-schedules="Boolean(period.has_schedules)"
                        />

                        <div class="mt-5 flex justify-end gap-2 border-t border-gray-100 pt-4">
                            <Link
                                :href="`/admin/schedule-period/${props.period.id}`"
                                class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gray-400 focus-visible:ring-offset-2"
                            >
                                Batal
                            </Link>
                            <Button :disabled="form.processing" type="submit">
                                Simpan Perubahan
                            </Button>
                        </div>
                    </template>
                </form>
            </Card>
        </div>

        <div v-if="isMatrixEditor && editor.open" class="fixed inset-0 z-50 flex items-center justify-center px-4">
            <div class="absolute inset-0 bg-gray-900/50" @click="closeEditor"></div>
            <div class="relative z-10 w-full max-w-lg rounded-lg bg-white shadow-xl">
                <div class="border-b border-gray-100 px-5 pb-4 pt-5">
                    <button type="button" class="absolute right-3 top-3 inline-flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500" aria-label="Tutup" @click="closeEditor">
                        <XMarkIcon class="h-4 w-4" />
                    </button>
                    <h3 class="pr-8 text-sm font-semibold text-gray-800">Pilih Jadwal</h3>
                    <p class="mt-1 text-xs text-gray-500">Atur shift dan pos jaga untuk satpam pada tanggal terpilih.</p>
                    <div class="mt-3 grid gap-2 sm:grid-cols-2">
                        <div class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2">
                            <p class="text-[11px] text-gray-500">Satpam</p>
                            <p class="mt-0.5 text-xs font-semibold text-gray-800">{{ editor.memberName }}</p>
                        </div>
                        <div class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2">
                            <p class="text-[11px] text-gray-500">Tanggal</p>
                            <p class="mt-0.5 text-xs font-semibold text-gray-800">{{ editor.date }}</p>
                        </div>
                    </div>
                </div>

                <div class="space-y-4 px-5 py-4">
                    <div>
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <InputLabel value="Shift" :required="true" />
                            <span class="text-[11px] text-gray-400">Pilih satu shift</span>
                        </div>
                        <div v-if="unitShifts.length" class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            <button v-for="shift in unitShifts" :key="shift.value" type="button" class="flex flex-col gap-1 rounded-lg border px-3 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-1" :class="shiftOptionClass(shift)" @click="selectShift(shift.value)">
                                <span class="flex items-center justify-between gap-2">
                                    <span class="truncate text-xs font-semibold">{{ shift.name }}</span>
                                    <CheckIcon v-if="Number(editor.shift_id) === Number(shift.value)" class="h-4 w-4 shrink-0" :class="shiftPalette(shift).check" />
                                    <span v-else class="inline-flex shrink-0 items-center rounded px-1.5 py-0.5 text-[10px] font-semibold" :class="shiftPalette(shift).badge">{{ shiftCode(shift) }}</span>
                                </span>
                                <span v-if="shift.start_time || shift.end_time" class="truncate text-[11px] opacity-80">
                                    {{ shift.start_time || '--:--' }} - {{ shift.end_time || '--:--' }}<template v-if="shift.end_day_offset"> (+1)</template>
                                </span>
                                <span v-else class="truncate text-[11px] opacity-80">{{ shift.type === 'day_off' ? 'Tanpa pos jaga' : 'Shift kerja' }}</span>
                            </button>
                        </div>
                        <p v-else class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">Belum ada shift aktif untuk unit ini.</p>
                    </div>

                    <div v-if="editorIsDayOff" class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-600">Lepas Dinas tidak memerlukan pos jaga. Jadwal tersimpan otomatis saat shift ini dipilih.</div>
                    <div v-else-if="editor.shift_id">
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <InputLabel value="Pos Jaga" :required="true" />
                            <span class="text-[11px] text-gray-400">Pilih satu pos</span>
                        </div>
                        <div v-if="editorPostOptions.length" class="max-h-56 overflow-y-auto rounded-lg border border-gray-200 bg-white">
                            <button v-for="post in editorPostOptions" :key="post.value" type="button" class="flex w-full items-center justify-between gap-3 border-b border-gray-100 px-3 py-2.5 text-left transition last:border-b-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-blue-500" :class="editor.security_post_id === post.value ? 'bg-blue-50' : 'bg-white hover:bg-gray-50'" @click="selectPost(post.value)">
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-xs font-medium" :class="editor.security_post_id === post.value ? 'text-blue-900' : 'text-gray-700'">{{ post.label }}</span>
                                    <span v-if="post.post_code" class="block truncate text-[11px] text-gray-500">{{ post.post_code }}</span>
                                </span>
                                <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full border" :class="editor.security_post_id === post.value ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-300 text-transparent'">
                                    <CheckIcon class="h-3.5 w-3.5" />
                                </span>
                            </button>
                        </div>
                        <p v-else class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">Belum ada pos jaga untuk unit ini.</p>
                        <p class="mt-1.5 text-[11px] text-gray-500">Pos jaga wajib dipilih. Jadwal tersimpan otomatis setelah pos jaga dipilih.</p>
                    </div>
                    <div v-else class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-500">Pilih shift kerja terlebih dahulu untuk memilih pos jaga.</div>
                    <div v-if="editor.error" class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">{{ editor.error }}</div>
                </div>

                <div class="flex items-center justify-between gap-2 border-t border-gray-100 px-5 pb-5 pt-4">
                    <button v-if="cellFor(editor.securityId, editor.date)" type="button" class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 transition hover:bg-red-100" @click="clearCell">Kosongkan</button>
                    <button type="button" class="ml-auto rounded-md border border-gray-300 bg-white px-3 py-2 text-xs text-gray-700 transition hover:bg-gray-50" @click="closeEditor">Tutup</button>
                </div>
            </div>
        </div>

        <div v-if="isMatrixEditor && confirmOpen" class="fixed inset-0 z-50 flex items-center justify-center px-4">
            <div class="absolute inset-0 bg-gray-900/50" @click="confirmOpen = false"></div>
            <div class="relative z-10 w-full max-w-md rounded-lg bg-white p-5 shadow-xl">
                <h3 class="text-sm font-semibold text-gray-800">Konfirmasi Simpan</h3>
                <p class="mt-2 text-xs text-gray-600">Simpan perubahan jadwal pada periode ini? Hanya jadwal yang diubah yang akan diperbarui.</p>
                <ul class="mt-3 space-y-1 rounded-md bg-gray-50 px-3 py-2 text-xs text-gray-600">
                    <li>Regu: {{ teamLabel }}</li>
                    <li>Periode: {{ props.period.start_date }} s/d {{ props.period.end_date }}</li>
                    <li>Anggota: {{ matrixMembers.length }} · Jadwal: {{ totalCellCount }}</li>
                </ul>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="rounded-md border border-gray-300 bg-white px-3 py-2 text-xs text-gray-700 transition hover:bg-gray-50" @click="confirmOpen = false">Batal</button>
                    <button type="button" class="rounded-md bg-emerald-600 px-3 py-2 text-xs text-white transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60" :disabled="form.processing" @click="submitMatrix">
                        {{ form.processing ? 'Menyimpan...' : 'Simpan' }}
                    </button>
                </div>
            </div>
        </div>

        <div v-if="isMatrixEditor && notice.message" class="fixed bottom-5 right-5 z-[60] max-w-xs rounded-lg px-4 py-2 text-xs font-medium text-white shadow-lg" :class="notice.type === 'warning' ? 'bg-red-600' : 'bg-gray-900'">
            {{ notice.message }}
        </div>

        <div v-if="isMatrixEditor && contextMenu.open" ref="contextMenuRef" class="fixed z-[70] w-48 overflow-hidden rounded-lg border border-gray-200 bg-white py-1 shadow-xl" :style="{ left: contextMenu.x + 'px', top: contextMenu.y + 'px' }" @contextmenu.prevent>
            <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-left text-xs transition" :class="canCopyFromMenu() ? 'text-gray-700 hover:bg-gray-50' : 'cursor-not-allowed text-gray-300'" :disabled="!canCopyFromMenu()" @click="contextCopy">
                <DocumentDuplicateIcon class="h-4 w-4 shrink-0" />
                <span class="flex-1">Copy</span>
                <span class="text-[10px] text-gray-400">Ctrl+C</span>
            </button>
            <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-left text-xs transition" :class="canPasteFromMenu() ? 'text-gray-700 hover:bg-gray-50' : 'cursor-not-allowed text-gray-300'" :disabled="!canPasteFromMenu()" @click="contextPaste">
                <ClipboardIcon class="h-4 w-4 shrink-0" />
                <span class="flex-1">Paste</span>
                <span class="text-[10px] text-gray-400">Ctrl+V</span>
            </button>
        </div>
    </AdminLayout>
</template>


