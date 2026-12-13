<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title mb-0">{{ `${plugin?.name ?? pluginSlug} ${__('message.settings')}` }}</h4>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else-if="!plugin">
                <div class="card-body">
                    <div class="alert alert-warning">{{ __('message.payment_gateway_not_found') }}</div>
                </div>
            </template>

            <template v-else>
                <div class="card-body">
                    <!-- Gateway-specific settings form -->
                    <template v-if="gatewayConfig">
                        <div class="row">
                            <div v-for="field in gatewayConfig.fields" :key="field.name" class="col-md-6 mb-3">
                                <TextField
                                    :name="field.name"
                                    :label="field.label"
                                    :type="field.type ?? 'text'"
                                    :value="form[field.name]"
                                    :onChange="(val, name) => { setFieldError(name, undefined); form[name] = val }"
                                    :error="errors[field.name]"
                                    :hint="field.hint ?? ''"
                                    :required="true"
                                />
                            </div>

                            <!-- Webhook URL — read-only, shown before the secret: the admin
                                 copies this first to create the webhook on the gateway's
                                 dashboard, which is what then gives them the secret below. -->
                            <div v-if="form.webhook_url" class="col-md-6 mb-3">
                                <label class="form-label" for="gateway-webhook-url">
                                    {{ __('message.webhook_url') }}
                                    <Tooltip v-if="gatewayConfig.webhookUrlHint" :message="gatewayConfig.webhookUrlHint" size="small" />
                                </label>
                                <div class="input-group">
                                    <input id="gateway-webhook-url" class="form-control" readonly :value="form.webhook_url" />
                                    <span class="input-group-text cursor-pointer" @click="copyWebhookUrl">
                                        <i :class="copied ? 'fas fa-check text-success' : 'fas fa-copy'"></i>
                                        {{ copied ? __('message.copied') : __('message.copy') }}
                                    </span>
                                </div>
                                <div class="form-text">
                                    {{ __('message.webhook_url_hint') }}
                                    <a v-if="gatewayConfig.webhookEvents?.length" href="#" @click.prevent="showWebhookEventsModal = true">
                                        {{ __('message.view_required_webhook_events') }}
                                    </a>
                                </div>
                            </div>

                            <!-- Webhook Secret — filled in after creating the webhook above -->
                            <div class="col-md-6 mb-3">
                                <TextField
                                    name="webhook_secret"
                                    :label="__('message.webhook_secret')"
                                    type="password"
                                    :value="form.webhook_secret"
                                    :onChange="(val, name) => { setFieldError(name, undefined); form[name] = val }"
                                    :error="errors.webhook_secret"
                                    :required="true"
                                />
                            </div>
                        </div>

                        <!-- Auto-renewal toggle -->
                        <div class="border-top pt-3 mt-2">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <div class="fw-semibold">{{ __('message.auto_renewal') }}</div>
                                    <div class="text-muted small">{{ __('message.auto_renewal_hint') }}</div>
                                </div>
                                <Switch name="auto_renewal" :value="form.auto_renewal" :onChange="(val) => form.auto_renewal = val" />
                            </div>
                        </div>
                    </template>

                    <!-- Generic info for gateways without a custom form -->
                    <template v-else>
                        <div v-if="plugin.settings" class="alert alert-info">
                            <i class="fas fa-circle-info me-2"></i>
                            {{ __('message.configure_gateway') }}
                            <a :href="`${baseUrl}/${plugin.settings}`" class="ms-2 fw-bold">
                                {{ plugin.settings }} <i class="fas fa-arrow-up-right-from-square ms-1"></i>
                            </a>
                        </div>
                        <div v-else class="text-muted">{{ __('message.no_additional_settings') }}</div>
                    </template>
                </div>

                <div v-if="gatewayConfig" class="card-footer">
                    <action-button action="save" :loading="saving" @click="save" />
                </div>
            </template>
        </div>

        <!-- Required webhook events — reference doc: what to select in the
             gateway's dashboard and why, not something meant to be copied. -->
        <Modal :showModal="showWebhookEventsModal" :onClose="() => showWebhookEventsModal = false" :showCloseBtn="true" classname="modal-lg">
            <template #title>
                <h5 class="modal-title">{{ __('message.required_webhook_events') }}</h5>
            </template>
            <template #fields>
                <p class="text-muted">{{ __('message.required_webhook_events_hint') }}</p>
                <ul class="list-group">
                    <li v-for="event in gatewayConfig?.webhookEvents ?? []" :key="event.name" class="list-group-item">
                        <code>{{ event.name }}</code>
                        <div class="text-muted small mt-1">{{ event.purpose }}</div>
                    </li>
                </ul>
            </template>
        </Modal>

        <!-- Confirm before a save that would disable auto-renewal for this
             gateway — that save cancels every currently-enrolled customer's
             auto-renewal immediately, not just new opt-ins going forward. -->
        <Modal :showModal="showDisableWarningModal" :onClose="() => showDisableWarningModal = false" :showCloseBtn="false">
            <template #title>
                <h5 class="modal-title text-danger">{{ __('message.disable_gateway_auto_renewal_title') }}</h5>
            </template>
            <template #fields>
                <p class="mb-0">{{ __('message.disable_gateway_auto_renewal_warning') }}</p>
            </template>
            <template #controls>
                <button type="button" class="btn btn-light me-2" @click="showDisableWarningModal = false">
                    {{ __('message.cancel') }}
                </button>
                <button type="button" class="btn btn-danger" :disabled="saving" @click="confirmDisableAndSave">
                    <i v-if="saving" class="fas fa-circle-notch fa-spin me-1"></i>
                    {{ __('message.disable') }}
                </button>
            </template>
        </Modal>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { __ } from '@/plugins/i18n'
