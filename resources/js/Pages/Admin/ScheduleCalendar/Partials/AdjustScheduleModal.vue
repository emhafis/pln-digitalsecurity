<script setup>
import { computed, reactive, ref, watch } from 'vue';
import axios from 'axios';
import Button from '@/Components/Admin/Button.vue';
import InputLabel from '@/Components/Admin/InputLabel.vue';
import InputError from '@/Components/Admin/InputError.vue';

const props = defineProps({
    row: { type: Object, required: true },
    shiftOptions: { type: Array, default: () => [] },
    postOptions: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'saved']);

const confirming = ref(false);
const processing = ref(false);
const errors = ref({});
const generalError = ref('');

const form = reactive({
    shift_id: props.row.is_manual && props.row.shift_id ? String(props.row.shift_id) : '',
    security_post_id: props.row.is_manual && props.row.security_post_id ? String(props.row.security_post_id) : '',
    notes: '',
});

const replacementOptions = computed(() => [
    { value: '', label: 'Pilih shift pengganti' },
    ...props.shiftOptions.filter(
        (option) => props.row.is_manual || Number(option.value) !== Number(props.row.shift_id)
    ),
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
    && (!props.row.is_manual || formShiftIsDayOff.value || Boolean(form.security_post_id))
);

watch(() => form.shift_id, () => {
    if (formShiftIsDayOff.value) {
        form.security_post_id = '';
    }
});

function close() {
    if (processing.value) {
        return;
    }
    emit('close');
}

async function submit() {
    if (processing.value || !confirming.value) {
        return;
    }

    processing.value = true;
    errors.value = {};
    generalError.value = '';

    try {
        await axios.put(`/admin/schedule-period/${props.row.period_id}/schedule/${props.row.id}`, {
            shift_id: Number(form.shift_id),
            security_post_id: form.security_post_id === '' ? null : Number(form.security_post_id),
            notes: form.notes.trim(),
        }, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        emit('saved');
    } catch (error) {
        const status = error?.response?.status;

        if (status === 422) {
            errors.value = error.response.data?.errors ?? {};

            const scheduleError = errors.value?.schedule;
            generalError.value = Array.isArray(scheduleError) ? (scheduleError[0] ?? '') : (scheduleError ?? '');
        } else {
            generalError.value = 'Terjadi kesalahan saat menyimpan jadwal. Silakan coba lagi.';
        }

        confirming.value = false;
    } finally {
        processing.value = false;
    }
}
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/40 p-4"
        @click.self="close"
        @keydown.esc="close"
    >
        <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="adjust-schedule-title"
            class="w-full max-w-lg rounded-lg bg-white p-5 shadow-xl"
        >
            <h3 id="adjust-schedule-title" class="text-sm font-semibold text-gray-800">Edit Jadwal</h3>
            <p class="mt-1 text-xs text-gray-500">{{ row.full_name }} — {{ row.date_label }}</p>

            <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                <div class="rounded-md border border-gray-200 p-3">
                    <dt class="text-xs text-gray-500">Shift sebelumnya</dt>
                    <dd class="mt-1 font-medium text-gray-800">{{ row.shift_name ?? '-' }}</dd>
                    <dd v-if="row.shift_time" class="text-xs text-gray-500">{{ row.shift_time }}</dd>
                </div>
                <div class="rounded-md border border-emerald-200 bg-emerald-50/50 p-3">
                    <dt class="text-xs text-gray-500">Shift pengganti</dt>
                    <dd class="mt-1 font-medium text-gray-800">{{ replacementLabel }}</dd>
                </div>
                <div v-if="row.is_manual" class="rounded-md border border-gray-200 p-3">
                    <dt class="text-xs text-gray-500">Pos jaga sebelumnya</dt>
                    <dd class="mt-1 font-medium text-gray-800">{{ row.post_name ?? '-' }}</dd>
                </div>
                <div v-if="row.is_manual && !formShiftIsDayOff" class="rounded-md border border-emerald-200 bg-emerald-50/50 p-3">
                    <dt class="text-xs text-gray-500">Pos jaga pengganti</dt>
                    <dd class="mt-1 font-medium text-gray-800">{{ replacementPostLabel }}</dd>
                </div>
            </dl>

            <p
                v-if="generalError"
                class="mt-4 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-700"
                role="alert"
            >
                {{ generalError }}
            </p>

            <div
                v-if="row.has_patrol_activity"
                class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-700"
                role="status"
            >
                Jadwal memiliki sesi patroli yang sudah terbentuk. Perubahan ini tidak mengubah atau membatalkan sesi patroli tersebut.
            </div>

            <div class="mt-4 space-y-4">
                <div>
                    <InputLabel for="adjust_shift_id" :value="row.is_manual ? 'Shift' : 'Shift Pengganti'" />
                    <select
                        id="adjust_shift_id"
                        v-model="form.shift_id"
                        :disabled="confirming || processing"
                        class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                    >
                        <option v-for="option in replacementOptions" :key="option.value" :value="option.value">
                            {{ option.label }}
                        </option>
                    </select>
                    <InputError :messages="errors?.shift_id" />
                </div>
                <div v-if="row.is_manual">
                    <div v-if="formShiftIsDayOff" class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-600">
                        Lepas Dinas tidak memerlukan pos jaga.
                    </div>
                    <template v-else>
                        <InputLabel for="adjust_security_post_id" value="Pos Jaga" />
                        <select
                            id="adjust_security_post_id"
                            v-model="form.security_post_id"
                            :disabled="confirming || processing"
                            class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                        >
                            <option value="">Pilih pos jaga</option>
                            <option v-for="option in postOptions" :key="option.value" :value="String(option.value)">
                                {{ option.label }}
                            </option>
                        </select>
                        <InputError :messages="errors?.security_post_id" />
                    </template>
                </div>
                <div>
                    <InputLabel for="adjust_notes" value="Alasan Perubahan" />
                    <textarea
                        id="adjust_notes"
                        v-model="form.notes"
                        rows="3"
                        maxlength="1000"
                        :disabled="confirming || processing"
                        class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm"
                        placeholder="Penyesuaian kebutuhan operasional"
                    />
                    <InputError :messages="errors?.notes" />
                </div>
            </div>

            <div
                v-if="confirming"
                class="mt-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-700"
                role="alert"
            >
                <template v-if="row.is_manual">
                    Ubah jadwal {{ row.full_name }} menjadi {{ replacementLabel }}<template v-if="!formShiftIsDayOff"> di {{ replacementPostLabel }}</template>?
                    Jadwal akan ditandai sebagai penyesuaian; periode ini tetap berjalan manual.
                </template>
                <template v-else>
                    Ubah shift {{ row.shift_name ?? '-' }} menjadi {{ replacementLabel }}? Jadwal akan bertanda
                    Manual dan tidak ditimpa saat generate ulang.
                </template>
            </div>

            <div class="mt-5 flex flex-wrap justify-end gap-2">
                <Button variant="secondary" :disabled="processing" @click="confirming ? (confirming = false) : close()">
                    {{ confirming ? 'Kembali' : 'Batal' }}
                </Button>
                <Button
                    v-if="!confirming"
                    :disabled="!canProceed"
                    @click="confirming = true"
                >
                    Lanjutkan
                </Button>
                <Button v-else :disabled="processing" @click="submit">
                    {{ processing ? 'Menyimpan...' : 'Ya, Simpan' }}
                </Button>
            </div>
        </div>
    </div>
</template>
