<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/Admin/PageHeader.vue';
import Card from '@/Components/Admin/Card.vue';
import FlashMessage from '@/Components/Admin/FlashMessage.vue';
import SchedulePatternForm from './Partials/SchedulePatternForm.vue';

const props = defineProps({
    pattern: { type: Object, required: true },
    units: { type: Array, default: () => [] },
    shifts: { type: Array, default: () => [] },
    posts: { type: Array, default: () => [] },
});

const detailsByDay = new Map(
    (props.pattern.details ?? []).map((detail) => [Number(detail.day_order), detail])
);

const length = Math.max(1, Number(props.pattern.cycle_length || (props.pattern.details || []).length || 1));

const form = useForm({
    unit_id: props.pattern.unit_id,
    name: props.pattern.name,
    description: props.pattern.description ?? '',
    cycle_length: length,
    is_active: Boolean(props.pattern.is_active),
    details: Array.from({ length }, (_, index) => {
        const detail = detailsByDay.get(index + 1);
        return {
            day_order: index + 1,
            code: detail?.code ?? '',
            code_manual: Boolean(detail?.code),
            shift_id: detail ? String(detail.shift_id) : '',
            security_post_id: detail?.security_post_id ? String(detail.security_post_id) : '',
        };
    }),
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
    })).put(`/admin/schedule-pattern/${props.pattern.id}`);
}
</script>

<template>
    <AdminLayout title="Edit Pola Rotasi">
        <div class="space-y-6">
            <PageHeader
                title="Pola Rotasi"
                :breadcrumb="[
                    { label: 'Pola Rotasi', href: '/admin/schedule-pattern' },
                    { label: 'Detail', href: `/admin/schedule-pattern/${props.pattern.id}` },
                    { label: 'Edit Pola' },
                ]"
            />

            <FlashMessage />

            <Card>
                <form @submit.prevent="submit">
                    <SchedulePatternForm
                        :form="form"
                        :units="units"
                        :shifts="shifts"
                        :posts="posts"
                        :is-used="Boolean(pattern.is_used)"
                        :period-members-count="pattern.period_members_count ?? 0"
                        :schedules-count="pattern.schedules_count ?? 0"
                    >
                        <template #cancel>
                            <Link
                                :href="`/admin/schedule-pattern/${props.pattern.id}`"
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
