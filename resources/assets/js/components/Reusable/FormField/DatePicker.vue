<template>
    <div class="position-relative" :class="classname">
        <label v-if="label" class="form-label fw-bold" :for="name">
            {{ label }}<span v-if="required" class="text-danger ms-1">*</span>
        </label>
        <VueDatePicker
            v-model:value="selectedValue"
            :type="type"
            :format="format"
            :value-type="format"
            :placeholder="placeholder"
            :disabled="disabled"
            :clearable="clearable"
            :range="range"
            :editable="editable"
            :confirm="confirm"
            :append-to-body="appendToBody"
            :popup-style="appendToBody ? {} : { top: '100%', left: 0 }"
            v-bind="disabledDate ? { 'disabled-date': disabledDate } : {}"
            :input-class="['form-control mx-input', { 'is-invalid': fieldError }]"
            :input-attr="{ required: required, id: name }"
            @change="onDateChange"
            @confirm="onDateChange"
        />
        <div v-if="fieldError" class="invalid-feedback d-block">{{ fieldError }}</div>
    </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import VueDatePicker from 'vue-datepicker-next'
import 'vue-datepicker-next/index.css'

const props = defineProps({
    name:         { type: String, required: true },
    label:        { type: String, default: '' },
    value:        { type: [String, Date, Array], default: null },
    onChange:     { type: Function, required: true },
    type:         { type: String, default: 'date' },
    format:       { type: String, default: 'YYYY-MM-DD' },
    placeholder:  { type: String, default: () => __('message.select_date') },
    disabled:     { type: Boolean, default: false },
    clearable:    { type: Boolean, default: true },
    range:        { type: Boolean, default: false },
    editable:     { type: Boolean, default: true },
    confirm:      { type: Boolean, default: false },
    disabledDate: { type: Function, default: null },
    required:     { type: Boolean, default: false },
    error:        { type: String, default: undefined },
    classname:    { type: String, default: 'mb-3' },
    // Open the calendar on top of the page, so a parent that scrolls (e.g. a table) can't cut it off
    appendToBody: { type: Boolean, default: false },
})

const fieldError = computed(() => props.error ?? '')

const selectedValue = ref(props.value ?? null)

function onDateChange(val) {
    props.onChange(val, props.name)
}

watch(() => props.value, (val) => { selectedValue.value = val ?? null })
</script>

<style>
/* Two classes, to beat the library's own width (210px) whichever stylesheet the build loads last */
.position-relative > .mx-datepicker { width: 100%; }

/* Fix Bootstrap 5 reboot overriding table styles inside the calendar */
.mx-table { border-collapse: separate !important; }
.mx-table td,
.mx-table th { padding: 0 !important; box-shadow: none !important; }

.mx-datepicker-popup { z-index: 9999 !important; }
</style>
