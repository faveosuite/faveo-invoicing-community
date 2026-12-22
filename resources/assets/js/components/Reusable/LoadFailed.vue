<template>
    <div class="d-flex flex-wrap align-items-center gap-2" role="alert" data-test="load-failed">
        <span class="text-danger">{{ message }}</span>
        <button type="button" class="btn btn-sm btn-light" data-test="load-retry" @click="$emit('retry')">
            <i class="fas fa-redo me-1" aria-hidden="true"></i>{{ __('message.retry') }}
        </button>
    </div>
</template>

<script setup>
// Stands in for content whose request failed, so a failure is never shown as empty or still loading.
defineProps({
    message: { type: String, required: true },
})
defineEmits(['retry'])
</script>
