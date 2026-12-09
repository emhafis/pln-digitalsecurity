<script setup>
import InputLabel from '@/Components/Admin/InputLabel.vue';
import InputError from '@/Components/Admin/InputError.vue';
import TextInput from '@/Components/Admin/TextInput.vue';
import SearchSelect from '@/Components/Admin/SearchSelect.vue';
import Select from '@/Components/Admin/Select.vue';

defineProps({
  form: { type: Object, required: true },
  units: { type: Array, default: () => [] },
  unitName: { type: String, default: '' },
  identityLocked: { type: Boolean, default: false },
});

const statusOptions = [
  { value: '1', label: 'Aktif' },
  { value: '0', label: 'Nonaktif' },
];

const teamNameOptions = ['A', 'B', 'C', 'D', 'E', 'F'].map((code) => ({
  value: `Regu ${code}`,
  label: `Regu ${code}`,
}));
</script>

<template>
  <div class="grid gap-4 sm:grid-cols-2">
    <div v-if="identityLocked" class="sm:col-span-2">
      <div class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-700" role="alert">
        Nama/kode dan unit regu tidak dapat diubah karena regu sudah memiliki riwayat anggota atau periode jadwal.
      </div>
    </div>

    <div>
      <InputLabel value="Unit" :required="true" />
      <TextInput v-if="identityLocked" :model-value="unitName || '-'" disabled />
      <SearchSelect v-else v-model="form.unit_id" :options="units" placeholder="Pilih unit..." search-placeholder="Cari unit..." />
      <InputError :messages="form.errors?.unit_id" />
    </div>

    <div>
      <InputLabel value="Nama Regu" :required="true" />
      <TextInput v-if="identityLocked" :model-value="form.name" disabled />
      <SearchSelect v-else v-model="form.name" :options="teamNameOptions" placeholder="Pilih regu..." search-placeholder="Cari regu..." />
      <p class="mt-1 text-xs text-gray-500">Kode regu dibuat otomatis oleh sistem berdasarkan pilihan nama.</p>
      <InputError :messages="form.errors?.name" />
    </div>

    <div>
      <InputLabel value="Status" />
      <Select id="is_active" :model-value="form.is_active ? '1' : '0'" :options="statusOptions" @update:model-value="form.is_active = $event === '1'" />
      <p class="mt-1 text-xs text-gray-500">Regu nonaktif tidak dapat menerima anggota baru atau digunakan untuk periode jadwal baru.</p>
      <InputError :messages="form.errors?.is_active" />
    </div>

    <div class="sm:col-span-2">
      <InputLabel value="Deskripsi" />
      <textarea id="description" v-model="form.description" rows="3" maxlength="2000"
        class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-[#155e75]"
        placeholder="Keterangan tambahan tentang regu (opsional)" />
      <InputError :messages="form.errors?.description" />
    </div>
  </div>
</template>
