<script setup>
import { computed } from 'vue';
import {
    UsersIcon,
    UserGroupIcon,
    ShieldCheckIcon,
    Squares2X2Icon,
    ClipboardDocumentCheckIcon,
    CheckCircleIcon,
    CalendarDaysIcon,
    BuildingOffice2Icon,
} from '@heroicons/vue/24/outline';

import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import DashboardStatCard from '@/Components/Admin/Dashboard/DashboardStatCard.vue';
import DashboardMap from '@/Components/Admin/Dashboard/DashboardMap.vue';
import PatrolOverview from '@/Components/Admin/Dashboard/PatrolOverview.vue';
import AttendanceOverview from '@/Components/Admin/Dashboard/AttendanceOverview.vue';
import ScheduleOverview from '@/Components/Admin/Dashboard/ScheduleOverview.vue';
import AssetOverview from '@/Components/Admin/Dashboard/AssetOverview.vue';
import GuestBookOverview from '@/Components/Admin/Dashboard/GuestBookOverview.vue';
import RecentActivities from '@/Components/Admin/Dashboard/RecentActivities.vue';

const props = defineProps({
    filters: { type: Object, required: true },
    context: { type: Object, required: true },
    securityPosts: { type: Array, default: () => [] },
    personnel: { type: Object, required: true },
    patrol: { type: Object, required: true },
    attendance: { type: Object, required: true },
    schedule: { type: Object, required: true },
    assets: { type: Object, required: true },
    guestBook: { type: Object, required: true },
    activities: { type: Array, default: () => [] },
});

const kpiCards = computed(() => [
    {
        label: 'Satpam terdaftar',
        value: props.personnel.guards_total ?? 0,
        hint: `${props.personnel.guards_active ?? 0} akun aktif`,
        icon: UsersIcon,
    },
    {
        label: 'Satpam aktif',
        value: props.personnel.guards_active ?? 0,
        hint: 'Personel aktif',
        icon: UserGroupIcon,
    },
    {
        label: 'Pos jaga',
        value: props.personnel.posts_total ?? 0,
        hint: 'Lokasi terdaftar',
        icon: ShieldCheckIcon,
    },
    {
        label: 'Regu keamanan',
        value: props.personnel.teams_total ?? 0,
        hint: 'Regu terdaftar',
        icon: Squares2X2Icon,
    },
    {
        label: 'Sesi patroli',
        value: props.patrol.today?.total ?? 0,
        hint: `${props.patrol.today?.active ?? 0} aktif ${props.patrol.today?.pending ?? 0} menunggu`,
        icon: ClipboardDocumentCheckIcon,
    },
    {
        label: 'Patroli selesai',
        value: props.patrol.today?.completed ?? 0,
        hint: 'Penyelesaian hari ini',
        icon: CheckCircleIcon,
    },
    {
        label: 'Jadwal hari ini',
        value: props.schedule.today?.total ?? 0,
        hint: 'Personel terjadwal',
        icon: CalendarDaysIcon,
    },
    {
        label: 'Unit kerja',
        value: props.personnel.units_total ?? 0,
        hint: 'Dalam cakupan',
        icon: BuildingOffice2Icon,
    },
]);
</script>

<template>
    <AdminLayout title="Dashboard">
        <div class="space-y-6">

            <!-- Page header -->
            <PageHeader
                section="Pengaturan"
                title="Dashboard"
                description="Ringkasan keseluruhan operasi keamanan dan pelayanan."
                :breadcrumb="[
                    { label: 'Utama', href: '/' },
                    { label: 'Dashboard' },
                ]"
            />

            <!-- Personnel overview -->
            <section>
                <div class="mb-3 flex items-center justify-between">
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-gray-500">01 / PERSONNEL</p>
                        <h2 class="text-lg font-medium text-gray-900">Ringkasan personel</h2>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-x-4 gap-y-4 sm:grid-cols-4 lg:grid-cols-4">
                    <DashboardStatCard
                        v-for="card in kpiCards.slice(0, 4)"
                        :key="card.label"
                        v-bind="card"
                    />
                </div>
            </section>

            <!-- Security post map -->
            <section>
                <DashboardMap
                    :posts="securityPosts"
                    index-url="/admin/security-post"
                />
            </section>

            <!-- Daily operation -->
            <section>
                <div class="mb-4">
                    <p class="text-xs font-medium uppercase tracking-wider text-gray-500">02 / DAILY OPERATIONS</p>
                    <h2 class="text-lg font-medium text-gray-900 mt-1">Operasional hari ini</h2>
                    <p class="mt-1 text-sm text-gray-500">
                        Kondisi patroli dan kehadiran personel di lapangan.
                    </p>
                </div>

                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-2">
                    <PatrolOverview :patrol="patrol" />
                    <AttendanceOverview :attendance="attendance" />
                </div>
            </section>

            <!-- Additional KPIs -->
            <section>
                <div class="mb-4">
                    <p class="text-xs font-medium uppercase tracking-wider text-gray-500">03 / OPERATIONAL SUMMARY</p>
                    <h2 class="text-lg font-medium text-gray-900">Indikator operasional</h2>
                </div>

                <div class="grid grid-cols-2 gap-x-4 gap-y-4 sm:grid-cols-4">
                    <DashboardStatCard
                        v-for="card in kpiCards.slice(4)"
                        :key="card.label"
                        v-bind="card"
                    />
                </div>
            </section>

            <!-- Schedule -->
            <section>
                <ScheduleOverview :schedule="schedule" />
            </section>

            <!-- Assets and visitors -->
            <section>
                <div class="mb-4">
                    <p class="text-xs font-medium uppercase tracking-wider text-gray-500">04 / FACILITY & VISITORS</p>
                    <h2 class="text-lg font-medium text-gray-900">Fasilitas dan kunjungan</h2>
                </div>

                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-2">
                    <AssetOverview :assets="assets" />
                    <GuestBookOverview :guest-book="guestBook" />
                </div>
            </section>

            <!-- Recent activities -->
            <section>
                <RecentActivities
                    :activities="activities"
                    :period-label="filters.period_label || 'periode terpilih'"
                />
            </section>

            <footer class="border-t border-gray-200 pt-4">
                <p class="text-xs tracking-wide text-gray-500">
                    SECURITY OPERATIONS MANAGEMENT
                </p>
            </footer>
        </div>
    </AdminLayout>
</template>

<style>
/* Minimal minimal styling only for non-Tailwind elements */
.dashboard-page {
    color: #202B35;
}
</style>