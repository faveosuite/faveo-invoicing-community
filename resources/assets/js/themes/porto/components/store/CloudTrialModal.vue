<template>
  <Modal
    :showModal="show"
    :onClose="closeModal"
    :showCloseBtn="false"
    :closeOnBackdrop="true"
    classname="modal-md"
  >
    <template #title>
      <h2 class="modal-title h5 fw-bold">{{ __('message.cloud_heading') }}</h2>
    </template>

    <template #fields>
      <Alert componentName="CloudTrialModal" />

      <!-- Done state, same look as the profile's email-verified screen; replaces the form. -->
      <div v-if="created" class="text-center py-4" role="status">
        <i :class="created.warning ? 'fas fa-exclamation-triangle text-warning fa-3x' : 'fas fa-check-circle text-success fa-3x'" aria-hidden="true"></i>
        <p class="mt-3 mb-1 fw-bold text-2">
          {{ created.warning ? __('message.cloud_instance_license_failed') : __('message.cloud_instance_ready') }}
        </p>
        <p v-if="created.reason" class="text-muted mb-0">{{ created.reason }}</p>
        <a v-if="created.siteUrl" :href="created.siteUrl" target="_blank" rel="noopener noreferrer" class="btn btn-primary mt-3">
          <i class="fas fa-external-link-alt me-1" aria-hidden="true"></i>{{ __('message.visit_your_website') }}
        </a>
        <p v-if="created.siteUrl" class="small text-muted mt-2 mb-0 text-break">{{ created.siteUrl }}</p>
        <p class="text-muted mt-3 mb-0">{{ __('message.cloud_password_on_email') }}</p>
      </div>

      <div v-else-if="loading" class="row justify-content-center py-3"><loader /></div>

      <template v-else>
        <!-- Domain -->
        <ClientField
          name="domain"
          :label="__('message.cloud_field_label')"
          :placeholder="__('message.cloud_domain')"
          :modelValue="domain"
          :error="errors.domain"
          autocomplete="off"
          :spellcheck="false"
          @update:modelValue="domain = $event; setFieldError('domain', undefined)"
          @keyup.enter="submit"
        >
          <template #append>
            <span class="input-group-text bg-primary text-white border-primary fw-semibold">
              .{{ cloudSubdomain }}
            </span>
          </template>
        </ClientField>

        <!-- Product selector -->
        <DynamicSelect
          v-if="products.length"
          name="product_id"
          :label="__('message.select_product')"
          :elements="products"
          :value="selectedProduct"
          :onChange="(val) => { selectedProduct = val; setFieldError('selectedProduct', undefined) }"
          :clearable="false"
          optionLabel="name"
          :error="errors.selectedProduct"
        />

        <!-- Data center -->
        <DynamicSelect
          v-if="dataCenters.length"
          name="data_center_id"
          :label="__('message.choose_data_center')"
          :elements="dataCenters"
          :value="selectedDataCenter"
          :onChange="(val) => { selectedDataCenter = val; setFieldError('selectedDataCenter', undefined) }"
          :clearable="false"
          optionLabel="name"
          :error="errors.selectedDataCenter"
        />
      </template>
    </template>

    <template #controls>
      <action-button v-if="created" action="confirm" :label="__('message.done')" @click="closeModal" />
      <template v-else>
        <action-button action="cancel" @click="closeModal" />
        <action-button action="confirm" :label="submitting ? __('message.please_wait') : __('message.start_free_trial')" :loading="submitting" :disabled="loading" @click="submit" />
      </template>
    </template>
  </Modal>
</template>

<script>
// What a guest typed before being sent to login; the Navbar reopens the modal with it once they're signed in.
export const PENDING_TRIAL_KEY = 'pendingCloudTrial'
</script>

<script setup>
import { ref, watch } from 'vue'
import { useForm } from 'vee-validate'
import { __ } from '@/plugins/i18n'
import { useRouter } from 'vue-router'
import { useAlertStore } from '@/core/stores/alert'
import { useAuthStore } from '@/core/stores/auth'
import { buildCloudTrialSchema } from '@/validations/client/cloudTrialValidations'
import http from '@/plugins/axios'
import { scrollToFirstError } from '@/helpers/formUtils.js'
import Modal from '../common/Modal.vue'
import Alert from '@/components/Reusable/Alert.vue'
// ClientField/DynamicSelect resolve via global registration (themes/porto/index.js).
// A local static import here would skip Vite's dynamic-import CSS preload for
// this eagerly-loaded modal, leaving the component unstyled on some pages.