import { buildGatewaySchema } from '@/validations/admin/gatewayValidations'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import Modal from '@/themes/adminlte/components/common/Modal.vue'

const COMPONENT = 'payment-gateway-edit'
const baseUrl = useBaseUrl()
const route = useRoute()
const pluginSlug = route.params.id

const { errors, setErrors, setFieldError } = useForm()

const loading = ref(true)
const saving  = ref(false)
const copied  = ref(false)
const plugin  = ref(null)
const form    = reactive({})

const showWebhookEventsModal  = ref(false)
const showDisableWarningModal = ref(false)
// The last-saved value — compared against form.auto_renewal to detect an
// on-to-off transition specifically, not just "the switch is currently off"
// (which would also fire the warning on every save while it's already off).
const savedAutoRenewal = ref(false)

// Gateway-specific config: fields to show + how to fetch/save
const GATEWAY_CONFIGS = {
    razorpay: {
        fields: [
            { name: 'rzp_key',        label: 'Razorpay Key',        type: 'text'     },
            { name: 'rzp_secret',     label: 'Razorpay Secret',     type: 'password' },
            { name: 'processing_fee', label: `${__('message.processing_fee')} (%)`, type: 'number'    },
        ],
        fetchUrl: `${baseUrl}/get-razorpay-settings`,
        saveUrl:  `${baseUrl}/update-api-key/payment-gateway/razorpay`,
        webhookEvents: [
            { name: 'subscription.authenticated', purpose: __('message.webhook_purpose_subscription_authenticated') },
            { name: 'subscription.activated', purpose: __('message.webhook_purpose_subscription_authenticated') },
            { name: 'subscription.charged', purpose: __('message.webhook_purpose_subscription_charged') },
            { name: 'subscription.pending', purpose: __('message.webhook_purpose_subscription_pending') },
            { name: 'subscription.halted', purpose: __('message.webhook_purpose_subscription_halted') },
            { name: 'subscription.cancelled', purpose: __('message.webhook_purpose_customer_subscription_deleted') },
            { name: 'subscription.completed', purpose: __('message.webhook_purpose_customer_subscription_deleted') },
            { name: 'payment.captured', purpose: __('message.webhook_purpose_payment_captured') },
            { name: 'order.paid', purpose: __('message.webhook_purpose_payment_captured') },
            { name: 'payment.failed', purpose: __('message.webhook_purpose_payment_failed') },
            { name: 'refund.processed', purpose: __('message.webhook_purpose_refund') },
            { name: 'payment.dispute.created', purpose: __('message.webhook_purpose_dispute') },
            { name: 'payment.dispute.won', purpose: __('message.webhook_purpose_dispute') },
            { name: 'payment.dispute.lost', purpose: __('message.webhook_purpose_dispute') },
        ],
    },
    stripe: {
        fields: [
            { name: 'stripe_key',     label: 'Stripe Publishable Key', type: 'text'     },
            { name: 'stripe_secret',  label: 'Stripe Secret Key',      type: 'password' },
            { name: 'processing_fee', label: `${__('message.processing_fee')} (%)`,     type: 'number'    },
        ],
        fetchUrl: `${baseUrl}/get-stripe-settings`,
        saveUrl:  `${baseUrl}/update-api-key/payment-gateway/stripe`,
        webhookUrlHint: __('message.stripe_webhook_url_hint'),
        webhookEvents: [
            { name: 'invoice.paid', purpose: __('message.webhook_purpose_invoice_payment_succeeded') },
            { name: 'invoice.payment_failed', purpose: __('message.webhook_purpose_invoice_payment_failed') },
            { name: 'invoice.payment_action_required', purpose: __('message.webhook_purpose_invoice_action_required') },
            { name: 'customer.subscription.created', purpose: __('message.webhook_purpose_customer_subscription_updated') },
            { name: 'customer.subscription.updated', purpose: __('message.webhook_purpose_customer_subscription_updated') },
            { name: 'customer.subscription.deleted', purpose: __('message.webhook_purpose_customer_subscription_deleted') },
            { name: 'checkout.session.completed', purpose: __('message.webhook_purpose_checkout_session_completed') },
            { name: 'checkout.session.async_payment_succeeded', purpose: __('message.webhook_purpose_checkout_session_completed') },
            { name: 'checkout.session.async_payment_failed', purpose: __('message.webhook_purpose_payment_intent_payment_failed') },
            { name: 'payment_intent.succeeded', purpose: __('message.webhook_purpose_payment_intent_succeeded') },
            { name: 'payment_intent.payment_failed', purpose: __('message.webhook_purpose_payment_intent_payment_failed') },
            { name: 'refund.created', purpose: __('message.webhook_purpose_refund') },
            { name: 'refund.updated', purpose: __('message.webhook_purpose_refund') },
            { name: 'charge.dispute.created', purpose: __('message.webhook_purpose_dispute') },
            { name: 'charge.dispute.closed', purpose: __('message.webhook_purpose_dispute') },
        ],
    },
}

