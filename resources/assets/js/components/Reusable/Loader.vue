<template>
    <!-- The status role and the hidden text let screen readers say "Loading…" instead of nothing -->
    <div class="p-0 d-flex justify-content-center" role="status">
        <FulfillingBouncingCircleSpinner :animationDuration="duration" :size="size" :color="color" aria-hidden="true" />
        <span class="visually-hidden">{{ __('message.loading') }}</span>
    </div>
</template>

<script setup>
import { FulfillingBouncingCircleSpinner } from 'epic-spinners'
import { __ } from '@/plugins/i18n'

defineProps({
    duration: { type: Number, default: 4000 },
    size:     { type: Number, default: 60 },
    color:    { type: String, default: '#1d78ff' },
})
</script>
