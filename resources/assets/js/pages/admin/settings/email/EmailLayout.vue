<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="row">
            <div class="col-lg-5">
                <div class="card card-light">
                    <div class="card-header">
                        <h4 class="card-title">{{ __('message.email_layout') }}</h4>
                    </div>
                    <div class="card-body">
                        <div v-if="loading" class="row justify-content-center py-3"><loader /></div>
                        <template v-else>
                            <div class="mb-4">
                                <label class="form-label fw-bold" for="email-brand-color">{{ __('message.email_brand_color') }}</label>
                                <div class="d-flex align-items-center gap-2">
                                    <input id="email-brand-color" v-model="form.email_brand_color" type="color" class="form-control form-control-color">
                                    <input v-model="form.email_brand_color" type="text" class="form-control w-auto" maxlength="7"
                                           :aria-label="__('message.email_brand_color')">
                                </div>
                                <div class="form-text">{{ __('message.email_brand_color_help') }}</div>
                            </div>
                            <div>
                                <label class="form-label fw-bold" for="email-custom-layout">{{ __('message.email_custom_layout') }}</label>
                                <textarea id="email-custom-layout" v-model="form.email_custom_layout" class="form-control font-monospace small"
                                          rows="14" spellcheck="false" placeholder="<div>{{body}}</div>"></textarea>
                                <div class="form-text">{{ __('message.email_custom_layout_help') }}</div>
                            </div>
                        </template>
                    </div>
                    <div v-if="!loading" class="card-footer">
                        <action-button action="save" :loading="saving" @click="save" />
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card card-light">
                    <div class="card-header">
                        <h4 class="card-title">{{ __('message.email_layout_preview') }}</h4>
                    </div>
                    <div class="card-body p-0">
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
import { ref, reactive, watch, onMounted } from 'vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'

const COMPONENT = 'email-layout'

const loading = ref(true)
const saving = ref(false)
const previewHtml = ref('')
const form = reactive({ email_brand_color: '#0088cc', email_custom_layout: '' })

// The preview is rendered by the server with the exact code that sends the emails.
async function preview() {
    try {
        const res = await http.post('/settings/email-layout/preview', form)
        previewHtml.value = res.data.data.html
    } catch {
        // an invalid colour or a layout without {{body}}: keep the last good preview, saving shows the error
    }
}

let timer
watch(form, () => {
    clearTimeout(timer)
    timer = setTimeout(preview, 400)
})

async function save() {
    saving.value = true
    try {
        successHandler(await http.patch('/settings/email-layout', form), COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        saving.value = false
    }
}

onMounted(async () => {
    try {
        const res = await http.get('/settings/email-layout')
        form.email_brand_color = res.data.data.email_brand_color
        form.email_custom_layout = res.data.data.email_custom_layout ?? ''
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})
</script>
