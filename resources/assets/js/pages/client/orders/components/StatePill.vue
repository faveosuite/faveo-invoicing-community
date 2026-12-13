<template>
    <span class="inline-flex items-center rounded-full px-2.5 py-1 text-[12px] font-semibold whitespace-nowrap" :class="TONES[state] ?? TONES.muted">{{ __(`message.order_state_${state || 'active'}`) }}</span>
</template>

<script setup>
import { __ } from '@/plugins/i18n'

defineProps({ state: { type: String, default: 'active' } })
const TONES = {
    active: 'bg-green-700 text-white',
    expired: 'bg-amber-50 text-amber-700',
    terminated: 'bg-red-50 text-red-700',
    muted: 'bg-portal-chip text-ink-2',
}
</script>
