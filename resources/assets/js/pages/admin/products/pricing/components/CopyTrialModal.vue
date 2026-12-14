<template>
    <!-- Fills the free trial with one billing option's features, once: says what it replaces, then one choice -->
    <AppModal :showModal="true" :onClose="() => emit('close')" :containerStyle="{ maxWidth: '560px' }">
        <template #title><h4>{{ __('message.pricing_trial_copy_title') }}</h4></template>
        <template #fields>
            <p class="text-muted mb-3">{{ __('message.pricing_trial_copy_intro') }}</p>
            <RadioButton name="copy_from" :label="__('message.pricing_trial_copy_from')" :value="from" :options="rows.map(r => ({ name: r.label, value: r.key }))"
                         :onChange="v => (from = v)" classname="mb-0" />
        </template>
        <template #controls>
            <action-button icon="fas fa-copy" :label="__('message.pricing_trial_copy_button')" :disabled="!from" @click="emit('copy', rows.find(r => r.key === from))" />
        </template>
    </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'

const props = defineProps({
    rows: { type: Array, required: true }, // the billing options on sale: { key, label, term }
})
const emit = defineEmits(['copy', 'close'])
const from = ref(props.rows[0]?.key ?? '')
</script>