const gatewayConfig = computed(() => {
    const key = pluginSlug?.toLowerCase()
    return Object.entries(GATEWAY_CONFIGS).find(([k]) => key?.includes(k))?.[1] ?? null
})

onMounted(async () => {
    try {
        const listRes = await http.get(`/payment-gateway-list`)
        const list    = listRes.data?.data ?? []
        plugin.value  = list.find(p => p.name === pluginSlug) ?? null

        if (gatewayConfig.value) {
            const settingsRes = await http.get(gatewayConfig.value.fetchUrl)
            const data = settingsRes.data?.data ?? {}
            gatewayConfig.value.fields.forEach(f => { form[f.name] = data[f.name] ?? '' })
            form.webhook_url     = data.webhook_url ?? ''
            form.webhook_secret  = data.webhook_secret ?? ''
            form.auto_renewal    = data.auto_renewal ?? false
            savedAutoRenewal.value = form.auto_renewal
        }
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        loading.value = false
    }
})

function copyWebhookUrl() {
    navigator.clipboard.writeText(form.webhook_url)
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
}

async function save() {
    if (!gatewayConfig.value) return
    if (!await validateForm(buildGatewaySchema(gatewayConfig.value.fields), form, setErrors)) return

    // Only warn on the on-to-off transition — saving while it's already off,
    // or while it's staying on, cancels nothing.
    if (savedAutoRenewal.value && !form.auto_renewal) {
        showDisableWarningModal.value = true
        return
    }

    await performSave()
}

async function confirmDisableAndSave() {
    showDisableWarningModal.value = false
    await performSave()
}

async function performSave() {
    saving.value = true
    try {
        const payload = { ...form, auto_renewal: form.auto_renewal ? 1 : 0 }
        const res = await http.post(gatewayConfig.value.saveUrl, payload)
        successHandler(res, COMPONENT)
        savedAutoRenewal.value = form.auto_renewal
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}
</script>
