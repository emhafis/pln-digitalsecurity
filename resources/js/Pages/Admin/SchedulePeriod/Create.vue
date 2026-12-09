<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import Card from '@/Components/Admin/Card.vue';
import Button from '@/Components/Admin/Button.vue';
import FlashMessage from '@/Components/Admin/FlashMessage.vue';
import SchedulePeriodForm from './Partials/SchedulePeriodForm.vue';

const props = defineProps({
    units: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    patterns: { type: Array, default: () => [] },
    securities: { type: Array, default: () => [] },
    previousPeriods: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    today: { type: String, default: '' },
});

const initialDate = props.filters.start_date || props.today || '';

const form = useForm({
    unit_id: props.filters.unit_id || (props.units.length === 1 ? props.units[0].value : null),
    security_team_id: props.filters.security_team_id || null,
    month: Number(initialDate.slice(5, 7)) || 1,
    year: Number(initialDate.slice(0, 4)) || 2000,
    name: '',
    start_date: props.filters.start_date || '',
    end_date: '',
    status: 'draft',
    members: [],
});

function submit() {
    form.transform((data) => ({
        ...data,
        members: (data.members ?? []).map((member) => ({
            security_id: member.security_id ? Number(member.security_id) : null,
            schedule_pattern_id: member.schedule_pattern_id ? Number(member.schedule_pattern_id) : null,
            start_offset: Number(member.start_offset) || 0,
        })),
    })).post('/admin/schedule-period');
}
</script>

<template>
    <AdminLayout title="Buat Jadwal">
        <div class="space-y-6">
            <PageHeader
                title="Buat Jadwal"
                description="Buat satu periode jadwal untuk satu regu."
                :breadcrumb="[
                    { label: 'Penjadwalan', href: '/admin/schedule-period' },
                    { label: 'Buat Jadwal' },
                ]"
            />

            <FlashMessage />

              <Card>
                <form @submit.prevent="submit">
                <div v-if="props.units.length > 0 && !form.unit_id" class="mb-4 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    Pilih unit terlebih dahulu untuk memuat pos jaga, regu, dan pola rotasi.
                </div>

<SchedulePeriodForm
                    :form="form"
                    :units="units"
                    :teams="teams"
                    :patterns="patterns"
                    :securities="securities"
                    :previous-periods="previousPeriods"
                    :today="today"
                />

                <div class="mt-5 flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs text-gray-500">
                        Jadwal belum disimpan. Periode dibuat sebagai draft dan Anda dapat memeriksa serta mengoreksi
                        preview sebelum menekan "Buat Jadwal".
                    </p>
                    <div class="flex justify-end gap-2">
                        <Link
                            href="/admin/schedule-period"
                            class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50"
                        >
                            Batal
                        </Link>
                        <Button :disabled="form.processing" type="submit">
                            {{ form.processing ? 'Memproses...' : 'Simpan dan lanjutkan' }}
                        </Button>
                    </div>
                </div>
                </form>
            </Card>
        </div>
    </AdminLayout>
</template>


