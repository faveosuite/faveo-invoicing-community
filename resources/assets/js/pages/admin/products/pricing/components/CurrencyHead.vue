<template>
    <!-- A price table's currency heading; its button opens the currency (fill empty prices, remove) -->
    <div class="pp-row flex-nowrap">
        <span translate="no">{{ cur }}</span>
        <span v-if="main" class="pp-note">{{ __('message.pricing_cur_main') }}</span>
        <action-button v-tooltip="__('message.pricing_manage')" variant="light" class="table_btn ms-auto" icon="fas fa-pen" :iconOnly="true" :label="`${__('message.pricing_manage')}: ${cur}`" @click="emit('edit')" />
    </div>
</template>

<script setup>
defineProps({
    cur:  { type: String, required: true },
    main: { type: Boolean, default: false }, // the first currency, which the others are filled from
})
const emit = defineEmits(['edit'])
</script>
