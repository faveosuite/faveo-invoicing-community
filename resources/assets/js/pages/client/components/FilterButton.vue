<template>
    <!-- Opens the list's filter panel (in the table toolbar, after Sort By); the badge says how many filters are on -->
    <button type="button" class="client-table-action client-table-action-sm relative" :class="{ 'border-portal-header text-portal-header': open }"
            :aria-expanded="open ? 'true' : 'false'" :aria-controls="controls || undefined"
            :aria-label="__('message.filter')" v-tooltip="__('message.filter')">
        <i class="fas fa-filter" aria-hidden="true"></i>
        <span v-if="count" class="absolute -end-1.5 -top-1.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-portal-header px-1 text-[10px] font-semibold text-white">{{ count }}</span>
    </button>
</template>

<script setup>
defineProps({
    open:  { type: Boolean, default: false },
    count: { type: Number, default: 0 },
    controls: { type: String, default: '' }, // the filter panel's id
})
</script>
