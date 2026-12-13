<template>
    <ErrorPage code="403" :title="__('message.access_denied_desc')" />
</template>

<script setup>
import ErrorPage from './ErrorPage.vue'
</script>
