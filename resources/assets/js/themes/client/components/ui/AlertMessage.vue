<template>
  <!-- Billing stand-in: the alert passes an already-sanitised HTML string (sanitizeAlertHtml). -->
  <div v-html="data"></div> <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
</template>

<script setup>
defineProps({ data: { type: [String, Object], default: '' } })
</script>
