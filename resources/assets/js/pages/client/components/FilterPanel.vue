<template>
    <!-- The list's filter panel, a soft box under the table's search row: the page puts its fields in the slot; Apply / Reset here -->
    <form v-if="open" :id="id || undefined" class="rounded-lg border border-solid border-rule-soft bg-page p-4" @submit.prevent="$emit('apply')">
        <div class="grid gap-x-4 sm:grid-cols-2 lg:grid-cols-3"><slot /></div>
        <div class="mt-1 flex justify-end gap-2">
            <button type="button" class="client-btn-alt client-btn-sm" @click="$emit('reset')">{{ __('message.reset') }}</button>
            <button type="submit" class="client-btn client-btn-sm">{{ __('message.apply') }}</button>
        </div>
    </form>
</template>

<script setup>
defineProps({ open: { type: Boolean, default: false }, id: { type: String, default: '' } })
defineEmits(['apply', 'reset'])
</script>
