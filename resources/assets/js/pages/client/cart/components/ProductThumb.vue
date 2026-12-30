<template>
  <!-- A product's picture, or a box icon when it has none -->
  <span class="flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-solid border-rule-soft bg-page text-xl text-ink-4" aria-hidden="true">
    <img v-if="src" :src="src" alt="" width="56" height="56" class="size-full object-contain">
    <mat-icon v-else icon="fas fa-box" />
  </span>
</template>

<script setup>
defineProps({ src: { type: String, default: '' } })
</script>
