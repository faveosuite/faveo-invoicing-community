<template>
  <!-- − value + : the buttons change it; the number is shown, not typed -->
  <div class="inline-flex h-8 items-stretch justify-self-center overflow-hidden rounded-md border border-solid border-rule bg-surface" role="group" :aria-label="label">
    <button type="button" :class="btn"
            :aria-label="`${__('message.decrease')} ${label}`"
            :disabled="value <= min"
            @click="emit('change', value - 1)"><mat-icon icon="fas fa-minus" /></button>
    <input type="text" class="w-10 border-0 bg-transparent p-0 text-center text-[13px] font-semibold text-ink-1 tabular-nums outline-none"
           :value="value" :aria-label="label" readonly tabindex="-1">
    <button type="button" :class="btn"
            :aria-label="`${__('message.increase')} ${label}`"
            :disabled="value >= max"
            @click="emit('change', value + 1)"><mat-icon icon="fas fa-plus" /></button>
  </div>
</template>

<script setup>
import { __ } from '@/plugins/i18n'

defineProps({
  value: { type: Number, required: true },
  min:   { type: Number, default: 1 },
  max:   { type: Number, default: Infinity },
  label: { type: String, default: '' },
})
const emit = defineEmits(['change'])

const btn = 'flex w-8 cursor-pointer items-center justify-center border-0 bg-transparent text-[12px] text-ink-2 hover:bg-page focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-portal-header disabled:cursor-not-allowed disabled:opacity-40'
</script>
