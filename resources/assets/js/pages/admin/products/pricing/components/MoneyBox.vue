<template>
    <!-- One amount in a table cell: its currency (or %) first, then the number. TextField puts a unit after the box only. -->
    <div>
        <div class="pp-money" :class="{ 'pp-changed': changed, 'pp-bad': note }">
            <span translate="no">{{ prefix }}</span>
            <input :id="id" :name="name" type="number" min="0" :step="step" :inputmode="step === 1 ? 'numeric' : 'decimal'" autocomplete="off"
                   :class="{ 'is-invalid': note }" :placeholder="placeholder" :aria-label="label" :aria-invalid="note ? 'true' : undefined"
                   :aria-describedby="note ? `${id}-error` : undefined" :value="value" @input="emit('input', $event.target.value)">
        </div>
        <small v-if="note" :id="`${id}-error`" class="pp-reason">{{ note }}</small>
    </div>
</template>

<script setup>
defineProps({
    id:          { type: String, required: true },
    name:        { type: String, required: true },
    prefix:      { type: String, required: true },
    value:       { type: String, default: '' },
    label:       { type: String, required: true },
    note:        { type: String, default: null },   // what to fix in it
    changed:     { type: Boolean, default: false }, // edited since the last save
    placeholder: { type: String, default: '—' },
    step:        { type: [Number, String], default: 1 },
})
const emit = defineEmits(['input'])
</script>
