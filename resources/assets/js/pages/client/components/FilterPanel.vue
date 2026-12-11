<template>
    <!-- The list's filter panel: the page puts its fields in the slot; Apply / Reset here -->
    <form v-if="open" :id="id || undefined" class="filter-panel" @submit.prevent="$emit('apply')">
        <div class="filter-panel-fields"><slot /></div>
        <div class="filter-panel-actions">
            <button type="button" class="btn btn-light btn-sm" @click="$emit('reset')">{{ __('message.reset') }}</button>
            <button type="submit" class="btn btn-primary btn-sm">{{ __('message.apply') }}</button>
        </div>
    </form>
</template>

<script setup>
defineProps({ open: { type: Boolean, default: false }, id: { type: String, default: '' } })
defineEmits(['apply', 'reset'])
</script>
