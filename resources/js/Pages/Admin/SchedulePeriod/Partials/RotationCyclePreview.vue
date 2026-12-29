<script setup>
import { computed } from 'vue';

const props = defineProps({
    pattern: { type: Object, default: null },
    rotationDay: { type: [Number, String], default: 1 },
    startDate: { type: String, default: '' },
});

const cycleLength = computed(() => {
    const length = Number(props.pattern?.cycle_length) || 0;
    if (length > 0) {
        return length;
    }

    return Array.isArray(props.pattern?.details) ? props.pattern.details.length : 0;
});

const orderedDetails = computed(() => {
    const details = Array.isArray(props.pattern?.details) ? [...props.pattern.details] : [];
    const cycle = cycleLength.value || details.length;

    if (details.length === 0 || cycle < 1) {
        return [];
    }

    let start = Math.floor(Number(props.rotationDay) || 1);
    if (start < 1) start = 1;
    if (start > cycle) start = cycle;

    return details
        .map((detail) => {
            const day = Number(detail.day_order);
            const position = (((day - start) % cycle) + cycle) % cycle;

            return {
                ...detail,
                day_order: day,
                position,
                date_label: formatDateLabel(position),
            };
        })
        .sort((a, b) => a.position - b.position);
});

const toneClasses = {
    blue: {
        box: 'border-blue-200 bg-blue-50',
        date: 'text-blue-600',
        shift: 'text-blue-800',
    },
    amber: {
        box: 'border-amber-200 bg-amber-50',
        date: 'text-amber-600',
        shift: 'text-amber-800',
    },
    indigo: {
        box: 'border-indigo-200 bg-indigo-50',
        date: 'text-indigo-600',
        shift: 'text-indigo-800',
    },
    gray: {
        box: 'border-gray-200 bg-gray-50',
        date: 'text-gray-500',
        shift: 'text-gray-700',
    },
};

function formatDateLabel(offset) {
    const raw = String(props.startDate || '');
    const match = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);

    if (! match) {
        return '—';
    }

    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    date.setDate(date.getDate() + offset);

    const parts = new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
    }).formatToParts(date);

    const day = (parts.find((part) => part.type === 'day')?.value || '').padStart(2, '0');
    const month = parts.find((part) => part.type === 'month')?.value || '';

    return `${day} ${month}`.trim();
}

function isDayOff(detail) {
    return detail.shift_type === 'day_off';
}

function shiftTone(detail) {
    if (isDayOff(detail)) {
        return 'gray';
    }

    const name = String(detail.shift_name || '').toLowerCase();

    if (name.includes('pagi')) return 'blue';
    if (name.includes('siang')) return 'amber';
    if (name.includes('malam')) return 'indigo';

    return 'gray';
}

function boxTitle(detail) {
    const parts = [detail.shift_name || '-'];
    if (! isDayOff(detail) && detail.post_name) {
        parts.push(detail.post_name);
    }

    return `${detail.date_label} - ${parts.join(' | ')}`;
}
</script>

<template>
    <div v-if="orderedDetails.length > 0" class="flex flex-wrap gap-1.5">
        <span
            v-for="detail in orderedDetails"
            :key="detail.day_order"
            class="inline-flex min-h-[3.1rem] w-[6.75rem] shrink-0 flex-col rounded-lg border px-2.5 py-1.5 leading-tight shadow-[0_1px_1px_rgba(15,23,42,0.03)]"
            :class="toneClasses[shiftTone(detail)].box"
            :title="boxTitle(detail)"
        >
            <span class="flex items-center justify-between gap-1">
                <span
                    class="text-[10px] font-medium tracking-wide"
                    :class="toneClasses[shiftTone(detail)].date"
                >
                    {{ detail.date_label }}
                </span>
                <span class="h-1.5 w-1.5 rounded-full" :class="toneClasses[shiftTone(detail)].dot" />
            </span>
            <span
                class="mt-0.5 truncate text-[11px] font-semibold"
                :class="toneClasses[shiftTone(detail)].shift"
            >
                {{ detail.shift_name || '-' }}
            </span>
            <span
                v-if="!isDayOff(detail)"
                class="mt-0.5 truncate text-[9px] text-slate-400"
            >
                {{ detail.post_name || '-' }}
            </span>
        </span>
    </div>
    <p v-else class="text-xs text-slate-500">Pilih pola rotasi untuk melihat preview</p>
</template>
