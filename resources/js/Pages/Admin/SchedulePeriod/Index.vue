<script setup>
import { ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import Card from '@/Components/Admin/Card.vue';
import FlashMessage from '@/Components/Admin/FlashMessage.vue';
import SchedulePeriodFilter from './Partials/SchedulePeriodFilter.vue';
import SchedulePeriodTable from './Partials/SchedulePeriodTable.vue';
import { XMarkIcon, CalendarDaysIcon, SquaresPlusIcon, PencilSquareIcon } from '@heroicons/vue/24/outline';

const props = defineProps({
    periods: { type: Array, default: () => [] },
    meta: { type: Object, default: () => ({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 }) },
    search: { type: String, default: '' },
    sort: { type: String, default: 'start_date' },
    dir: { type: String, default: 'desc' },
    status: { type: String, default: '' },
    start_date: { type: String, default: '' },
    end_date: { type: String, default: '' },
    units: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    unit_id: { type: [String, Number], default: '' },
    security_team_id: { type: [String, Number], default: '' },
});

const search = ref(props.search);
const sort = ref({ by: props.sort, dir: props.dir });
const unitId = ref(props.unit_id ?? '');
const teamId = ref(props.security_team_id ?? '');
const status = ref(props.status ?? '');
const startDate = ref(props.start_date ?? '');
const endDate = ref(props.end_date ?? '');
const showCreateModal = ref(false);
let debounce = null;

function applyQuery(page = 1) {
    router.get('/admin/schedule-period', {
        search: search.value,
        unit_id: unitId.value,
        security_team_id: teamId.value,
        status: status.value,
        start_date: startDate.value,
        end_date: endDate.value,
        sort: sort.value.by,
        dir: sort.value.dir,
        page,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function go(page) {
    applyQuery(page);
}

watch(search, () => {
    clearTimeout(debounce);
    debounce = setTimeout(() => applyQuery(1), 300);
});

watch(sort, () => applyQuery(1));
watch(unitId, () => {
    teamId.value = '';
    applyQuery(1);
});
watch(teamId, () => applyQuery(1));
watch(status, () => applyQuery(1));
watch(startDate, () => applyQuery(1));
watch(endDate, () => applyQuery(1));

const createOptions = [
    {
        title: 'Buat Jadwal Otomatis Beberapa Regu',
        description: 'Membuat beberapa periode jadwal sekaligus untuk beberapa Regu.',
        href: '/admin/schedule-period/bulk-create',
        icon: SquaresPlusIcon,
    },
    {
        title: 'Buat Jadwal Otomatis Satu Regu',
        description: 'Membuat satu periode jadwal hanya untuk satu Regu.',
        href: '/admin/schedule-period/create',
        icon: CalendarDaysIcon,
    },
    {
        title: 'Buat Jadwal Manual',
        description: 'Membuat satu periode jadwal dengan mengisi jadwal Satpam secara manual satu per satu.',
        href: '/admin/schedule-period/manual-create',
        icon: PencilSquareIcon,
    },
];
</script>

<template>
    <AdminLayout title="Penjadwalan">
        <div class="space-y-6">
            <PageHeader
                section="Pengaturan"
                title="Penjadwalan"
                description="Kelola penjadwalan Satpam berdasarkan Regu dan pola rotasi."
                :breadcrumb="[
                    { label: 'Penjadwalan', href: '/admin/schedule-period' },
                ]"
            >
                <template #actions>
                    <button
                        type="button"
                        class="inline-flex items-center justify-center gap-2 rounded-md bg-blue-600 px-4 py-2 text-xs text-white transition hover:bg-blue-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2"
                        @click="showCreateModal = true"
                    >
                        + Buat Jadwal
                    </button>
                </template>
            </PageHeader>

            <FlashMessage />

            <Card>
                <SchedulePeriodFilter
                    v-model="search"
                    v-model:sort="sort"
                    v-model:unit="unitId"
                    v-model:team="teamId"
                    v-model:status="status"
                    v-model:start-date="startDate"
                    v-model:end-date="endDate"
                    :units="units"
                    :teams="teams"
                    :count="meta.total"
                />
                <SchedulePeriodTable :rows="periods" :meta="meta" @page-change="go" />
            </Card>
        </div>

        <div v-if="showCreateModal" class="fixed inset-0 z-50 flex items-center justify-center px-4">
            <div class="absolute inset-0 bg-gray-900/50" @click="showCreateModal = false"></div>
            <div class="relative z-10 w-full max-w-2xl rounded-lg bg-white shadow-xl">
                <div class="flex items-start justify-between gap-4 border-b border-gray-100 px-5 py-4">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-800">Buat Jadwal</h3>
                        <p class="mt-1 text-xs text-gray-500">Pilih metode pembuatan periode jadwal.</p>
                    </div>
                    <button
                        type="button"
                        class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-md text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                        aria-label="Tutup"
                        @click="showCreateModal = false"
                    >
                        <XMarkIcon class="h-4 w-4" />
                    </button>
                </div>

                <div class="grid gap-3 p-5 sm:grid-cols-3">
                    <Link
                        v-for="option in createOptions"
                        :key="option.href"
                        :href="option.href"
                        class="group flex flex-col rounded-lg border border-gray-200 bg-white p-4 text-left transition hover:border-blue-300 hover:bg-blue-50/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                        @click="showCreateModal = false"
                    >
                        <span class="inline-flex h-9 w-9 items-center justify-center rounded-md bg-blue-50 text-blue-600 ring-1 ring-blue-100 transition group-hover:bg-blue-100">
                            <component :is="option.icon" class="h-5 w-5" />
                        </span>
                        <span class="mt-3 text-sm font-semibold text-gray-800">{{ option.title }}</span>
                        <span class="mt-1 text-xs leading-relaxed text-gray-500">{{ option.description }}</span>
                    </Link>
                </div>

                <div class="flex justify-end border-t border-gray-100 px-5 py-4">
                    <button
                        type="button"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-xs text-gray-700 transition hover:bg-gray-50"
                        @click="showCreateModal = false"
                    >
                        Batal
                    </button>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>

