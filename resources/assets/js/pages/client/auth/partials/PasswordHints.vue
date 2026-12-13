<template>
    <!-- Floats over the form under the password field while it has focus -->
    <div v-if="show" class="absolute start-0 top-full z-30 -mt-2 w-full rounded-lg border border-solid border-rule bg-raised p-3 shadow-lg">
        <!-- Live: screen readers hear the strength word change as the password is typed -->
        <div class="mb-2 flex items-center justify-between gap-2 text-[13px]" aria-live="polite" aria-atomic="true">
            <span class="font-medium text-ink-1">{{ __('message.pwd_strength') }}</span>
            <strong :class="level.text">{{ level.label }}</strong>
        </div>
        <div class="flex gap-1" aria-hidden="true">
            <span v-for="i in SEGMENTS" :key="i" class="h-1 flex-1 rounded-full" :class="i <= level.filled ? level.bg : 'bg-rule-soft'"></span>
        </div>

        <ul class="m-0 mt-3 flex list-none flex-col gap-1 border-0 border-t border-solid border-rule-soft p-0 pt-3 text-[13px]">
            <li v-for="c in checklist" :key="c.key" class="flex items-center gap-2"
                :class="c.ok ? 'text-state-ok-ink' : (strict ? 'text-state-bad-ink' : 'text-ink-3')">
                <i class="fa-fw" :class="c.ok ? 'fa-solid fa-circle-check' : 'fa-regular fa-circle-xmark'"
                   role="img" :aria-label="c.ok ? __('message.pwd_rule_met') : __('message.pwd_rule_not_met')"></i>
                <span>{{ c.label }}</span>
            </li>
        </ul>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { __ } from '@/plugins/i18n'
import { passwordChecks } from '@/validations/client/authSchemas.js'

const props = defineProps({
    password: { type: String, default: '' },
    show:     { type: Boolean, default: false },
    // After a failed submit: unmet rules turn red instead of grey.
    strict:   { type: Boolean, default: false },
})

const SEGMENTS = 4

const checklist = computed(() => {
    const c = passwordChecks(props.password)
    return [
        { key: 'length',  ok: c.length,  label: __('message.pwd_req_length') },
        { key: 'upper',   ok: c.upper,   label: __('message.pwd_req_upper') },
        { key: 'lower',   ok: c.lower,   label: __('message.pwd_req_lower') },
        { key: 'number',  ok: c.number,  label: __('message.pwd_req_number') },
        { key: 'special', ok: c.special, label: __('message.pwd_req_special') },
    ]
})

const score = computed(() => checklist.value.filter(c => c.ok).length)

// 0–2 rules = weak, 3 = fair, 4 = good, all 5 = strong (the only level the server accepts).
// "Good" uses the portal colour so the meter matches the buttons.
const level = computed(() => {
    switch (score.value) {
        case 5:  return { filled: 4, bg: 'bg-state-ok',       text: 'text-state-ok-ink',       label: __('message.pwd_strength_strong') }
        case 4:  return { filled: 3, bg: 'bg-portal-header',  text: 'text-portal-header', label: __('message.pwd_strength_good') }
        case 3:  return { filled: 2, bg: 'bg-state-warn',     text: 'text-state-warn-ink',       label: __('message.pwd_strength_fair') }
        default: return { filled: 1, bg: 'bg-state-bad',      text: 'text-state-bad-ink',        label: __('message.pwd_strength_weak') }
    }
})
</script>
