<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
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
import SearchSelect from '@/Components/Admin/SearchSelect.vue';
import Select from '@/Components/Admin/Select.vue';

const props = defineProps({
    units: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    shifts: { type: Array, default: () => [] },
    posts: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    today: { type: String, default: '' },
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

const monthNames = monthOptions.map((item) => item.label);

const form = useForm({
    unit_id: props.filters.unit_id || (props.units.length === 1 ? props.units[0].value : null),
    security_team_id: null,
    month: Number(props.filters.month) || 1,
    year: Number(props.filters.year) || new Date().getFullYear(),
    name: '',
});

const cells = reactive({});
const validationError = ref('');
const confirmOpen = ref(false);

const selection = reactive({
    securityId: null,
    start: null,
    end: null,
});

const copyBuffer = ref(null);
const drag = reactive({
    active: false,
    securityId: null,
    anchor: null,
    moved: false,
});

const contextMenu = reactive({
    open: false,
    x: 0,
    y: 0,
    securityId: null,
    dateIndex: null,
});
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

function pad(value) {
    return String(value).padStart(2, '0');
}

function daysInMonth(year, month) {
    if (month === 2) {
        const leap = (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;

        return leap ? 29 : 28;
    }

    return [4, 6, 9, 11].includes(month) ? 30 : 31;
}

const startDate = computed(() => `${form.year}-${pad(form.month)}-01`);
const endDate = computed(() => `${form.year}-${pad(form.month)}-${pad(daysInMonth(Number(form.year), Number(form.month)))}`);

const dates = computed(() => {
    const total = daysInMonth(Number(form.year), Number(form.month));

    return Array.from({ length: total }, (_, index) => {
        const day = index + 1;
        const date = `${form.year}-${pad(form.month)}-${pad(day)}`;
        const weekday = new Date(`${date}T00:00:00`).toLocaleDateString('id-ID', { weekday: 'short' });

        return {
            date,
            day,
            label: `${pad(day)} ${monthNames[Number(form.month) - 1].slice(0, 3)}`,
            weekday,
        };
    });
});

const unitTeams = computed(() =>
    props.teams.filter((team) => Number(team.unit_id) === Number(form.unit_id))
);

const activeTeams = computed(() => unitTeams.value.filter((team) => team.is_active));

const teamOptions = computed(() => [
    { value: '', label: 'Pilih regu...' },
    ...activeTeams.value.map((team) => ({ value: Number(team.value), label: team.label })),
]);

const selectedTeam = computed(() =>
    activeTeams.value.find((team) => Number(team.value) === Number(form.security_team_id)) || null
);

const unitShifts = computed(() =>
    props.shifts.filter((shift) => Number(shift.unit_id) === Number(form.unit_id))
);

const unitPosts = computed(() =>
    props.posts.filter((post) => Number(post.unit_id) === Number(form.unit_id))
);

function isActiveMembership(membership, date) {
    if (!date) return false;
    if (membership.joined_at && membership.joined_at > date) return false;

    return !membership.left_at || membership.left_at >= date;
}

const teamMembers = computed(() => {
    if (!selectedTeam.value) return [];

    const map = new Map();

    (selectedTeam.value.memberships || []).forEach((membership) => {
        const securityId = Number(membership.security_id);

        if (!securityId || !isActiveMembership(membership, startDate.value) || map.has(securityId)) {
            return;
        }

        map.set(securityId, {
            security_id: securityId,
            full_name: membership.full_name || '-',
            registration_number: membership.registration_number || '',
        });
    });

    return Array.from(map.values()).sort((a, b) => a.full_name.localeCompare(b.full_name));
});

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
        case 'Pagi':
            return 'border-blue-200 bg-blue-50 text-blue-800 hover:bg-blue-100';
        case 'Siang':
            return 'border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100';
        case 'Malam':
            return 'border-indigo-200 bg-indigo-50 text-indigo-800 hover:bg-indigo-100';
        case 'Stand By':
            return 'border-violet-200 bg-violet-50 text-violet-800 hover:bg-violet-100';
        case 'Lepas Dinas':
            return 'border-gray-200 bg-gray-100 text-gray-600 hover:bg-gray-200';
        default:
            return 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100';
    }
}

function shiftChipClass(shift) {
    if (!shift) {
        return 'bg-gray-100 text-gray-500';
    }

    switch (shift.name) {
        case 'Pagi':
            return 'bg-blue-100 text-blue-700';
        case 'Siang':
            return 'bg-amber-100 text-amber-700';
        case 'Malam':
            return 'bg-indigo-100 text-indigo-700';
        case 'Stand By':
            return 'bg-violet-100 text-violet-700';
        case 'Lepas Dinas':
            return 'bg-gray-200 text-gray-700';
        default:
            return 'bg-slate-100 text-slate-700';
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

function totalCells() {
    return teamMembers.value.length * dates.value.length;
}

const totalCellCount = computed(() => totalCells());

const filledCellCount = computed(() => {
    let count = 0;

    teamMembers.value.forEach((member) => {
        dates.value.forEach((date) => {
            if (cellFor(member.security_id, date.date)?.shift_id) count += 1;
        });
    });

    return count;
});

const incompleteCellCount = computed(() => totalCellCount.value - filledCellCount.value);

function showNotice(message, type = 'success') {
    if (noticeTimer) {
        clearTimeout(noticeTimer);
    }

    notice.message = message;
    notice.type = type;
    noticeTimer = setTimeout(() => {
        notice.message = '';
    }, 2600);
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

function selectionFrom() {
    return Math.min(selection.start, selection.end);
}

function selectionTo() {
    return Math.max(selection.start, selection.end);
}

function isCellSelected(member, date) {
    if (!hasSelection() || selection.securityId !== member.security_id) return false;

    const index = date.day - 1;

    return index >= selectionFrom() && index <= selectionTo();
}

function onCellMouseDown(event, member, date) {
    if (event.button !== 0) return;

    const index = date.day - 1;

    drag.active = true;
    drag.securityId = member.security_id;
    drag.anchor = index;
    drag.moved = false;

    selection.securityId = member.security_id;
    selection.start = index;
    selection.end = index;

    event.preventDefault();
    event.currentTarget?.focus?.({ preventScroll: true });
}

function onCellMouseEnter(member, date) {
    if (!drag.active || drag.securityId !== member.security_id) return;

    const index = date.day - 1;

    if (index !== drag.anchor) {
        drag.moved = true;
    }

    selection.securityId = member.security_id;
    selection.start = drag.anchor;
    selection.end = index;
}

function onCellMouseUp(event, member, date) {
    if (!drag.active || drag.securityId !== member.security_id) return;

    const index = date.day - 1;
    const wasDrag = drag.moved || selection.start !== selection.end;
    const sameCell = drag.anchor === index;

    drag.active = false;

    if (!wasDrag && sameCell) {
        openEditor(member, date);
    }
}

function onCellClick(event, member, date) {
    if (event.detail === 0) {
        selection.securityId = member.security_id;
        selection.start = date.day - 1;
        selection.end = date.day - 1;
        openEditor(member, date);
    }
}

function handleGlobalMouseUp() {
    drag.active = false;
}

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
            items.push({
                shift_id: Number(cell.shift_id),
                security_post_id: Number(cell.security_post_id),
            });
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

        if (cells[cellKey(targetSecurityId, date.date)]?.shift_id) {
            filledTargets += 1;
        }
    }

    if (filledTargets > 0) {
        const confirmed = window.confirm(
            `Ada ${filledTargets} jadwal pada rentang tujuan yang sudah terisi. Timpa jadwal tersebut?`
        );

        if (!confirmed) {
            return true;
        }
    }

    for (let index = targetStart; index <= targetEnd; index += 1) {
        const date = dates.value[index];
        const item = items[index - targetStart];

        cells[cellKey(targetSecurityId, date.date)] = {
            shift_id: item.shift_id,
            security_post_id: item.security_post_id,
        };
    }

    selection.start = targetStart;
    selection.end = targetEnd;

    if (applyCount < items.length) {
        const remaining = items.length - applyCount;
        showNotice(
            `${applyCount} dari ${items.length} jadwal berhasil ditempel. Sisa ${remaining} jadwal tidak diterapkan karena batas akhir periode.`
        );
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
    contextMenu.dateIndex = date.day - 1;
    contextMenu.x = Math.max(margin, Math.min(event.clientX, window.innerWidth - width - margin));
    contextMenu.y = Math.max(margin, Math.min(event.clientY, window.innerHeight - height - margin));
    contextMenu.open = true;
}

function closeContextMenu() {
    contextMenu.open = false;
}

function canCopyFromMenu() {
    return hasSelection();
}

function canPasteFromMenu() {
    return Boolean(copyBuffer.value?.items?.length);
}

function contextCopy() {
    closeContextMenu();
    copySelection();
}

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

    return (
        tag === 'INPUT'
        || tag === 'TEXTAREA'
        || tag === 'SELECT'
        || element.isContentEditable
        || element.getAttribute('role') === 'combobox'
    );
}

function handleKeydown(event) {
    if (event.key === 'Escape' && contextMenu.open) {
        closeContextMenu();

        return;
    }

    if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
    if (editor.open || confirmOpen.value) return;
    if (isEditableElement(document.activeElement)) return;

    const key = event.key.toLowerCase();

    if (key === 'c') {
        if (copySelection()) event.preventDefault();
    } else if (key === 'v') {
        if (pasteSelection()) event.preventDefault();
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
    window.addEventListener('mouseup', handleGlobalMouseUp);
    document.addEventListener('pointerdown', handlePointerDown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
    window.removeEventListener('mouseup', handleGlobalMouseUp);
    document.removeEventListener('pointerdown', handlePointerDown);

    if (noticeTimer) {
        clearTimeout(noticeTimer);
    }
});

function resetCells() {
    Object.keys(cells).forEach((key) => {
        delete cells[key];
    });
    clearSelectionState();
}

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

const editorShift = computed(() =>
    unitShifts.value.find((shift) => Number(shift.value) === Number(editor.shift_id)) || null
);

const editorIsDayOff = computed(() => editorShift.value?.type === 'day_off');

const editorPostOptions = computed(() =>
    unitPosts.value.map((post) => ({
        value: String(post.value),
        label: post.label,
        post_code: post.post_code,
    }))
);

watch(() => editor.shift_id, () => {
    if (editorIsDayOff.value) {
        editor.security_post_id = '';
    }
});

function saveCell() {
    editor.error = '';

    if (!editor.shift_id) {
        editor.error = 'Pilih shift terlebih dahulu.';

        return;
    }

    if (!editorIsDayOff.value && !editor.security_post_id) {
        editor.error = 'Pos jaga wajib dipilih untuk shift kerja.';

        return;
    }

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

function selectShift(id) {
    editor.shift_id = String(id);

    if (editorIsDayOff.value) {
        saveCell();
    }
}

function selectPost(value) {
    editor.security_post_id = String(value);
    saveCell();
}

function closeEditor() {
    editor.open = false;
}

watch([() => form.unit_id], () => {
    form.security_team_id = null;
    resetCells();
});

watch([() => form.security_team_id, () => form.month, () => form.year], () => {
    resetCells();
});

watch([() => form.month, () => form.year], () => {
    const label = monthNames[Number(form.month) - 1] || '';
    form.name = `${label} ${form.year}`;
}, { immediate: true });

function buildScheduleRows() {
    const rows = [];

    teamMembers.value.forEach((member) => {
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

    if (!form.unit_id) {
        validationError.value = 'Pilih unit terlebih dahulu.';

        return false;
    }

    if (!form.security_team_id) {
        validationError.value = 'Pilih regu terlebih dahulu.';

        return false;
    }

    if (teamMembers.value.length === 0) {
        validationError.value = 'Regu tidak memiliki anggota aktif pada bulan ini.';

        return false;
    }

    if (totalCellCount.value === 0) {
        validationError.value = 'Tidak ada jadwal yang dapat diisi.';

        return false;
    }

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

function submit() {
    confirmOpen.value = false;

    form
        .transform((data) => ({
            unit_id: Number(data.unit_id),
            security_team_id: Number(data.security_team_id),
            month: Number(data.month),
            year: Number(data.year),
            name: data.name,
            schedules: buildScheduleRows(),
        }))
        .post('/admin/schedule-period/manual', {
            preserveScroll: true,
        });
}
</script>

<template>
    <AdminLayout title="Buat Jadwal Manual">
        <div class="space-y-6">
            <PageHeader
                section="Pengaturan"
                title="Buat Jadwal Manual"
                description="Susun jadwal Satpam satu bulan penuh secara manual tanpa pola rotasi."
                :breadcrumbs="[
                    { label: 'Penjadwalan', href: '/admin/schedule-period' },
                    { label: 'Buat Jadwal Manual' },
                ]"
            />

            <FlashMessage />

            <Card>
                <form @submit.prevent="requestSubmit">
                    <div class="space-y-5">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <InputLabel value="Unit" :required="true" />
                                <SearchSelect
                                    v-model="form.unit_id"
                                    :options="props.units.map((item) => ({ value: String(item.value), label: item.label }))"
                                    placeholder="Pilih unit..."
                                    search-placeholder="Cari unit..."
                                />
                                <InputError :messages="form.errors?.unit_id" />
                            </div>
                            <div>
                                <InputLabel value="Regu" :required="true" />
                                <Select
                                    v-model="form.security_team_id"
                                    :options="teamOptions"
                                />
                                <InputError :messages="form.errors?.security_team_id" />
                            </div>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-3">
                            <div>
                                <InputLabel value="Bulan" :required="true" />
                                <Select v-model="form.month" :options="monthOptions" />
                                <InputError :messages="form.errors?.month" />
                            </div>
                            <div>
                                <InputLabel value="Tahun" :required="true" />
                                <TextInput v-model.number="form.year" type="number" min="2000" max="2100" />
                                <InputError :messages="form.errors?.year" />
                            </div>
                            <div>
                                <InputLabel value="Nama Periode" :required="true" />
                                <TextInput v-model="form.name" />
                                <InputError :messages="form.errors?.name" />
                            </div>
                        </div>

                        <div class="rounded-md border border-blue-100 bg-blue-50/50 px-4 py-3 text-xs text-blue-800">
                            Periode: {{ startDate }} s/d {{ endDate }}.
                            Jadwal disimpan langsung dan absensi dibuat otomatis (tanpa pola rotasi).
                        </div>

                        <div v-if="!form.unit_id" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            Pilih unit terlebih dahulu untuk memuat regu, shift, dan pos jaga.
                        </div>

                        <div v-else-if="!form.security_team_id" class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-500">
                            Pilih regu untuk menampilkan daftar Satpam yang akan dijadwalkan.
                        </div>

                        <div v-else-if="teamMembers.length === 0" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            Regu ini tidak memiliki anggota aktif pada tanggal mulai periode.
                        </div>

                        <template v-else>
                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <span class="rounded-full bg-gray-100 px-3 py-1 text-gray-700">
                                    {{ teamMembers.length }} Satpam
                                </span>
                                <span class="rounded-full bg-gray-100 px-3 py-1 text-gray-700">
                                    {{ dates.length }} Hari
                                </span>
                                <span
                                    class="rounded-full px-3 py-1"
                                    :class="incompleteCellCount === 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'"
                                >
                                    Terisi {{ filledCellCount }} / {{ totalCellCount }}
                                </span>
                                <span v-if="incompleteCellCount > 0" class="rounded-full bg-amber-100 px-3 py-1 text-amber-700">
                                    Belum diisi {{ incompleteCellCount }}
                                </span>
                            </div>

                            <p class="text-[11px] text-gray-400">
                                Tarik mouse pada satu kolom Satpam untuk memilih beberapa tanggal, lalu tekan Ctrl+C untuk menyalin dan Ctrl+V untuk menempel.
                            </p>

                            <InputError :messages="form.errors?.schedules" />
                            <InputError :messages="form.errors?.start_date" />
                            <div v-if="validationError" class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                                {{ validationError }}
                            </div>

                            <div class="overflow-auto rounded-lg border border-gray-200" style="max-height: 70vh">
                                <table class="min-w-max w-full select-none border-separate border-spacing-0 text-xs">
                                    <thead>
                                        <tr>
                                            <th
                                                class="sticky left-0 top-0 z-30 min-w-[132px] border-b border-r border-gray-200 bg-gray-50 px-4 py-3 text-left font-semibold text-gray-700"
                                            >
                                                Tanggal
                                            </th>
                                            <th
                                                v-for="member in teamMembers"
                                                :key="member.security_id"
                                                class="sticky top-0 z-20 min-w-[168px] border-b border-r border-gray-200 bg-gray-50 px-3 py-3 text-left font-semibold text-gray-700 last:border-r-0"
                                            >
                                                <span class="block truncate" :title="member.full_name">{{ member.full_name }}</span>
                                                <span v-if="member.registration_number" class="block truncate text-[11px] font-normal text-gray-500">
                                                    {{ member.registration_number }}
                                                </span>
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
                                                v-for="member in teamMembers"
                                                :key="member.security_id + '-' + date.date"
                                                class="relative min-w-[168px] border-b border-r border-gray-100 bg-white px-2 py-2 align-middle group-last:border-b-0 last:border-r-0"
                                                @contextmenu.prevent="openContextMenu($event, member, date)"
                                            >
                                                <span
                                                    v-if="isCellSelected(member, date)"
                                                    class="pointer-events-none absolute inset-0 z-10 bg-blue-400/15"
                                                ></span>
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
                                                                <span
                                                                    class="inline-flex shrink-0 items-center rounded-md px-2 py-0.5 text-[10px] font-semibold"
                                                                    :class="shiftChipClass(shiftById(cellFor(member.security_id, date.date).shift_id))"
                                                                >
                                                                    {{ shiftById(cellFor(member.security_id, date.date).shift_id)?.name }}
                                                                </span>
                                                            </span>
                                                            <span
                                                                v-if="cellFor(member.security_id, date.date).security_post_id && shiftById(cellFor(member.security_id, date.date).shift_id)?.type !== 'day_off'"
                                                                class="mt-1 flex items-start gap-1 text-[11px] text-gray-500"
                                                                :title="postById(cellFor(member.security_id, date.date).security_post_id)?.label ?? postById(cellFor(member.security_id, date.date).security_post_id)?.name"
                                                            >
                                                                <span class="min-w-0 truncate">{{ postById(cellFor(member.security_id, date.date).security_post_id)?.label ?? postById(cellFor(member.security_id, date.date).security_post_id)?.name }}</span>
                                                            </span>
                                                            <span
                                                                v-else-if="shiftById(cellFor(member.security_id, date.date).shift_id)?.type !== 'day_off'"
                                                                class="mt-1 flex items-center gap-1 text-[11px] text-gray-400"
                                                            >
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

                        <InputError :messages="form.errors?.schedules" />

                        <div class="flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-xs text-gray-500">
                                Jadwal dan absensi akan dibuat langsung saat disimpan. Pastikan seluruh tanggal sudah terisi.
                            </p>
                            <div class="flex justify-end gap-2">
                                <Link
                                    href="/admin/schedule-period"
                                    class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50"
                                >
                                    Kembali
                                </Link>
                                <Button
                                    type="submit"
                                    :disabled="form.processing || !form.unit_id || !form.security_team_id || teamMembers.length === 0 || incompleteCellCount > 0"
                                >
                                    {{ form.processing ? 'Menyimpan...' : 'Simpan Jadwal Manual' }}
                                </Button>
                            </div>
                        </div>
                    </div>
                </form>
            </Card>
        </div>

        <div v-if="editor.open" class="fixed inset-0 z-50 flex items-center justify-center px-4">
            <div class="absolute inset-0 bg-gray-900/50" @click="closeEditor"></div>
            <div class="relative z-10 w-full max-w-lg rounded-lg bg-white shadow-xl">
                <div class="border-b border-gray-100 px-5 pb-4 pt-5">
                    <button
                        type="button"
                        class="absolute right-3 top-3 inline-flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                        aria-label="Tutup"
                        @click="closeEditor"
                    >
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
                            <button
                                v-for="shift in unitShifts"
                                :key="shift.value"
                                type="button"
                                class="flex flex-col gap-1 rounded-lg border px-3 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-1"
                                :class="shiftOptionClass(shift)"
                                @click="selectShift(shift.value)"
                            >
                                <span class="flex items-center justify-between gap-2">
                                    <span class="truncate text-xs font-semibold">{{ shift.name }}</span>
                                    <CheckIcon
                                        v-if="Number(editor.shift_id) === Number(shift.value)"
                                        class="h-4 w-4 shrink-0"
                                        :class="shiftPalette(shift).check"
                                    />
                                    <span
                                        v-else
                                        class="inline-flex shrink-0 items-center rounded px-1.5 py-0.5 text-[10px] font-semibold"
                                        :class="shiftPalette(shift).badge"
                                    >
                                        {{ shiftCode(shift) }}
                                    </span>
                                </span>
                                <span v-if="shift.start_time || shift.end_time" class="truncate text-[11px] opacity-80">
                                    {{ shift.start_time || '--:--' }} - {{ shift.end_time || '--:--' }}<template v-if="shift.end_day_offset"> (+1)</template>
                                </span>
                                <span v-else class="truncate text-[11px] opacity-80">
                                    {{ shift.type === 'day_off' ? 'Tanpa pos jaga' : 'Shift kerja' }}
                                </span>
                            </button>
                        </div>
                        <p v-else class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            Belum ada shift aktif untuk unit ini.
                        </p>
                    </div>

                    <div v-if="editorIsDayOff" class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-600">
                        Lepas Dinas tidak memerlukan pos jaga. Jadwal tersimpan otomatis saat shift ini dipilih.
                    </div>

                    <div v-else-if="editor.shift_id">
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <InputLabel value="Pos Jaga" :required="true" />
                            <span class="text-[11px] text-gray-400">Pilih satu pos</span>
                        </div>
                        <div
                            v-if="editorPostOptions.length"
                            class="max-h-56 overflow-y-auto rounded-lg border border-gray-200 bg-white"
                        >
                            <button
                                v-for="post in editorPostOptions"
                                :key="post.value"
                                type="button"
                                class="flex w-full items-center justify-between gap-3 border-b border-gray-100 px-3 py-2.5 text-left transition last:border-b-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-blue-500"
                                :class="editor.security_post_id === post.value ? 'bg-blue-50' : 'bg-white hover:bg-gray-50'"
                                @click="selectPost(post.value)"
                            >
                                <span class="min-w-0 flex-1">
                                    <span
                                        class="block truncate text-xs font-medium"
                                        :class="editor.security_post_id === post.value ? 'text-blue-900' : 'text-gray-700'"
                                    >
                                        {{ post.label }}
                                    </span>
                                    <span v-if="post.post_code" class="block truncate text-[11px] text-gray-500">
                                        {{ post.post_code }}
                                    </span>
                                </span>
                                <span
                                    class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full border"
                                    :class="editor.security_post_id === post.value ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-300 text-transparent'"
                                >
                                    <CheckIcon class="h-3.5 w-3.5" />
                                </span>
                            </button>
                        </div>
                        <p v-else class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            Belum ada pos jaga untuk unit ini.
                        </p>
                        <p class="mt-1.5 text-[11px] text-gray-500">Pos jaga wajib dipilih. Jadwal tersimpan otomatis setelah pos jaga dipilih.</p>
                    </div>

                    <div v-else class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-500">
                        Pilih shift kerja terlebih dahulu untuk memilih pos jaga.
                    </div>

                    <div v-if="editor.error" class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                        {{ editor.error }}
                    </div>
                </div>

                <div class="flex items-center justify-between gap-2 border-t border-gray-100 px-5 pb-5 pt-4">
                    <button
                        v-if="cellFor(editor.securityId, editor.date)"
                        type="button"
                        class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 transition hover:bg-red-100"
                        @click="clearCell"
                    >
                        Kosongkan
                    </button>
                    <button
                        type="button"
                        class="ml-auto rounded-md border border-gray-300 bg-white px-3 py-2 text-xs text-gray-700 transition hover:bg-gray-50"
                        @click="closeEditor"
                    >
                        Tutup
                    </button>
                </div>
            </div>
        </div>

        <div v-if="confirmOpen" class="fixed inset-0 z-50 flex items-center justify-center px-4">
            <div class="absolute inset-0 bg-gray-900/50" @click="confirmOpen = false"></div>
            <div class="relative z-10 w-full max-w-md rounded-lg bg-white p-5 shadow-xl">
                <h3 class="text-sm font-semibold text-gray-800">Konfirmasi Simpan</h3>
                <p class="mt-2 text-xs text-gray-600">
                    Simpan jadwal manual untuk regu ini? Jadwal dan absensi akan dibuat langsung dan tidak dapat
                    digenerate ulang oleh generator rotasi.
                </p>
                <ul class="mt-3 space-y-1 rounded-md bg-gray-50 px-3 py-2 text-xs text-gray-600">
                    <li>Regu: {{ selectedTeam?.label }}</li>
                    <li>Periode: {{ startDate }} s/d {{ endDate }}</li>
                    <li>Anggota: {{ teamMembers.length }} · Jadwal: {{ totalCellCount }}</li>
                </ul>

                <div class="mt-4 flex justify-end gap-2">
                    <button
                        type="button"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-xs text-gray-700 transition hover:bg-gray-50"
                        @click="confirmOpen = false"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        class="rounded-md bg-emerald-600 px-3 py-2 text-xs text-white transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="form.processing"
                        @click="submit"
                    >
                        {{ form.processing ? 'Menyimpan...' : 'Simpan' }}
                    </button>
                </div>
            </div>
        </div>

        <div
            v-if="notice.message"
            class="fixed bottom-5 right-5 z-[60] max-w-xs rounded-lg px-4 py-2 text-xs font-medium text-white shadow-lg"
            :class="notice.type === 'warning' ? 'bg-red-600' : 'bg-gray-900'"
        >
            {{ notice.message }}
        </div>

        <div
            v-if="contextMenu.open"
            ref="contextMenuRef"
            class="fixed z-[70] w-48 overflow-hidden rounded-lg border border-gray-200 bg-white py-1 shadow-xl"
            :style="{ left: contextMenu.x + 'px', top: contextMenu.y + 'px' }"
            @contextmenu.prevent
        >
            <button
                type="button"
                class="flex w-full items-center gap-2 px-3 py-2 text-left text-xs transition"
                :class="canCopyFromMenu() ? 'text-gray-700 hover:bg-gray-50' : 'cursor-not-allowed text-gray-300'"
                :disabled="!canCopyFromMenu()"
                @click="contextCopy"
            >
                <DocumentDuplicateIcon class="h-4 w-4 shrink-0" />
                <span class="flex-1">Copy</span>
                <span class="text-[10px] text-gray-400">Ctrl+C</span>
            </button>
            <button
                type="button"
                class="flex w-full items-center gap-2 px-3 py-2 text-left text-xs transition"
                :class="canPasteFromMenu() ? 'text-gray-700 hover:bg-gray-50' : 'cursor-not-allowed text-gray-300'"
                :disabled="!canPasteFromMenu()"
                @click="contextPaste"
            >
                <ClipboardIcon class="h-4 w-4 shrink-0" />
                <span class="flex-1">Paste</span>
                <span class="text-[10px] text-gray-400">Ctrl+V</span>
            </button>
        </div>
    </AdminLayout>
</template>
