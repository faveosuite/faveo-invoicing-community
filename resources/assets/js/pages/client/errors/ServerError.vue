<template>
    <ErrorPage code="500" :title="__('message.server_error_desc')" retry />
</template>

<script setup>
import ErrorPage from './ErrorPage.vue'
</script>
