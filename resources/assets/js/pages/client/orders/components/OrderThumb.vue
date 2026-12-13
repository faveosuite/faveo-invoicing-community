<template>
    <!-- The product image, else an icon for the kind of order (as on the order page) -->
    <span class="inline-flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-solid border-rule-soft bg-portal-tint text-portal-header">
        <img v-if="order.product_image && !failed" :src="order.product_image" alt="" width="40" height="40" class="size-full object-contain" @error="failed = true">
        <mat-icon v-else :icon="ICONS[order.kind] ?? ICONS.self_hosted" aria-hidden="true" />
    </span>
</template>

<script setup>
import { ref } from 'vue'

defineProps({ order: { type: Object, required: true } })
const ICONS  = { self_hosted: 'fas fa-server', cloud: 'fas fa-cloud', service: 'fas fa-headset' }
const failed = ref(false)
</script>
