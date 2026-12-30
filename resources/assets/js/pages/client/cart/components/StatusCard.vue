<template>
  <!-- A whole-page message: empty cart, nothing found, something failed. Icon, words, one way on. -->
  <div class="client-panel-card flex flex-col items-center px-6 py-12 text-center">
    <span class="flex size-14 items-center justify-center rounded-full bg-portal-tint text-[22px] text-portal-header" aria-hidden="true">
      <mat-icon :icon="icon" />
    </span>
    <component :is="headingTag" v-if="title" class="m-0 mt-4 text-[18px] leading-6 font-semibold text-ink-1">{{ title }}</component>
    <p class="m-0 mt-2 text-sm text-ink-3" :role="alert ? 'alert' : undefined">{{ text }}</p>
    <RouterLink :to="to" :class="[alt ? 'client-btn-alt' : 'client-btn', 'mt-5']">{{ linkLabel }}</RouterLink>
  </div>
</template>

<script setup>
defineProps({
  icon:       { type: String, required: true },
  title:      { type: String, default: '' },
  headingTag: { type: String, default: 'h2' },
  text:       { type: String, default: '' },
  // The text is an error: read it out at once
  alert:      { type: Boolean, default: false },
  to:         { type: String, required: true },
  linkLabel:  { type: String, required: true },
  // The quieter button, for a way back rather than a way on
  alt:        { type: Boolean, default: false },
})
</script>
