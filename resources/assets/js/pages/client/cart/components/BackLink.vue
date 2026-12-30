<template>
  <!-- The "back" link above the cart and checkout -->
  <RouterLink :to="to" class="mb-3 inline-flex items-center gap-2 text-[13px] font-medium text-portal-header no-underline hover:underline">
    <mat-icon icon="fas fa-arrow-left" class="icon-flip" />{{ label }}
  </RouterLink>
</template>

<script setup>
defineProps({
  to:    { type: String, required: true },
  label: { type: String, required: true },
})
</script>
