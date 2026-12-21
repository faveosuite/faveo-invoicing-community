<template>
    <div class="mb-3">
        <label v-if="label" class="form-label fw-bold" :for="name">
            {{ label }}<span v-if="required && !hideRequiredMark" class="text-danger ms-1">*</span>
        </label>
        <input
            ref="phoneRef"
            :id="name"
            :name="name"
            type="tel"
            autocomplete="tel-national"
            :class="['form-control', { 'is-invalid': fieldError }]"
            :value="value"
            @input="onInput"
            @keypress="numbersOnly"
            @blur="onBlur"
        />
        <div v-if="fieldError" class="invalid-feedback d-block">{{ fieldError }}</div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, inject } from 'vue'

// Hidden where every field is required (auth pages, see AuthLayout).
const hideRequiredMark = inject('hideRequiredMark', false)
import intlTelInput from 'intl-tel-input/intlTelInputWithUtils'
import http from '@/plugins/axios'

const props = defineProps({
    name:           { type: String, required: true },
    label:          { type: String, default: '' },
    value:          { type: [String, Number], default: '' },
    required:       { type: Boolean, default: false },
    onChange:       { type: Function, default: () => {} },
    initialCountry: { type: String, default: 'auto' },
    error:          { type: String, default: undefined },
})

const emit = defineEmits(['countryChange'])

const localError = ref('')
const fieldError = computed(() => props.error ?? localError.value)

const phoneRef = ref(null)
let iti = null

function onInput(e) {
    localError.value = ''
    // intl-tel-input rewrites the box in its own input listener, which runs after this one
    // (a pasted "+91 95005 75754" becomes "9500575754" and the dial code moves to the flag).
    // Read the value once it has, or the form keeps "+91 …" and the page sends "+91 +91 …".
    const input = e.target
    setTimeout(() => props.onChange(input.value, props.name))
}

// Validate the settled value on blur (not per keystroke) — an in-progress
// number looks "invalid" on every partial digit, so checking mid-typing
// would flag a number the user hasn't finished entering yet.
function onBlur() {
    if (!iti || !props.value) {
        localError.value = ''
        return
    }
    localError.value = iti.isValidNumberPrecise()
        ? ''
        : __('validation.phone_number', { attribute: props.label || __('message.mobile') })
    return !localError.value
}

// Lets a parent run the same number check on submit, not just on blur.
defineExpose({ validate: onBlur })

function numbersOnly(e) {
    const code = e.which ?? e.keyCode
    if (code > 31 && (code < 48 || code > 57)) e.preventDefault()
}

function emitCountry() {
    if (!iti) return
    const data = iti.getSelectedCountry()
    if (!data?.iso2) return
    emit('countryChange', { iso: data.iso2.toUpperCase(), dialCode: data.dialCode })
}

onMounted(() => {
    if (!phoneRef.value) return
    const options = {
        initialCountry:        props.initialCountry && props.initialCountry !== 'auto' ? props.initialCountry : '',
        separateDialCode:      true,
        showFlags:             true,
        formatAsYouType:       false,
        strictMode:            true,
        strictRejectAnimation: false,
    }
    if (!options.initialCountry) {
        // Billing looks the country up from the IP: the browser sends it to no third party
        options.initialCountryLookup = () =>
            http.get('/detect-country')
                .then(({ data }) => data?.data?.country?.code || 'IN')
                .catch(() => 'IN')
    }
    iti = intlTelInput(phoneRef.value, options)
    phoneRef.value.addEventListener('countrychange', emitCountry)
    emitCountry()
})

onBeforeUnmount(() => {
    iti?.destroy()
    iti = null
})
</script>

<style>
@import 'intl-tel-input/dist/css/intlTelInput.css';

.iti--input-container { width: 100% !important; }

.iti__selected-country {
    padding: 5px !important;
    background-color: #f2f2f2 !important;
    outline: none !important;
}

.iti__selected-country-primary:hover { background-color: #f2f2f2 !important; }

.iti__country-selector {
    max-width: 355px !important;
    min-width: 270px !important;
}

.iti .iti__selected-dial-code { margin-right: 4px; }

.iti__search-input { padding-top: 10px !important; padding-bottom: 8px !important; }

.iti__arrow { margin-right: 5px !important; }
</style>
