<template>
    <span class="order-pill" :class="`order-pill-${TONES[state] ?? 'muted'}`"><span class="order-dot"></span>{{ __(`message.order_state_${state || 'active'}`) }}</span>
</template>

<script setup>
import { __ } from '@/plugins/i18n'

defineProps({ state: { type: String, default: 'active' } })
const TONES = { active: 'good', expired: 'warn', terminated: 'bad' }
</script>
