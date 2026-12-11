<template>
    <!-- compact: just ‹ › arrow buttons (the client panel's toolbar pager) -->
    <div v-if="compact" class="arrow-pager">
        <button type="button" :disabled="currentPage <= 1" :aria-label="__('message.previous')" :title="__('message.previous')" @click="go(currentPage - 1)">
            <i class="fas fa-chevron-left" aria-hidden="true"></i>
        </button>
        <button type="button" :disabled="currentPage >= totalPages" :aria-label="__('message.next')" :title="__('message.next')" @click="go(currentPage + 1)">
            <i class="fas fa-chevron-right" aria-hidden="true"></i>
        </button>
    </div>
    <div v-else-if="totalPages > 1" class="simple-pagination pt-2">
        <button type="button" class="btn btn-primary" @click="go(currentPage - 1)" :disabled="currentPage <= 1">
            <i class="fas fa-arrow-left" aria-hidden="true"></i> &nbsp; {{ __('message.previous') }}
        </button>
        <button type="button" class="btn btn-primary" @click="go(currentPage + 1)" :disabled="currentPage >= totalPages">
            {{ __('message.next') }} &nbsp; <i class="fas fa-arrow-right" aria-hidden="true"></i>
        </button>
    </div>
</template>

<script setup>
const props = defineProps({
    currentPage: { type: Number, required: true },
    totalPages:  { type: Number, required: true },
    compact:     { type: Boolean, default: false },
})

const emit = defineEmits(['change'])

function go(page) {
    if (page < 1 || page > props.totalPages || page === props.currentPage) return
    emit('change', page)
}
</script>
