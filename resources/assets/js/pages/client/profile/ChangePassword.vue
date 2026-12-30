<template>
    <form @submit.prevent="submitPassword" novalidate>
        <alert componentName="client-page" />
        <SettingsSection id="password-title" :title="__('message.change_password')" :description="__('message.password_tab_description')">
            <div class="max-w-xl">
                <text-field id="client_change_pass_old" type="password" name="old_password" :label="__('message.current_password')"
                            :value="form.old_password" :onChange="set" placehold="" autocomplete="current-password" :required="true" />
                <text-field id="client_change_pass_new" type="password" name="new_password" :label="__('message.new_password')"
                            :value="form.new_password" :onChange="set" placehold="" autocomplete="new-password" :required="true" />
                <text-field id="client_change_pass_confirm" type="password" name="confirm_password" :label="__('message.confirm_password')"
                            :value="form.confirm_password" :onChange="set" placehold="" autocomplete="new-password" :required="true" />

                <!-- Requirements: shown while typing, and kept after a failed save so it shows which rule failed -->
                <div v-if="form.new_password.length > 0 || errors.new_password" class="mt-1 rounded-lg border border-solid border-rule-soft p-4">
                    <p class="m-0 text-[14px] font-semibold text-ink-1">{{ __('message.password_requirements') }}</p>
                    <ul class="m-0 mt-2 flex list-none flex-col gap-1.5 p-0 text-[13px]">
                        <li v-for="c in checklist" :key="c.key" class="flex items-center gap-2" :class="c.ok ? 'text-[#166534]' : 'text-ink-2'">
                            <mat-icon :icon="c.ok ? 'fa-solid fa-check' : 'fa-solid fa-xmark'" class="shrink-0 text-[12px]" />
                            <span>{{ c.label }}</span>
                            <span class="sr-only">({{ c.ok ? __('message.pwd_rule_met') : __('message.pwd_rule_not_met') }})</span>
                        </li>
                    </ul>
                </div>
                <!-- Always in the page (a live region inside v-if isn't heard); one short line per change -->
                <span class="sr-only" aria-live="polite">{{ form.new_password ? __('message.pwd_requirements_met', { met: checklist.filter(c => c.ok).length, total: checklist.length }) : '' }}</span>

                <!-- the button at the end of the form, on the fields' right edge -->
                <div class="mt-5 flex justify-end">
                    <button type="submit" class="client-btn" id="client_change_pass_action" :disabled="saving">
                        <mat-icon v-if="saving" icon="fas fa-circle-notch fa-spin" />{{ __('message.change_password') }}
                    </button>
                </div>
            </div>
        </SettingsSection>
    </form>
</template>

<script setup>
import SettingsSection from './components/SettingsSection.vue'
import { reactive, ref, computed } from 'vue'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { passwordChangeSchema } from '@/validations/client/profile.js'
import { passwordChecks } from '@/validations/client/authSchemas.js'

const COMPONENT = 'client-page'

const saving = ref(false)
const { errors, setErrors, setFieldError } = useForm()

const form = reactive({
    old_password: '',
    new_password: '',
    confirm_password: '',
})

// Text fields report (value, name)
function set(value, name) {
    form[name] = value ?? ''
    setFieldError(name, undefined)
}

const checklist = computed(() => {
    const c = passwordChecks(form.new_password)
    return [
        { key: 'length',  ok: c.length,  label: __('message.pwd_req_length') },
        { key: 'upper',   ok: c.upper,   label: __('message.pwd_req_upper') },
        { key: 'lower',   ok: c.lower,   label: __('message.pwd_req_lower') },
        { key: 'number',  ok: c.number,  label: __('message.pwd_req_number') },
        { key: 'special', ok: c.special, label: __('message.pwd_req_special') },
    ]
})

async function submitPassword() {
    if (!await validateForm(passwordChangeSchema, form, setErrors)) return
    saving.value = true
    try {
        const data = new FormData()
        Object.entries(form).forEach(([k, v]) => { if (v != null) data.append(k, v) })
        data.append('_method', 'PATCH')
        const res = await http.post(`/my-password`, data, { headers: { 'Content-Type': 'multipart/form-data' } })
        successHandler(res, COMPONENT)
        form.old_password = ''
        form.new_password = ''
        form.confirm_password = ''
    } catch (e) {
        if (e?.response?.status === 422) {
            const serverErrors = e.response.data?.errors ?? {}
            const map = {}
            Object.entries(serverErrors).forEach(([k, v]) => { map[k] = Array.isArray(v) ? v[0] : v })
            if (Object.keys(map).length) {
                setErrors(map)
                return
            }
        }
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}
</script>
