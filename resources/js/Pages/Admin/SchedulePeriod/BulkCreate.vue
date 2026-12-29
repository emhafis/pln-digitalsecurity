<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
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
import RotationCyclePreview from './Partials/RotationCyclePreview.vue';

const props = defineProps({
  units: { type: Array, default: () => [] },
  teams: { type: Array, default: () => [] },
  patterns: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  today: { type: String, default: '' },
});

const statusOptions = [
  { value: 'active', label: 'Aktif' },
  { value: 'completed', label: 'Selesai' },
];

const initialDate = props.filters.start_date || props.today || '';
const initialMonth = Number(initialDate.slice(5, 7)) || 1;
const initialYear = Number(initialDate.slice(0, 4)) || 2000;

const form = useForm({
  unit_id: props.filters.unit_id || (props.units.length === 1 ? props.units[0].value : null),
  month: initialMonth,
  year: initialYear,
  name: '',
  start_date: props.filters.start_date || '',
  end_date: '',
  status: 'active',
  teams: [],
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

const currentYear = new Date().getFullYear();
const yearOptions = Array.from({ length: 4 }, (_, i) => {
  const year = currentYear + i;
  return { value: year, label: String(year) };
});
if (!yearOptions.some((item) => Number(item.value) === Number(initialYear))) {
  yearOptions.unshift({ value: initialYear, label: String(initialYear) });
}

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

function syncPeriodDates() {
  const month = Number(form.month || 1);
  const year = Number(form.year || initialYear);
  const monthLabel = monthOptions.find((item) => Number(item.value) === month)?.label || '';
  form.name = `${monthLabel} ${year}`;
  form.start_date = `${year}-${pad(month)}-01`;
  form.end_date = `${year}-${pad(month)}-${pad(daysInMonth(year, month))}`;
}

watch([() => form.month, () => form.year], syncPeriodDates, { immediate: true });

const selectedTeamIds = ref([]);
const configuringTeamId = ref(null);
const lastLoadedUnit = ref(props.filters.unit_id ?? '');
const lastLoadedDate = ref(props.filters.start_date ?? '');

const filteredPatterns = computed(() => props.patterns);

const selectedTeams = computed(() =>
  props.teams.filter((team) => selectedTeamIds.value.includes(Number(team.value)))
);

const selectedCount = computed(() => selectedTeamIds.value.length);

function teamOptions() {
  return (props.teams || []).map((team) => ({
    value: String(team.value),
    label: team.label,
  }));
}

function patternOptions() {
  return [
    { value: '', label: 'Tanpa pola' },
    ...filteredPatterns.value.map((pattern) => ({
      value: String(pattern.value),
      label: pattern.label,
    })),
  ];
}

function patternById(id) {
  return filteredPatterns.value.find((item) => String(item.value) === String(id)) || null;
}

function cycleLengthFor(patternId) {
  return Number(patternById(patternId)?.cycle_length || 0);
}

function parseDate(value) {
  const raw = String(value || '');
  const match = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!match) return null;
  const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
  return Number.isNaN(date.getTime()) ? null : date;
}

function formatShortDate(date) {
  if (!date) return '-';
  const parts = new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: 'short' }).formatToParts(date);
  const day = (parts.find((part) => part.type === 'day')?.value || '').padStart(2, '0');
  const month = parts.find((part) => part.type === 'month')?.value || '';
  return `${day} ${month}`.trim();
}

function rotationDayOptions(patternId) {
  const pattern = patternById(patternId);
  const cycle = cycleLengthFor(patternId);
  if (!pattern || cycle < 1) {
    return [{ value: 1, label: 'Hari 1' }];
  }

  const details = Array.isArray(pattern.details) ? pattern.details : [];
  const start = parseDate(form.start_date);
  const options = [];

  for (let day = 1; day <= cycle; day++) {
    const detail = details.find((item) => Number(item.day_order) === day);
    const date = start ? new Date(start.getFullYear(), start.getMonth(), start.getDate() + (day - 1)) : null;
    const dateLabel = formatShortDate(date);
    const shiftName = detail?.shift_name || '-';
    const postName = detail?.post_name ? ` - ${detail.post_name}` : '';
    options.push({
      value: day,
      label: `Hari ${day} - ${dateLabel} (${shiftName}${postName})`,
    });
  }

  return options;
}

