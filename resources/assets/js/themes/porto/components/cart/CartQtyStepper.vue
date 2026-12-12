<template>
  <!-- − value + : the buttons change it; the number is shown, not typed -->
  <div class="co-stepper" role="group" :aria-label="label">
    <button type="button" class="co-stepper-btn"
            :aria-label="`${__('message.decrease')} ${label}`"
            :disabled="value <= min"
            @click="emit('change', value - 1)"><i class="fas fa-minus" aria-hidden="true"></i></button>
    <input type="text" class="co-stepper-value" :value="value" :aria-label="label" readonly tabindex="-1">
    <button type="button" class="co-stepper-btn"
            :aria-label="`${__('message.increase')} ${label}`"
            :disabled="value >= max"
            @click="emit('change', value + 1)"><i class="fas fa-plus" aria-hidden="true"></i></button>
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
