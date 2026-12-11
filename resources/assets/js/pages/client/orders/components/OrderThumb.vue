<template>
    <!-- The product image, else an icon for the kind of order (as on the order page) -->
    <span class="account-thumb" :class="`is-${order.kind}`">
        <img v-if="order.product_image && !failed" :src="order.product_image" alt="" width="40" height="40" @error="failed = true">
        <i v-else :class="ICONS[order.kind] ?? ICONS.self_hosted" aria-hidden="true"></i>
    </span>
</template>

<script setup>
import { ref } from 'vue'

defineProps({ order: { type: Object, required: true } })
const ICONS  = { self_hosted: 'fas fa-server', cloud: 'fas fa-cloud', service: 'fas fa-handshake' }
const failed = ref(false)
</script>
