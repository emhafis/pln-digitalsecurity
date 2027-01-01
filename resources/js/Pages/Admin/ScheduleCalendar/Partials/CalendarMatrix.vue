<script setup>
import { computed } from 'vue';

const props = defineProps({
    days: { type: Array, default: () => [] },
    rows: { type: Array, default: () => [] },
});

const emit = defineEmits(['select']);

const people = computed(() => {
    const map = new Map();
    for (const row of props.rows) {
        const key = String(row.security_id ?? row.full_name ?? '-');
        if (!map.has(key)) {
            map.set(key, {
                key,
                security_id: row.security_id,
                full_name: row.full_name ?? '-',
                registration_number: row.registration_number ?? '',
                member_sort_order: row.member_sort_order ?? null,
            });
        } else {
            const current = map.get(key);
            const nextOrder = row.member_sort_order ?? null;
            if (nextOrder !== null && (current.member_sort_order === null || nextOrder < current.member_sort_order)) {
                current.member_sort_order = nextOrder;
            }
        }
    }
    return Array.from(map.values()).sort((a, b) => {
        const ao = a.member_sort_order;
        const bo = b.member_sort_order;
        if (ao !== null && bo !== null && ao !== bo) return ao - bo;
        if (ao !== null && bo === null) return -1;
        if (ao === null && bo !== null) return 1;
        return a.full_name.localeCompare(b.full_name, 'id');
    });
});

const cellMap = computed(() => {
    const map = new Map();
    for (const row of props.rows) {
        const key = `${row.security_id}|${row.date}`;
        if (!map.has(key)) map.set(key, []);
        map.get(key).push(row);
    }
    return map;
});

function cellRows(person, day) {
    return cellMap.value.get(`${person.security_id}|${day.date}`) || [];
}

function cellCode(person, day) {
    const items = cellRows(person, day);
    if (items.length === 0) return '';
    const codes = [...new Set(items.map((row) => row.rotation_code || row.shift_code || '-').filter(Boolean))];
    return codes.join('/');
}

function cellTitle(person, day) {
    const items = cellRows(person, day);
    if (items.length === 0) return `${person.full_name} - ${day.date}`;
    return items.map((row) => {
        const code = row.rotation_code || row.shift_code || '-';
        const shift = row.shift_name || '-';
        const time = row.shift_time ? ` (${row.shift_time})` : '';
        const post = row.post_name ? ` - ${row.post_name}` : '';
        return `${person.full_name} | ${row.date_label || day.date} | ${code} | ${shift}${time}${post}`;
    }).join('\n');
}

function cellClass(person, day) {
    const items = cellRows(person, day);
    if (items.length === 0) return 'text-slate-300';
    if (items.some((row) => row.is_off)) return 'bg-slate-50 text-slate-500';
    return 'text-slate-700 hover:bg-blue-50';
}

function onSelect(person, day) {
    const items = cellRows(person, day);
    if (items.length > 0) emit('select', items[0]);
}
</script>

<template>
    <div class="overflow-x-auto rounded-lg border border-gray-200">
        <table class="min-w-max w-full border-separate border-spacing-0 text-xs">
            <thead>
                <tr>
                    <th class="sticky left-0 z-20 border-b border-r border-gray-200 bg-gray-50 px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wider text-gray-500 shadow-[2px_0_0_0_rgba(229,231,235,1)]">
                        Satpam
                    </th>
                    <th
                        v-for="day in days"
                        :key="day.date"
                        class="min-w-[42px] border-b border-r border-gray-200 px-1.5 py-2 text-center text-[11px] font-semibold text-gray-500 last:border-r-0"
                        :class="[
                            day.is_today ? 'bg-blue-50 text-blue-700' : 'bg-gray-50',
                            day.is_weekend && !day.is_today ? 'bg-slate-100' : '',
                        ]"
                        :title="day.date"
                    >
                        <div>{{ day.day }}</div>
                        <div class="text-[9px] font-normal text-gray-400">{{ day.weekday }}</div>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="person in people" :key="person.key" class="group odd:bg-white even:bg-gray-50">
                    <td class="sticky left-0 z-10 border-b border-r border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-800 whitespace-nowrap shadow-[2px_0_0_0_rgba(229,231,235,1)] group-even:bg-gray-50">
                        <div>{{ person.full_name }}</div>
                        <div v-if="person.registration_number" class="text-[10px] font-normal text-gray-400">{{ person.registration_number }}</div>
                    </td>
                    <td
                        v-for="day in days"
                        :key="`${person.key}-${day.date}`"
                        class="border-b border-r border-gray-100 px-1 py-1.5 text-center last:border-r-0"
                        :class="day.is_weekend ? 'bg-slate-50/40' : ''"
                    >
                        <button
                            v-if="cellRows(person, day).length > 0"
                            type="button"
                            class="mx-auto inline-flex min-w-[2rem] items-center justify-center rounded px-1.5 py-1 text-[11px] font-semibold transition"
                            :class="cellClass(person, day)"
                            :title="cellTitle(person, day)"
                            @click="onSelect(person, day)"
                        >
                            {{ cellCode(person, day) }}
                        </button>
                        <span v-else class="text-[11px] text-slate-200">-</span>
                    </td>
                </tr>
                <tr v-if="people.length === 0">
                    <td :colspan="days.length + 1" class="px-4 py-8 text-center text-sm text-gray-500">
                        Tidak ada data jadwal.
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