function isActiveMembership(membership, date) {
  if (!date) return false;
  if (membership.joined_at && membership.joined_at > date) return false;
  return !membership.left_at || membership.left_at >= date;
}

function activeMembersFor(team, date) {
  return (team.memberships || [])
    .filter((membership) => isActiveMembership(membership, date))
    .map((membership) => ({
      security_id: String(membership.security_id),
      full_name: membership.full_name || '-',
      registration_number: membership.registration_number || '',
      schedule_pattern_id: '',
      rotation_day: 1,
      start_offset: 0,
    }));
}

function ensureTeamState(team) {
  const existing = form.teams.find((item) => Number(item.security_team_id) === Number(team.value));
  if (!existing) {
    form.teams.push({
      security_team_id: Number(team.value),
      members: activeMembersFor(team, form.start_date).map((member, index) => ({
        ...member,
        sort_order: index,
      })),
    });
  }
}

function removeTeamState(teamId) {
  form.teams = form.teams.filter((item) => Number(item.security_team_id) !== Number(teamId));
}

function teamState(teamId) {
  return form.teams.find((item) => Number(item.security_team_id) === Number(teamId)) || null;
}

function toggleTeam(team) {
  const id = Number(team.value);
  if (selectedTeamIds.value.includes(id)) {
    selectedTeamIds.value = selectedTeamIds.value.filter((item) => item !== id);
    removeTeamState(id);
    if (Number(configuringTeamId.value) === id) configuringTeamId.value = null;
  } else {
    selectedTeamIds.value = [...selectedTeamIds.value, id];
    ensureTeamState(team);
  }
}

function openTeamConfig(team) {
  const id = Number(team.value);
  ensureTeamState(team);
  configuringTeamId.value = id;
}

function closeTeamConfig() {
  configuringTeamId.value = null;
}

const configuringTeam = computed(() =>
  props.teams.find((team) => Number(team.value) === Number(configuringTeamId.value)) || null
);

function isTeamSelected(teamId) {
  return selectedTeamIds.value.includes(Number(teamId));
}

function selectAllTeams() {
  selectedTeamIds.value = props.teams.map((team) => Number(team.value));
  props.teams.forEach((team) => ensureTeamState(team));
}

function clearAllTeams() {
  selectedTeamIds.value = [];
  form.teams = [];
  configuringTeamId.value = null;
}

function setPattern(member, value) {
  member.schedule_pattern_id = value;
  if (!value) {
    member.rotation_day = 1;
    member.start_offset = 0;
    return;
  }
  const cycle = cycleLengthFor(value);
  let day = Number(member.rotation_day || 1);
  if (!Number.isFinite(day) || day < 1) day = 1;
  if (cycle > 0 && day > cycle) day = 1;
  member.rotation_day = day;
  member.start_offset = day - 1;
}

function updateRotationDay(member, value) {
  const cycle = cycleLengthFor(member.schedule_pattern_id);
  let day = Number(value);
  if (!Number.isFinite(day) || day < 1) day = 1;
  if (cycle > 0 && day > cycle) day = cycle;
  member.rotation_day = day;
  member.start_offset = day - 1;
}

function moveMember(teamId, index, direction) {
  const state = teamState(teamId);
  if (!state) return;
  const target = index + direction;
  if (target < 0 || target >= state.members.length) return;
  const items = [...state.members];
  const [moved] = items.splice(index, 1);
  items.splice(target, 0, moved);
  state.members = items.map((member, i) => ({ ...member, sort_order: i }));
}

