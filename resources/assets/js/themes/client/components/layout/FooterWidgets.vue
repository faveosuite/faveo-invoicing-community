<template>
    <!-- Footer band: the admin's widget columns. Each widget shows what its settings switch on, in
         this order with one even gap: heading, content, newsletter sign-up, phone + email, social icons. -->
    <div v-if="widgets.length" class="mt-12 bg-footer py-14">
        <div class="client-container grid grid-cols-1 items-start gap-x-12 gap-y-10" :class="columns">
            <section v-for="widget in widgets" :key="widget.id" class="flex min-w-0 flex-col gap-5">
                <h2 class="m-0 text-sm font-semibold tracking-normal text-ink-1">{{ widget.name }}</h2>

                <div v-if="widget.content" class="footer-widget-content text-[13px] leading-6 text-ink-2" v-html="widget.content"></div> <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->

                <form v-if="widget.allow_mailchimp" novalidate @submit.prevent="subscribe">
                    <alert componentName="newsletter" />
                    <div class="flex max-w-[22rem] overflow-hidden rounded-full border border-solid bg-surface focus-within:border-portal-header"
                         :class="emailError ? 'border-state-bad' : 'border-transparent'">
                        <input v-model="email" type="email" name="newsletterEmail" autocomplete="email" spellcheck="false"
                               class="h-11 min-w-0 grow border-0 bg-transparent px-5 text-[13px] text-ink-1 outline-none placeholder:text-placeholder"
                               :aria-label="__('message.email_address')" :placeholder="__('message.email_address_placeholder')"
                               :aria-invalid="emailError ? 'true' : undefined" :aria-describedby="emailError ? 'newsletter-email-error' : undefined"
                               @input="emailError = ''">
                        <button type="submit" class="shrink-0 cursor-pointer border-0 bg-portal-btn px-6 text-[13px] font-bold text-portal-btn-fg hover:brightness-95 disabled:opacity-60" :disabled="subscribing">
                            {{ subscribing ? __('message.sending') : __('message.subscribe') }}
                        </button>
                    </div>
                    <p v-if="emailError" id="newsletter-email-error" class="m-0 mt-1 text-xs text-state-bad-ink" role="alert">{{ emailError }}</p>
                    <RecaptchaField :ref="setCaptcha" action="newsletter" class="mt-2" />
                </form>

                <ul v-if="widget.allow_social_media && (phone || companyEmail)" class="m-0 flex list-none flex-col gap-2.5 p-0 text-[13px]">
                    <li v-if="phone">
                        <a class="inline-flex items-center gap-2 text-ink-2 no-underline hover:text-portal-header" :href="`tel:${phoneCode ? '+' + phoneCode : ''}${phone}`">
                            <mat-icon icon="fa-brands fa-whatsapp" class="w-4 text-[15px] text-portal-header" />{{ phoneCode ? `+${phoneCode} ` : '' }}{{ phone }}
                        </a>
                    </li>
                    <li v-if="companyEmail">
                        <a class="inline-flex items-center gap-2 text-ink-2 no-underline hover:text-portal-header" :href="`mailto:${companyEmail}`">
                            <mat-icon icon="fa-regular fa-envelope" class="w-4 text-[15px] text-portal-header" />{{ companyEmail }}
                        </a>
                    </li>
                </ul>
                <ul v-if="widget.allow_social_media && social.length" class="m-0 flex list-none flex-wrap gap-2 p-0">
                    <li v-for="item in social" :key="item.name">
                        <!-- the network's colour on the icon, no background; a circle of that colour shows on hover -->
                        <a :href="item.link" target="_blank" rel="noopener" :title="item.name" :style="{ '--brand': socialColor(item) }"
                           class="flex size-9 items-center justify-center rounded-full text-[17px] text-(--brand) no-underline transition-colors hover:bg-(--brand) hover:text-white">
                            <i :class="socialIcon(item)" aria-hidden="true"></i><span class="sr-only">{{ item.name }}</span>
                        </a>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>

<script setup>
import { ref } from 'vue'
import * as yup from 'yup'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { RecaptchaField } from '@recaptcha'
import { useAlertStore } from '@/core/stores/alert'
import { siteData, socialIcon, socialColor } from '../../composables/siteData.js'

const { phone, phoneCode, companyEmail, social } = siteData
const widgets = ['footer1', 'footer2', 'footer3'].map(t => siteData.widgets.find(w => w.type === t)).filter(Boolean)
const columns = { 1: '', 2: 'md:grid-cols-2', 3: 'md:grid-cols-2 lg:grid-cols-3' }[widgets.length]

const EMAIL_RE = /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/
const schema = yup.string().required(() => __('message.error_email_address')).matches(EMAIL_RE, () => __('message.contact_error_email'))

const alertStore = useAlertStore()
const captcha = ref(null)
const setCaptcha = (el) => { if (el) captcha.value = el }
const email = ref('')
const emailError = ref('')
const subscribing = ref(false)

async function subscribe() {
    emailError.value = ''
    try {
        schema.validateSync(email.value)
    } catch (err) {
        emailError.value = err.message
        return
    }
    subscribing.value = true
    alertStore.unsetAlert()
    try {
        const captchaPayload = await captcha.value?.getPayload()
        if (!captcha.value?.disabled && !captchaPayload?.['g-recaptcha-response']) return
        const res = await http.post('/newsletter/subscribe', { newsletterEmail: email.value, ...captchaPayload })
        email.value = ''
        captcha.value?.reset()
        alertStore.setAlert({ message: res?.data?.message ?? __('message.newsletter_subscribed'), type: 'success', component_name: 'newsletter' })
    } catch (e) {
        if (e?.response?.data?.data?.show_v2_recaptcha) {
            captcha.value?.triggerFallback()
            return
        }
        captcha.value?.reset()
        alertStore.setAlert({ message: e?.response?.data?.message ?? __('message.something_went_wrong'), type: 'danger', component_name: 'newsletter' })
    } finally {
        subscribing.value = false
    }
}
</script>

<style scoped>
.footer-widget-content :deep(p) { margin: 0 0 1rem; }
.footer-widget-content :deep(ul) { margin: 0 0 1rem; padding-inline-start: 1rem; list-style: disc; column-count: 2; column-gap: 2rem; }
.footer-widget-content :deep(li) { break-inside: avoid; }
/* no trailing gap under a widget: the columns end level */
.footer-widget-content :deep(> :last-child) { margin-bottom: 0; }
.footer-widget-content :deep(li::marker) { color: var(--color-ink-4); }
.footer-widget-content :deep(a) { color: var(--color-ink-2); text-decoration: none; }
.footer-widget-content :deep(a:hover) { color: var(--color-portal-header); }
</style>