const props = defineProps({
  show: { type: Boolean, default: false },
})

const emit = defineEmits(['close'])

const alertStore = useAlertStore()
const authStore = useAuthStore()
const router = useRouter()
const { errors, setErrors, setFieldError } = useForm()

const loading = ref(false)
const submitting = ref(false)
const created = ref(null)

const domain = ref('')
const cloudSubdomain = ref('')
const products = ref([])
const dataCenters = ref([])
const selectedProduct = ref(null)
const selectedDataCenter = ref(null)

async function fetchCloudData() {
  loading.value = true
  try {
    const { data } = await http.get('store/cloud-products')
    const d = data?.data ?? {}
    cloudSubdomain.value = d.cloud_subdomain ?? ''
    products.value = d.products ?? []
    dataCenters.value = d.data_centers ?? []
    restorePendingTrial()
  } catch (e) {
    alertStore.setAlert({
      message: e?.response?.data?.message ?? __('message.something_went_wrong'),
      type: 'danger',
      component_name: 'CloudTrialModal',
    })
  } finally {
    loading.value = false
  }
}

// Selects need the option objects, so this runs after the lists load.
function restorePendingTrial() {
  const raw = sessionStorage.getItem(PENDING_TRIAL_KEY)
  if (!raw) return
  sessionStorage.removeItem(PENDING_TRIAL_KEY)
  try {
    const pending = JSON.parse(raw)
    domain.value = pending.domain ?? ''
    selectedProduct.value = products.value.find(p => p.id === pending.product_id) ?? null
    selectedDataCenter.value = dataCenters.value.find(dc => dc.id === pending.data_center_id) ?? null
  } catch { /* ignore malformed data; the user just fills the form again */ }
}

watch(() => props.show, (val) => {
  if (val) {
    domain.value = ''
    selectedProduct.value = null
    selectedDataCenter.value = null
    created.value = null
    setErrors({})
    fetchCloudData()
  }
})

function closeModal() {
  alertStore.unsetAlert()
  emit('close')
}

async function submit() {
  if (submitting.value) return // Enter pressed again: never start two trials
  if (!authStore.isAuthenticated) {
    sessionStorage.setItem(PENDING_TRIAL_KEY, JSON.stringify({
      domain: domain.value,
      product_id: selectedProduct.value?.id ?? null,
      data_center_id: selectedDataCenter.value?.id ?? null,
    }))
    closeModal()
    // Come back to this page after login; not to an auth page itself (e.g. trial clicked on /login).
    const current = router.currentRoute.value
    router.push(current.meta?.guestOnly ? '/login' : { path: '/login', query: { redirect: current.fullPath } }).then(() => {
      alertStore.setAlert({
        message: __('message.log_free_trial'),
        type: 'warning',
        component_name: 'client-page',
      })
    })
    return
  }
  try {
    buildCloudTrialSchema({ hasProducts: products.value.length > 0, hasDataCenters: dataCenters.value.length > 0 }).validateSync(
      { domain: domain.value, selectedProduct: selectedProduct.value, selectedDataCenter: selectedDataCenter.value },
      { abortEarly: false },
    )
  } catch (err) {
    const errMap = {}
    err.inner?.forEach(e => { if (e.path && !errMap[e.path]) errMap[e.path] = e.message })
    setErrors(errMap)
    scrollToFirstError()
    return
  }

  submitting.value = true
  try {
    const res = await http.post('free-trial/start', {
      domain: domain.value,
      product_id: selectedProduct.value?.id ?? null,
      ...(selectedDataCenter.value ? { data_center_id: selectedDataCenter.value.id } : {}),
    })
    const d = res?.data?.data ?? {}
    created.value = { warning: Boolean(d.warning), siteUrl: d.site_url ?? '', reason: d.reason ?? '' }
  } catch (e) {
    alertStore.setAlert({
      message: e?.response?.data?.message ?? __('message.something_went_wrong'),
      type: 'danger',
      component_name: 'CloudTrialModal',
    })
  } finally {
    submitting.value = false
  }
}
</script>

