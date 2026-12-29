<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import Card from '@/Components/Admin/Card.vue';
import FlashMessage from '@/Components/Admin/FlashMessage.vue';
import SchedulePatternForm from './Partials/SchedulePatternForm.vue';

const props = defineProps({
    units: { type: Array, default: () => [] },
    shifts: { type: Array, default: () => [] },
    posts: { type: Array, default: () => [] },
});

const form = useForm({
    unit_id: '',
    name: '',
    description: '',
    cycle_length: 1,
    is_active: true,
    details: [
        { day_order: 1, code: '', code_manual: false, shift_id: '', security_post_id: '' },
    ],
});

function submit() {
    form.transform((data) => ({
        ...data,
        cycle_length: Array.isArray(data.details) ? data.details.length : 0,
        details: (data.details || []).map((d, i) => ({
            day_order: i + 1,
            code: d.code || null,
            shift_id: d.shift_id || null,
            security_post_id: d.security_post_id || null,
        })),
    })).post('/admin/schedule-pattern');
}
</script>

<template>
    <AdminLayout title="Tambah Pola Rotasi">
        <div class="space-y-6">
            <PageHeader
                title="Pola Rotasi"
                :breadcrumb="[
                    { label: 'Pola Rotasi', href: '/admin/schedule-pattern' },
                    { label: 'Tambah Pola' },
                ]"
            />

            <FlashMessage />

            <Card>
                <form @submit.prevent="submit">
                    <SchedulePatternForm :form="form" :units="units" :shifts="shifts" :posts="posts">
                        <template #cancel>
                            <Link
                                href="/admin/schedule-pattern"
                                class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50"
                            >
                                Batal
                            </Link>
                        </template>
                    </SchedulePatternForm>
                </form>
            </Card>
        </div>
    </AdminLayout>
</template>
