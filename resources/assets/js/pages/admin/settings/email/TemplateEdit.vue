<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title mb-0">
                    {{ title }}
                    <span v-if="set" class="badge bg-secondary ms-1">{{ set.name }} · {{ set.template_language }}</span>
                </h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" :disabled="loading || previewing" @click="openPreview">
                        <i class="fas fa-eye me-1"></i>{{ __('message.email_layout_preview') }}
                    </button>
                    <button type="button" class="btn btn-tool" :disabled="loading" @click="resetToDefault">
                        <i class="fas fa-undo me-1"></i>{{ __('message.reset_to_default') }}
                    </button>
                </div>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else>
                <div class="card-body">
                    <div v-if="shortcodes.length" class="card card-light mb-3" :class="{ 'collapsed-card': shortcodesCollapsed }">
                        <div class="card-header">
                            <h5 class="card-title mb-0">{{ __('message.list_of_available_shortcodes') }}</h5>
                            <div class="card-tools">
                                <button type="button" class="btn btn-tool" @click="shortcodesCollapsed = !shortcodesCollapsed"
                                        :title="shortcodesCollapsed ? __('message.expand') : __('message.collapse')">
                                    <i :class="shortcodesCollapsed ? 'fas fa-plus' : 'fas fa-minus'"></i>
                                </button>
                            </div>
                        </div>
                        <div v-show="!shortcodesCollapsed" class="card-body">
                            <p class="text-muted">{{ __('message.copy_shortcode_info') }}</p>
                            <div class="row">
                                <div v-for="code in shortcodes" :key="code.shortcode" class="col-md-3 mb-1">
                                    <code>{{ code.shortcode }}</code>
                                    <small class="text-muted d-block">{{ __(code.desc_lang_key) }}</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-8">
                            <TextField name="subject" :label="__('message.template_subject')" :required="true"
                                       :value="form.subject" :onChange="onChange" :error="errors.subject" />
                        </div>
                        <div class="col-md-4">
                            <TextField name="reply_to" :label="__('message.reply_email')" :value="form.reply_to" :onChange="onChange" />
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold" for="editor-template">{{ __('message.content') }} <span class="text-danger ms-1">*</span></label>
                        <TinyMCE :key="editorKey" name="content" id="editor-template" :value="form.content" :onChange="onChange" :error="errors.content" />
                    </div>
                </div>

                <div class="card-footer">
                    <action-button action="update" :loading="saving" @click="save" />
                </div>
            </template>
        </div>

        <AppModal :showModal="!!preview" :onClose="() => preview = null" :showControls="false"
                  :containerStyle="{ width: '760px', maxWidth: '95vw' }">
            <template #title><h4 class="mb-0">{{ __('message.email_layout_preview') }}</h4></template>
            <template #fields>
                <div v-if="preview">
                    <p class="mb-1"><span class="fw-bold">{{ __('message.template_subject') }}:</span> {{ preview.subject }}</p>
                    <p class="form-text mt-0">{{ __('message.email_preview_hint') }}</p>
                    <!-- sandbox: the template's HTML is shown, never run -->
                    <iframe :srcdoc="preview.html" sandbox="" :title="__('message.email_layout_preview')"
                            class="w-100 border rounded d-block" style="height: 60vh"></iframe>
                </div>
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import { useAlertStore } from '@/core/stores/alert.js'
import { templateEditSchema } from '@/validations/admin/emailValidations'

const COMPONENT = 'template-edit'
const route = useRoute()
const router = useRouter()
const { id, setId } = route.params

const { errors, setErrors, setFieldError } = useForm()
const loading = ref(true)
const saving = ref(false)
const shortcodesCollapsed = ref(false)
const editorKey = ref(0) // remount TinyMCE when the content is replaced from outside

const form = reactive({ subject: '', reply_to: '', content: '' })
const template = ref('')
const set = ref(null)
const shortcodes = ref([])
const defaults = ref({ subject: '', content: '' })
const preview = ref(null) // { subject, html } while the preview is open
const previewing = ref(false)

const title = computed(() => {
    const key = `message.template_name_${template.value}`
    const name = __(key)
    return name === key ? form.subject : name
})

function onChange(val, key) {
    setFieldError(key, undefined)
    form[key] = val
}

function resetToDefault() {
    form.subject = defaults.value.subject
    form.content = defaults.value.content
    editorKey.value++
    useAlertStore().setAlert({ type: 'info', message: __('message.reset_to_default_info'), component_name: COMPONENT })
}

onMounted(async () => {
    try {
        const res = await http.get(`/notify/templates/${id}`)
        const d = res.data?.data ?? {}
        Object.assign(form, { subject: d.template?.subject ?? '', reply_to: d.template?.reply_to ?? '', content: d.template?.content ?? '' })
        template.value = d.template?.template ?? ''
        set.value = d.set
        shortcodes.value = d.shortcodes ?? []
        defaults.value = d.default ?? defaults.value
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        loading.value = false
    }
})

// Shows what is typed now (not the saved version), exactly as it will be sent.
async function openPreview() {
    previewing.value = true
    try {
        const res = await http.post(`/notify/templates/${id}/preview`, { subject: form.subject, content: form.content })
        preview.value = res.data.data
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        previewing.value = false
    }
}

async function save() {
    if (!await validateForm(templateEditSchema, form, setErrors)) return

    saving.value = true
    try {
        const res = await http.patch(`/notify/templates/${id}`, { ...form })
        successHandler(res, COMPONENT)
        setTimeout(() => router.push(`/settings/email/template-sets/${setId}/templates`), 1500)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}
</script>
