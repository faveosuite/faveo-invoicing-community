<template>
  <div v-for="gateway in gateways" :key="gateway.name" class="mb-3">
    <label class="d-flex align-items-center mb-0 clickable" :for="`gw_${gateway.name}`">
      <input :id="`gw_${gateway.name}`" v-model="selected" type="radio"
             class="me-2" name="payment_gateway" :value="gateway.name" />
      <!-- Logo missing: show the gateway's name instead -->
      <span v-if="missingLogos[gateway.name]" :class="nameClass">{{ gateway.name }}</span>
      <img v-else :src="`${baseUrl}/images/logo/${gateway.name}.png`" :alt="gateway.name" height="22"
           @error="missingLogos[gateway.name] = true" />
    </label>
    <p v-if="selected === gateway.name && gateway.processing_fee" class="mt-2 mb-0 ms-4" :class="feeClass">
      {{ __('message.processing_fee_note', { fee: gateway.processing_fee }) }}
    </p>
  </div>
</template>

<script setup>
import { reactive } from 'vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

defineProps({
  // [{ name, processing_fee }]
  gateways: { type: Array, required: true },
  nameClass: { type: String, default: 'font-weight-bold text-color-dark' },
  feeClass: { type: String, default: 'text-color-grey text-2' },
})

// The name of the chosen gateway.
const selected = defineModel({ type: String, default: null })

const baseUrl = useBaseUrl()
const missingLogos = reactive({})
</script>
