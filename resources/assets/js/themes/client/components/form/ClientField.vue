<template>
    <!-- House field: label above, 4px-corner
         input, sky focus border, red border + small red message on error. -->
    <div class="mb-4">
        <label v-if="label" :for="fieldId" class="client-auth-label">
            {{ label }}<span v-if="required && !hideRequiredMark" class="req"> *</span>
        </label>

        <!-- password, with a show / hide toggle inside the box -->
        <div v-if="type === 'password'" class="relative">
            <input :id="fieldId" v-bind="common" :class="[inputClass, 'pe-10']" :type="revealed ? 'text' : 'password'"
                   :autocomplete="autocomplete || undefined" :spellcheck="spellcheckAttr" :placeholder="placeholder"
                   @input="onInput" @focus="$emit('focus', $event)" @blur="$emit('blur', $event)">
            <button type="button" class="absolute inset-y-0 end-0 flex w-10 cursor-pointer items-center justify-center border-0 bg-transparent text-ink-3 hover:text-ink-1"
                    :aria-label="revealed ? __('message.hide_password') : __('message.show_password')"
                    :aria-pressed="revealed ? 'true' : 'false'" @mousedown.prevent @click="revealed = !revealed">
                <mat-icon :icon="revealed ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash'" class="text-[16px]" />
            </button>
        </div>

        <select v-else-if="type === 'select'" :id="fieldId" v-bind="common" :class="[inputClass, 'app-select']"
                :autocomplete="autocomplete || undefined" @change="onChange">
            <slot />
        </select>

        <textarea v-else-if="type === 'textarea'" :id="fieldId" v-bind="common" :class="inputClass" :rows="rows"
                  :autocomplete="autocomplete || undefined" :spellcheck="spellcheck" :placeholder="placeholder"
                  :maxlength="maxlength" @input="onInput"></textarea>

        <!-- text / email / number / tel …, with optional prepend / append pieces -->
        <div v-else :class="{ 'flex items-stretch': $slots.append || $slots.prepend }">
            <slot name="prepend" />
            <input :id="fieldId" v-bind="common" :class="[inputClass, { 'min-w-0 flex-1': $slots.append || $slots.prepend }]" :type="type"
                   :autocomplete="autocomplete || undefined" :spellcheck="spellcheckAttr" :inputmode="inputmode"
                   :maxlength="maxlength" :placeholder="placeholder"
                   @input="onInput" @focus="$emit('focus', $event)" @blur="$emit('blur', $event)">
            <slot name="append" />
        </div>

        <span v-if="error" :id="errorId" class="mt-1 block text-xs text-[#b91c1c]" role="alert">{{ error }}</span>
    </div>
</template>

<script setup>
import { ref, computed, useId, inject } from 'vue'

const props = defineProps({
    label:        { type: String,  default: '' },
    /** the field's name for screen readers when no visible label is shown */
    ariaLabel:    { type: String,  default: '' },
    name:         { type: String,  required: true },
    describedby:  { type: String,  default: '' }, // id of a hint shown outside the field
    type:         { type: String,  default: 'text' },
    modelValue:   { type: [String, Number], default: '' },
    required:     { type: Boolean, default: false },
    error:        { type: String,  default: undefined },
    disabled:     { type: Boolean, default: false },
    readonly:     { type: Boolean, default: false },
    autocomplete: { type: String,  default: '' },
    placeholder:  { type: String,  default: '' },
    rows:         { type: [String, Number], default: 3 },
    maxlength:    { type: [String, Number], default: undefined },
    // undefined = browser default (auto-off for email/password/username fields)
    spellcheck:   { type: Boolean, default: undefined },
    inputmode:    { type: String,  default: undefined },
    // Strip anything but 0-9 in the box itself (OTP codes), not just in the bound value.
    digitsOnly:   { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'change', 'focus', 'blur'])

const revealed = ref(false)
const uid = useId()
// A layout where every field is required (auth pages) hides the star; aria-required stays.
const hideRequiredMark = inject('hideRequiredMark', false)
const fieldId = computed(() => `field-${props.name}-${uid}`)
const errorId = computed(() => `${fieldId.value}-error`)
const spellcheckAttr = computed(() => props.spellcheck
    ?? ((['email', 'password'].includes(props.type) || /username|email/.test(props.autocomplete)) ? false : undefined))

// The house input recipe (same as text-field's baseInputClass)
const inputClass = computed(() => [
    'w-full rounded-[4px] border border-solid bg-white px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors focus:border-sky-400 disabled:cursor-not-allowed disabled:bg-[#f1f5f9] [&[readonly]]:bg-[#f1f5f9] placeholder:text-[#6b7280]',
    props.error ? 'field-danger' : 'border-[#d1d5dc]',
])
const common = computed(() => ({
    value: props.modelValue,
    name: props.name,
    disabled: props.disabled,
    readonly: props.readonly || undefined,
    'aria-label': props.label ? undefined : (props.ariaLabel || undefined),
    'aria-invalid': props.error ? 'true' : undefined,
    'aria-required': props.required ? 'true' : undefined,
    'aria-describedby': [props.error ? errorId.value : null, props.describedby || null].filter(Boolean).join(' ') || undefined,
}))

const onInput = (e) => {
    if (props.digitsOnly) e.target.value = e.target.value.replace(/\D/g, '')
    emit('update:modelValue', e.target.value)
}
const onChange = (e) => { emit('update:modelValue', e.target.value); emit('change', e.target.value) }
</script>

<style scoped>
input[type="password"]::-ms-reveal { display: none; }
</style>