function submit() {
  form.transform((data) => ({
    unit_id: data.unit_id ? Number(data.unit_id) : null,
    name: data.name,
    start_date: data.start_date,
    end_date: data.end_date,
    status: data.status,
    teams: (data.teams || [])
      .filter((team) => selectedTeamIds.value.includes(Number(team.security_team_id)))
      .map((team) => ({
        security_team_id: Number(team.security_team_id),
        members: (team.members || []).map((member, index) => ({
          security_id: member.security_id ? Number(member.security_id) : null,
          schedule_pattern_id: member.schedule_pattern_id ? Number(member.schedule_pattern_id) : null,
          rotation_day: Number(member.rotation_day || 1),
          sort_order: index,
        })),
      })),
  })).post('/admin/schedule-period/bulk');
}

function reloadDependent() {
  const unitId = form.unit_id || '';
  const date = form.start_date || '';
  if (String(unitId) === String(lastLoadedUnit.value) && String(date) === String(lastLoadedDate.value)) {
    return;
  }
  lastLoadedUnit.value = unitId;
  lastLoadedDate.value = date;

  selectedTeamIds.value = [];
  form.teams = [];
  expandedTeams.value = [];

  if (!unitId) {
    return;
  }

  const query = { unit_id: unitId };
  if (date) query.start_date = date;

  window.location.assign(`/admin/schedule-period/bulk-create?${new URLSearchParams(query).toString()}`);
}

watch(() => form.unit_id, () => {
  selectedTeamIds.value = [];
  form.teams = [];
  expandedTeams.value = [];
  configuringTeamId.value = null;
  reloadDependent();
});

watch(() => form.start_date, () => {
  selectedTeamIds.value.forEach((id) => {
    const team = props.teams.find((item) => Number(item.value) === Number(id));
    if (!team) return;
    const state = teamState(id);
    if (state) {
      state.members = activeMembersFor(team, form.start_date).map((member, index) => ({
        ...member,
        sort_order: index,
      }));
    }
  });
  configuringTeamId.value = null;
  reloadDependent();
});

watch(selectedTeams, (teams) => {
  teams.forEach((team) => ensureTeamState(team));
}, { immediate: true });
</script>

