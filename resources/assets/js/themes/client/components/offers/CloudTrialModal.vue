<template>
  <modal :showModal="show" :onClose="closeModal" :showCloseBtn="false">
    <template #title>
      <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.cloud_heading') }}</h2>
    </template>

    <template #fields>
      <alert componentName="CloudTrialModal" />

      <!-- Done: replaces the form with the result and a link to the new site -->
      <div v-if="created" class="flex flex-col items-center py-4 text-center" role="status">
        <mat-icon :icon="created.warning ? 'fas fa-triangle-exclamation' : 'fas fa-circle-check'"
                  class="text-5xl" :class="created.warning ? 'text-state-warn' : 'text-state-ok'" />
        <p class="m-0 mt-3 mb-1 text-base font-semibold text-ink-1">
          {{ created.warning ? __('message.cloud_instance_license_failed') : __('message.cloud_instance_ready') }}
        </p>
        <p v-if="created.reason" class="m-0 text-ink-3">{{ created.reason }}</p>
        <a v-if="created.siteUrl" :href="created.siteUrl" target="_blank" rel="noopener noreferrer" class="client-btn mt-3">
          <mat-icon icon="fas fa-arrow-up-right-from-square" />{{ __('message.visit_your_website') }}
        </a>
        <p v-if="created.siteUrl" class="m-0 mt-2 text-xs text-ink-3 break-all">{{ created.siteUrl }}</p>
        <p class="m-0 mt-3 text-ink-3">{{ __('message.cloud_password_on_email') }}</p>
      </div>

      <Skeleton v-else-if="loading" class="flex flex-col gap-4 py-2"><span v-for="n in 3" :key="n" class="skel skel-box !min-h-10"></span></Skeleton>

      <template v-else>
        <CloudDomainField v-model="domain" :subdomain="cloudSubdomain" :error="errors.domain"
                          @update:modelValue="setFieldError('domain', undefined)" @enter="submit" />

        <!-- Each select shows its error under the field name, so the names match the error keys -->
        <dynamic-select v-if="products.length" name="selectedProduct" panel="client" :required="true"
                        :label="__('message.select_product')" :elements="products" :value="selectedProduct"
                        :onChange="(val) => { selectedProduct = val; setFieldError('selectedProduct', undefined) }"
                        :clearable="false" optionLabel="name" />

        <dynamic-select v-if="dataCenters.length" name="selectedDataCenter" panel="client" :required="true"
                        :label="__('message.choose_data_center')" :elements="dataCenters" :value="selectedDataCenter"
                        :onChange="(val) => { selectedDataCenter = val; setFieldError('selectedDataCenter', undefined) }"
                        :clearable="false" optionLabel="name" />
      </template>
    </template>

    <template #controls>
      <button v-if="created" type="button" class="client-btn" @click="closeModal">{{ __('message.done') }}</button>
      <template v-else>
        <button type="button" class="client-btn-alt" @click="closeModal">{{ __('message.cancel') }}</button>
        <button type="button" class="client-btn" :disabled="loading || submitting" @click="submit">
          <mat-icon v-if="submitting" icon="fas fa-circle-notch fa-spin" />
          {{ submitting ? __('message.please_wait') : __('message.start_free_trial') }}
        </button>
      </template>
    </template>
  </modal>
</template>

<script>
// What a guest typed before being sent to login; the layout reopens the modal with it once they're signed in.
export const PENDING_TRIAL_KEY = 'pendingCloudTrial'
</script>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, watch } from 'vue'
import { useForm } from 'vee-validate'
import { __ } from '@/plugins/i18n'
import { useRouter } from 'vue-router'
import { useAlertStore } from '@/core/stores/alert'
import { useAuthStore } from '@/core/stores/auth'
import { buildCloudTrialSchema } from '@/validations/client/cloudTrialValidations'
import http from '@/plugins/axios'
import { scrollToFirstError } from '@/helpers/formUtils.js'
import CloudDomainField from './CloudDomainField.vue'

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
