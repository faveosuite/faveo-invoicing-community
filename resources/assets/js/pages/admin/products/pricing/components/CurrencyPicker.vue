<template>
    <!-- The currencies every billing option is priced in -->
    <div class="row g-2 align-items-center mb-3">
        <div class="col-md-auto">
            <span class="form-label fw-bold mb-0">{{ __('message.pricing_currencies') }}</span>
        </div>
        <div class="col-md d-flex flex-wrap gap-2">
            <span v-for="cur in currencies" :key="cur" class="badge bg-secondary d-inline-flex align-items-center gap-1" translate="no">
                {{ cur }}
                <button v-if="currencies.length > 1" type="button" class="btn btn-link btn-sm p-1 lh-1 text-white" :aria-label="`${__('message.remove')} ${cur}`" @click="emit('remove', cur)">
                    <i class="fas fa-xmark" aria-hidden="true"></i>
                </button>
            </span>
        </div>
        <div v-if="addable.length" class="col-md-4">
            <DynamicSelect name="add_currency" classname="mb-0" :elements="addable" :value="null" :placeholder="`+ ${__('message.add_currency')}`"
                           :ariaLabel="__('message.add_currency')" :onChange="o => o && emit('add', o.id)" />
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

const props = defineProps({
    currencies: { type: Array, required: true }, // codes in use
    all:        { type: Array, required: true }, // [{ id: code, name }]
})
const emit = defineEmits(['add', 'remove'])

const addable = computed(() => props.all.filter(c => !props.currencies.includes(c.id)))
</script>