<template>
  <AdminLayout title="Atur Jadwal per Pos">
    <div class="space-y-6">
      <PageHeader title="Buat Jadwal Massal" description="Buat jadwal untuk beberapa regu pada satu unit sekaligus."
        :breadcrumb="[
          { label: 'Penjadwalan', href: '/admin/schedule-period' },
          { label: 'Buat Jadwal Massal' },
        ]" />

      <FlashMessage />

      <Card>
        <form @submit.prevent="submit">
          <div v-if="props.units.length > 0 && !form.unit_id"
            class="mb-4 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            Pilih unit terlebih dahulu untuk memuat pos jaga, regu, dan pola rotasi.
          </div>

          <div class="space-y-5">

            <div class="hidden" aria-hidden="true">
              <Select v-model="form.status" :options="statusOptions" />
              <InputError :messages="form.errors?.status" />
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
              <div>
                <InputLabel value="Unit" :required="true" />
                <SearchSelect v-model="form.unit_id"
                  :options="props.units.map((item) => ({ value: String(item.value), label: item.label }))"
                  placeholder="Pilih unit..." search-placeholder="Cari unit..." />
                <InputError :messages="form.errors?.unit_id" />
              </div>
              <div>
                <InputLabel value="Bulan" :required="true" />
                <Select v-model="form.month" :options="monthOptions" />
                <InputError :messages="form.errors?.month" />
              </div>
              <div>
                <InputLabel value="Tahun" :required="true" />
                <Select v-model="form.year" :options="yearOptions" />
                <InputError :messages="form.errors?.year" />
              </div>
            </div>
            <div class="rounded-md border border-blue-100 bg-blue-50/50 px-4 py-3 text-xs text-blue-800">
              Ringkasan periode: {{ form.name }} ({{ form.start_date }} s/d {{ form.end_date }})
            </div>

            <div v-if="form.unit_id" class="space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                  <h3 class="text-sm font-semibold text-gray-800">
                    Regu Aktif pada Unit ({{ props.teams.length }})
                  </h3>
                  <p class="mt-0.5 text-[11px] text-slate-500">Centang regu yang akan diinput, lalu klik nama regu untuk
                    atur anggota.</p>
                </div>
                <div class="flex items-center gap-3 text-xs">
                  <span class="text-gray-500">
                    Dipilih: {{ selectedCount }}
                  </span>
                  <button type="button" class="text-blue-600 hover:text-blue-800" @click="selectAllTeams">
                    Pilih semua
                  </button>
                  <button type="button" class="text-gray-500 hover:text-gray-700" @click="clearAllTeams">
                    Hapus semua
                  </button>
                </div>
              </div>

              <div v-if="props.teams.length === 0"
                class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-500">
                Tidak ada regu aktif pada unit ini.
              </div>

              <div class="space-y-2">
                <div v-for="team in props.teams" :key="team.value"
                  class="flex items-center gap-3 rounded-md border px-3 py-2 transition"
                  :class="isTeamSelected(team.value) ? 'border-blue-200 bg-blue-50/40' : 'border-gray-200 hover:bg-gray-50'">
                  <input type="checkbox" class="h-4 w-4 rounded border-gray-300 text-blue-600"
                    :checked="isTeamSelected(team.value)" @change="toggleTeam(team)" />
                  <button type="button" class="min-w-0 flex-1 text-left" @click="openTeamConfig(team)">
                    <span class="block truncate text-sm font-medium text-gray-800">{{ team.label }}</span>
                    <span class="mt-0.5 block text-[11px] text-slate-500">
                      {{ (teamState(team.value)?.members || []).length }} anggota
                      <span v-if="isTeamSelected(team.value)" class="ml-1 text-blue-600">- Akan diinput</span>
                    </span>
                  </button>
                  <button type="button"
                    class="inline-flex items-center rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-[11px] font-medium text-slate-600 hover:bg-slate-50"
                    @click="openTeamConfig(team)">
                    Atur Anggota
                  </button>
                </div>
              </div>
            </div>

            <InputError :messages="form.errors?.teams" />
            <InputError :messages="form.errors?.start_date"
              v-if="form.errors?.start_date && selectedTeams.length > 0" />

            <div
              class="flex flex-col gap-3 border-t border-gray-100 pt-4 sm:flex-row sm:items-center sm:justify-between">
              <p class="text-xs text-gray-500">
                Jadwal belum disimpan. Periksa preview, lalu konfirmasi untuk membuat jadwal dan absensi.

              </p>
              <div class="flex justify-end gap-2">
                <Link href="/admin/schedule-period"
                  class="inline-flex items-center justify-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs text-gray-700 transition hover:bg-gray-50">
                  Batal
                </Link>
                <Button :disabled="form.processing || selectedTeams.length === 0" type="submit">
                  {{ form.processing ? 'Memproses...' : 'Lanjutkan ke Preview' }}
                </Button>
              </div>
            </div>
          </div>
        </form>
      </Card>

      <Teleport to="body">
        <div v-if="configuringTeam" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4"
          @click.self="closeTeamConfig">
          <div class="flex max-h-[90vh] w-full max-w-5xl flex-col overflow-hidden rounded-xl bg-white shadow-xl">
            <div class="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4">
              <div>
                <p class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Pengaturan Anggota per Regu
                </p>
                <h3 class="mt-1 text-base font-semibold text-slate-800">{{ configuringTeam.label }}</h3>
                <p class="mt-1 text-xs text-slate-500">
                  {{ (teamState(configuringTeam.value)?.members || []).length }} anggota aktif. Centang regu untuk ikut
                  disimpan.
                </p>
              </div>
              <div class="flex items-center gap-2">
                <button type="button"
                  class="inline-flex items-center rounded-md border px-3 py-1.5 text-xs font-medium transition"
                  :class="isTeamSelected(configuringTeam.value) ? 'border-blue-200 bg-blue-50 text-blue-700' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
                  @click="toggleTeam(configuringTeam)">
                  {{ isTeamSelected(configuringTeam.value) ? 'Dipilih untuk diinput' : 'Pilih regu ini' }}
                </button>
                <button type="button"
                  class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-slate-200 text-slate-500 hover:bg-slate-50"
                  aria-label="Tutup" @click="closeTeamConfig">
                  <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4">
                    <path
                      d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" />
                  </svg>
                </button>
              </div>
            </div>

            <div class="overflow-y-auto p-5">
              <InputError
                :messages="form.errors?.[`teams.${selectedTeams.findIndex(t => Number(t.value) === Number(configuringTeam.value))}.security_team_id`]" />

              <div class="space-y-3">
                <div v-for="(member, memberIndex) in (teamState(configuringTeam.value)?.members || [])"
                  :key="member.security_id + '-' + memberIndex"
                  class="rounded-md border border-slate-200/80 bg-white p-3">
                  <div
                    class="grid gap-3 sm:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1.4fr)_auto] sm:items-end">
                    <div class="sm:col-span-1">
                      <InputLabel :value="`Anggota #${memberIndex + 1}`" />
                      <TextInput :model-value="member.full_name" disabled />
                    </div>

                    <div>
                      <InputLabel value="Pola Rotasi" />
                      <Select v-model="member.schedule_pattern_id" :options="patternOptions()"
                        @update:model-value="(value) => setPattern(member, value)" />
                      <InputError
                        :messages="form.errors?.[`teams.${selectedTeams.findIndex(t => Number(t.value) === Number(configuringTeam.value))}.members.${memberIndex}.schedule_pattern_id`]" />
                    </div>

                    <div>
                      <InputLabel value="Hari Pertama Rotasi" />
                      <Select v-model="member.rotation_day" :options="rotationDayOptions(member.schedule_pattern_id)"
                        :disabled="!member.schedule_pattern_id"
                        @update:model-value="(value) => updateRotationDay(member, value)" />
                      <InputError
                        :messages="form.errors?.[`teams.${selectedTeams.findIndex(t => Number(t.value) === Number(configuringTeam.value))}.members.${memberIndex}.start_offset`]" />
                    </div>

                    <div class="flex items-center gap-1 pb-0.5 sm:justify-end">
                      <button type="button"
                        class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-slate-200 text-slate-500 transition hover:bg-slate-50 hover:text-slate-700 disabled:cursor-not-allowed disabled:opacity-40"
                        :disabled="memberIndex === 0" title="Naikkan urutan"
                        @click="moveMember(configuringTeam.value, memberIndex, -1)">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"
                          aria-hidden="true">
                          <path fill-rule="evenodd"
                            d="M9.47 6.47a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 1 1-1.06 1.06L10 8.06l-3.72 3.72a.75.75 0 0 1-1.06-1.06l4.25-4.25Z"
                            clip-rule="evenodd" />
                        </svg>
                      </button>
                      <button type="button"
                        class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-slate-200 text-slate-500 transition hover:bg-slate-50 hover:text-slate-700 disabled:cursor-not-allowed disabled:opacity-40"
                        :disabled="memberIndex === (teamState(configuringTeam.value)?.members || []).length - 1"
                        title="Turunkan urutan" @click="moveMember(configuringTeam.value, memberIndex, 1)">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"
                          aria-hidden="true">
                          <path fill-rule="evenodd"
                            d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z"
                            clip-rule="evenodd" />
                        </svg>
                      </button>
                    </div>
                  </div>

                  <div class="mt-2">
                    <RotationCyclePreview :pattern="patternById(member.schedule_pattern_id)"
                      :rotation-day="member.rotation_day" :start-date="form.start_date" />
                  </div>
                </div>

                <div v-if="(teamState(configuringTeam.value)?.members || []).length === 0"
                  class="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-500">
                  Tidak ada anggota aktif pada tanggal mulai periode.
                </div>
              </div>
            </div>

            <div class="flex items-center justify-end gap-2 border-t border-slate-100 px-5 py-3">
              <Button type="button" @click="closeTeamConfig">Selesai</Button>
            </div>
          </div>
        </div>
      </Teleport>
    </div>
  </AdminLayout>
</template>
