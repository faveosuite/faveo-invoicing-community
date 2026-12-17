<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="row">
            <div class="col-lg-6">
                <div class="card card-light">
                    <div class="card-header">
                        <h4 class="card-title d-flex align-items-center gap-2">{{ __('message.email_layout') }}
                            <Tooltip :message="__('message.email_layout_intro')" size="small" />
                        </h4>
                    </div>
                    <div class="card-body">
                        <div v-if="loading" class="row justify-content-center py-3" role="status" aria-live="polite"><loader /></div>
                        <template v-else>

                            <DynamicSelect name="email_style" :label="__('message.email_style')" :elements="styleOptions"
                                           :value="styleOptions.find(o => o.id === form.email_style)" :onChange="onStyleChange"
                                           :clearable="false" :searchable="false" />
                            <div class="form-text mb-3" style="margin-top: -0.75rem">{{ __('message.email_style_' + form.email_style + '_help') }}</div>

                            <template v-if="form.email_style === 'custom'">
                                <TextField name="email_custom_layout" type="textarea" rows="12" :label="__('message.email_custom_layout')"
                                           :required="true" :value="form.email_custom_layout" :onChange="onChange" :error="errors.email_custom_layout"
                                           inputClass="font-monospace small" :spellcheck="false" autocomplete="off" :length="65000" classname="mb-1" />
                                <div class="form-text mb-3" translate="no">{{ __('message.email_custom_layout_help') }}</div>
                            </template>

                            <div class="d-flex align-items-start gap-2">
                                <TextField name="email_brand_color" :label="__('message.email_brand_color')" :hint="__('message.email_brand_color_help')"
                                           :value="form.email_brand_color" :onChange="onChange" :error="errors.email_brand_color"
                                           :max="7" :spellcheck="false" autocomplete="off" :inputStyle="{ maxWidth: '130px' }" />
                                <div>
                                    <span class="form-label d-block invisible" aria-hidden="true">&nbsp;</span>
                                    <input type="color" class="form-control form-control-color" :value="pickerColor"
                                           :aria-label="__('message.email_brand_color')" @input="onChange($event.target.value, 'email_brand_color')">
                                </div>
                            </div>

                            <TextField name="email_footer_text" type="textarea" rows="3" :label="__('message.email_footer_text')"
                                       :value="form.email_footer_text" :onChange="onChange" :error="errors.email_footer_text"
                                       :length="500" :placeholder="__('message.email_footer_text_placeholder')" autocomplete="off" classname="mb-1" />
                            <div class="form-text" translate="no">{{ __('message.email_footer_text_help') }}</div>
                        </template>
                    </div>
                    <div v-if="!loading" class="card-footer d-flex align-items-center gap-3">
                        <action-button action="save" :loading="saving" @click="save" />
                        <span v-if="dirty" class="small text-warning" aria-live="polite">{{ __('message.email_layout_unsaved') }}</span>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card card-light">
                    <div class="card-header">
                        <h4 class="card-title">{{ __('message.email_layout_preview') }}</h4>
                        <div class="card-tools small text-muted" role="status" aria-live="polite">
                            <span v-if="previewing">{{ __('message.email_layout_updating') }}</span>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <p class="small text-muted px-3 pt-3 mb-2">{{ __('message.email_layout_preview_help') }}</p>
                        <!-- sandbox: the admin's HTML is shown, never run -->
                        <iframe :srcdoc="previewHtml" sandbox="" :title="__('message.email_layout_preview')"
                                class="w-100 border-0 d-block" style="height: 640px"></iframe>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import { emailLayoutSchema } from '@/validations/admin/emailValidations'

const COMPONENT = 'email-layout'

const styleOptions = ['plain', 'light', 'dark', 'custom'].map(id => ({ id, name: __('message.email_style_' + id) }))

// Custom with nothing typed yet starts from this, so it's valid straight away.
const STARTER = `<div style="background:#f2f5f9;padding:30px 12px;font-family:Arial,sans-serif">
  <div style="max-width:600px;margin:auto;background:#ffffff;border-radius:8px;padding:30px">
    {{logo}}
    {{body}}
  </div>
</div>`

const { errors, setErrors, setFieldError } = useForm()
const loading = ref(true)
const saving = ref(false)
const previewing = ref(false)
const previewHtml = ref('')
const form = reactive({ email_style: 'light', email_brand_color: '#0088cc', email_footer_text: '', email_custom_layout: '' })
const saved = ref('')

const dirty = computed(() => !loading.value && JSON.stringify(form) !== saved.value)
// the native picker only takes a full #rrggbb: keep showing the last good colour while one is typed
const pickerColor = ref('#0088cc')
watch(() => form.email_brand_color, v => { if (/^#[0-9a-fA-F]{6}$/.test(v)) pickerColor.value = v })

function onChange(value, name) {
    setFieldError(name, undefined)
    form[name] = value
}

function onStyleChange(option) {
    form.email_style = option?.id ?? 'light'
    if (form.email_style === 'custom' && !form.email_custom_layout.trim()) form.email_custom_layout = STARTER
}

// The preview is rendered by the server with the exact code that sends the emails.
async function preview() {
    if (!emailLayoutSchema.isValidSync(form)) return // keep the last good preview; saving shows the error
    previewing.value = true
    try {
        previewHtml.value = (await http.post('/settings/email-layout/preview', form)).data.data.html
    } catch {
        // keep the last good preview, saving shows the error
    } finally {
        previewing.value = false
    }
}

let timer
watch(form, () => {
    clearTimeout(timer)
    timer = setTimeout(preview, 400)
})

async function save() {
    if (!await validateForm(emailLayoutSchema, form, setErrors)) return
    saving.value = true
    try {
        successHandler(await http.patch('/settings/email-layout', form), COMPONENT)
        saved.value = JSON.stringify(form)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}

const warnOnUnload = (e) => { if (dirty.value) e.preventDefault() }
onBeforeRouteLeave(() => !dirty.value || confirm(__('message.unsaved_changes_confirm')))
onBeforeUnmount(() => window.removeEventListener('beforeunload', warnOnUnload))

onMounted(async () => {
    window.addEventListener('beforeunload', warnOnUnload)
    try {
        const data = (await http.get('/settings/email-layout')).data.data
        form.email_style = data.email_style
        form.email_brand_color = data.email_brand_color
        form.email_footer_text = data.email_footer_text ?? ''
        form.email_custom_layout = data.email_custom_layout ?? ''
        saved.value = JSON.stringify(form)
        preview() // the watcher only fires on a change, and saved values can equal the defaults
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})
</script>
