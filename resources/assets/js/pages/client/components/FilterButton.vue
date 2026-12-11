<template>
    <!-- Opens the list's filter panel; the badge says how many filters are on -->
    <button type="button" class="btn btn-light btn-sm filter-btn" :class="{ 'is-open': open }" :aria-expanded="open ? 'true' : 'false'" :aria-controls="controls || undefined">
        <i class="fas fa-filter" aria-hidden="true"></i>{{ __('message.filter') }}
        <span v-if="count" class="filter-btn-count">{{ count }}</span>
    </button>
</template>

<script setup>
defineProps({
    open:  { type: Boolean, default: false },
    count: { type: Number, default: 0 },
    controls: { type: String, default: '' }, // the filter panel's id
})
</script>
