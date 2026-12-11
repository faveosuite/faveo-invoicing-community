<template>
  <!-- − value + (Bootstrap input group) -->
  <div class="input-group input-group-sm co-stepper">
    <button type="button" class="btn btn-outline-secondary"
            :aria-label="`${__('message.decrease')} ${label}`"
            :disabled="value <= min"
            @click="emit('change', value - 1)">−</button>
    <!-- Shown value only: the − / + buttons change it, so it's not a Tab stop -->
    <input type="text" class="form-control text-center tabular-nums" :value="value" :aria-label="label" readonly tabindex="-1">
    <button type="button" class="btn btn-outline-secondary"
            :aria-label="`${__('message.increase')} ${label}`"
            :disabled="value >= max"
            @click="emit('change', value + 1)">+</button>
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
</script>

<style scoped>
.co-stepper { width: 128px; flex-wrap: nowrap; }
.co-stepper .btn { touch-action: manipulation; width: 36px; min-height: 36px; padding: 0; border-color: var(--c-line-strong); color: var(--dark); background: #fff; }
.co-stepper .btn:hover:not(:disabled) { background: var(--c-bg); }
.co-stepper .form-control { background: #fff; border-color: var(--c-line-strong); font-weight: 600; }
</style>
