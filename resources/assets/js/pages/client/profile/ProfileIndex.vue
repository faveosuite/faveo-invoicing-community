<template>
  <div>
    <AppCard :title="__('message.profile_information')">
      <div v-if="!hasDataPopulated" class="row justify-content-center py-3"><loader /></div>

      <div v-if="hasDataPopulated">

        <!-- Who: photo (click to change), name and email -->
        <div class="profile-identity">
          <ProfileImageUpload
              :src="avatarPreview"
              :initials="initials"
              :alt="form.first_name"
              @change="onImageChange"
          />
          <div class="min-w-0">
            <div class="profile-identity-name">{{ [form.first_name, form.last_name].filter(Boolean).join(' ') || form.user_name }}</div>
            <div class="profile-identity-email">{{ form.email }}</div>
            <div class="profile-identity-hint">{{ __('message.profile_photo_hint') }}</div>
          </div>
        </div>

        <!-- Profile form: three groups, two fields a row -->
        <form @submit.prevent="submitProfile" class="needs-validation">

          <section class="profile-section" aria-labelledby="profile-sec-1">
            <h2 id="profile-sec-1" class="profile-section-title">{{ __('message.personal_details') }}</h2>
            <div class="row">
            <div class="col-md-6">
              <ClientField type="text" name="first_name" autocomplete="given-name"
                           :label="__('message.first_name')"
                           v-model="form.first_name"
                           :error="errors.first_name"
                           @update:modelValue="setFieldError('first_name', undefined)"
                           :required="true"/>
            </div>
            <div class="col-md-6">
              <ClientField type="text" name="last_name" autocomplete="family-name"
                           :label="__('message.last_name')"
                           v-model="form.last_name"
                           :error="errors.last_name"
                           @update:modelValue="setFieldError('last_name', undefined)"
                           :required="true"/>
            </div>
            <div class="col-md-6">
              <ClientField type="text" name="user_name" autocomplete="username" :spellcheck="false"
                           :label="__('message.user_name')"
                           v-model="form.user_name"
                           :error="errors.user_name"
                           @update:modelValue="setFieldError('user_name', undefined)"
                           :required="true"/>
            </div>
            <div class="col-md-6">
              <ClientField type="text" name="company" autocomplete="organization"
                           :label="__('message.company')"
                           v-model="form.company"
                           :error="errors.company"
                           @update:modelValue="setFieldError('company', undefined)"
                           :required="true"/>
            </div>
            </div>
          </section>

          <!-- Email and mobile change through their own verified flow -->
          <section class="profile-section" aria-labelledby="profile-sec-2">
            <h2 id="profile-sec-2" class="profile-section-title">{{ __('message.contact_details') }}</h2>
            <div class="row">
            <div class="col-md-6">
              <ClientField type="email" name="email"
                           :label="__('message.email')"
                           :model-value="form.email"
                           :disabled="true">
                <template #append>
                  <button type="button" class="input-group-text"
                          @click="showEmailModal = true"
                          :aria-label="__('message.change_email')"
                          v-tooltip="__('message.change_email')">
                    <i class="fa fa-pencil-alt" aria-hidden="true"></i>
                  </button>
                </template>
              </ClientField>
            </div>
            <div class="col-md-6">
              <ClientField type="text" name="mobile"
                           :label="__('message.mobile')"
                           :model-value="mobileDisplay"
                           :disabled="true">
                <!-- flag + dial code before the number, as the phone field shows it (register page) -->
                <template v-if="form.mobile_country_iso || form.mobile_code" #prepend>
                  <span class="input-group-text profile-dial">
                    <span v-if="form.mobile_country_iso" :class="`fi fi-${form.mobile_country_iso.toLowerCase()}`" aria-hidden="true"></span>
                    <span v-if="form.mobile_code">+{{ form.mobile_code }}</span>
                  </span>
                </template>
                <template #append>
                  <button type="button" class="input-group-text"
                          @click="showMobileModal = true"
                          :aria-label="__('message.change_mobile_number')"
                          v-tooltip="__('message.change_mobile_number')">
                    <i class="fa fa-pencil-alt" aria-hidden="true"></i>
                  </button>
                </template>
              </ClientField>
            </div>
            </div>
          </section>

          <section class="profile-section" aria-labelledby="profile-sec-3">
            <h2 id="profile-sec-3" class="profile-section-title">{{ __('message.address') }}</h2>
            <div class="row">
            <div class="col-12">
              <ClientField type="text" name="address" autocomplete="street-address"
                           :label="__('message.address')"
                           v-model="form.address"
                           :error="errors.address"
                           @update:modelValue="setFieldError('address', undefined)"
                           :required="true"/>
            </div>
            <div class="col-md-6">
              <ClientField type="text" name="town" autocomplete="address-level2"
                           :label="__('message.town')"
                           v-model="form.town"/>
            </div>
            <div class="col-md-6">
              <DynamicSelect name="state"
                           :label="__('message.state')"
                           :elements="states"
                           optionLabel="name"
                           :value="states.find(s => s.id === form.state) ?? null"
                           :onChange="(v) => form.state = v?.id ?? ''" />
            </div>
            <!-- Country is managed by the admin: read-only here -->
            <div class="col-md-6">
              <DynamicSelect name="country"
                           :label="__('message.country')"
                           :elements="countries"
                           optionLabel="name"
                           :value="countries.find(c => c.code === form.country) ?? null"
                           :onChange="(v) => form.country = v?.code ?? ''"
                           :disabled="true" />
            </div>
            <div class="col-md-6">
              <DynamicSelect name="timezone_id"
                             :label="__('message.timezone')"
                             :required="true"
                             :apiEndpoint="`${baseUrl}/dependency/time-zones`"
                             dataKey="time_zones"
                             optionLabel="name"
                             :value="selectedTimezone"
                             :onChange="onTimezoneChange"
                             :error="errors.timezone_id" />
            </div>
            </div>
          </section>

          <div class="profile-actions">
            <button type="submit" class="btn btn-primary" :disabled="savingProfile">
              <i v-if="savingProfile" class="fas fa-circle-notch fa-spin me-1" aria-hidden="true"></i>
              {{ __('message.update_profile') }}
            </button>
          </div>

        </form>

        <EmailChangeModal v-model:show="showEmailModal"
                          :currentEmail="form.email"
                          @updated="onEmailUpdated" />

        <MobileChangeModal v-model:show="showMobileModal"
                           :currentEmail="form.email"
                           :currentCode="form.mobile_code"
                           :currentIso="form.mobile_country_iso"
                           @updated="onMobileUpdated" />

      </div>
    </AppCard>
  </div>
</template>

<script setup>
import {reactive, ref, computed, onMounted, onBeforeUnmount} from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import http from '@/plugins/axios'
import {__} from '@/plugins/i18n'
import {successHandler, errorHandler} from '@/helpers/responseHandler.js'
import {profileSchema} from '@/validations/client/profile.js'
import ProfileImageUpload from '@/themes/porto/components/common/ProfileImageUpload.vue'
import EmailChangeModal from './components/EmailChangeModal.vue'
import MobileChangeModal from './components/MobileChangeModal.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useAuthStore } from '@/core/stores/auth'

const el      = document.getElementById('app-client')
const baseUrl = useBaseUrl()
const authStore = useAuthStore()
const avatarPreview = ref(el?.dataset?.userAvatar ?? '')
const selectedImage = ref(null)

const COMPONENT = 'client-page'

const hasDataPopulated = ref(false)
const savingProfile = ref(false)
const { errors, setErrors, setFieldError } = useForm()

const form = reactive({
  first_name: '', last_name: '', user_name: '', email: '',
  company: '', mobile: '', mobile_code: '', mobile_country_iso: '',
  address: '', town: '', country: '', state: '', timezone_id: '',
  // kept (not shown) so the saved value is preserved on submit
  zipcode: '',
})

const initials = computed(() => {
  const f = form.first_name?.[0] ?? ''
  const l = form.last_name?.[0] ?? ''
  return (f + l).toUpperCase() || '?'
})

const countries = ref([])
const states = ref([])
// Snapshot of the last loaded/saved form, to warn before leaving with unsaved edits.
const savedSnapshot = ref('')
const isDirty = () => !!selectedImage.value || (savedSnapshot.value !== '' && JSON.stringify(form) !== savedSnapshot.value)
onBeforeRouteLeave(() => !isDirty() || confirm(__('message.unsaved_changes_confirm')))
// Reload / closing the tab: the browser shows its own "leave site?" prompt
const onBeforeUnload = (e) => { if (isDirty()) e.preventDefault() }
onMounted(() => globalThis.addEventListener('beforeunload', onBeforeUnload))
onBeforeUnmount(() => globalThis.removeEventListener('beforeunload', onBeforeUnload))
// Email and mobile are saved by their own OTP flows, so they count as saved too
function markSaved(patch) {
  if (!savedSnapshot.value) return
  savedSnapshot.value = JSON.stringify(Object.assign(JSON.parse(savedSnapshot.value), patch))
}

// Current timezone object for the DynamicSelect's initial display; its options
// are loaded on demand from /dependency/time-zones (the DependencyController).
const selectedTimezone = ref(null)

onMounted(async () => {
  try {
    const [profileRes, countriesRes] = await Promise.all([
      http.get(`/get-my-profile`),
      http.get(`/dependency/countries`, {params: {limit: 'all'}}),
    ])
    countries.value = countriesRes.data?.data?.countries ?? []
    const d = profileRes.data?.data ?? {}
    const user = d.user ?? {}
    Object.assign(form, {
      first_name: user.first_name ?? '', last_name: user.last_name ?? '',
      user_name: user.user_name ?? '', email: user.email ?? '',
      company: user.company ?? '', mobile: user.mobile ?? '',
      mobile_code: user.mobile_code ?? '', mobile_country_iso: user.mobile_country_iso ?? '',
      address: user.address ?? '', town: user.town ?? '',
      country: user.country ?? '', state: user.state ?? '',
      // Only a timezone that exists counts — a stale/0 id left the box empty yet passed "required".
      timezone_id: user.timezone ? user.timezone_id : '', zipcode: user.zipcode ?? user.zip ?? '',
    })
    if (user.timezone) {
      selectedTimezone.value = { id: user.timezone.id, name: user.timezone.timezone_name ?? user.timezone.name }
    }
    if (form.country) await loadStates(form.country)
    savedSnapshot.value = JSON.stringify(form)
  } catch (e) {
    errorHandler(e, COMPONENT, { setErrors })
  } finally {
    hasDataPopulated.value = true
  }
})

function onTimezoneChange(v) {
  selectedTimezone.value = v
  form.timezone_id = v?.id ?? ''
  setFieldError('timezone_id', undefined)
}

async function loadStates(code) {
  if (!code) {
    states.value = [];
    return
  }
  try {
    const res = await http.get(`/dependency/states`, {params: {country: code, limit: 'all'}})
    states.value = (res.data?.data?.states ?? []).map(st => ({
      id: st.iso2,
      name: st.name,
    }))
  } catch {
    states.value = []
  }
}

function onImageChange({file, previewUrl}) {
  selectedImage.value = file
  avatarPreview.value = previewUrl
}

// Email & mobile are changed through verified flows (OTP), not the main save.
const showEmailModal  = ref(false)
const showMobileModal = ref(false)

const mobileDisplay = computed(() => {
  // the dial code shows beside the flag, so the box holds just the number
  return form.mobile || ''
})

function onEmailUpdated(email) {
  form.email = email
  markSaved({ email })
}

function onMobileUpdated({ mobile, mobile_code, mobile_country_iso }) {
  form.mobile = mobile
  form.mobile_code = mobile_code
  form.mobile_country_iso = mobile_country_iso
  markSaved({ mobile, mobile_code, mobile_country_iso })
}

async function submitProfile() {
  if (!await validateForm(profileSchema, form, setErrors)) return
  savingProfile.value = true
  try {
    const data = new FormData()
    // Email & mobile are changed via the OTP modals, not this save.
    const skip = ['email', 'mobile', 'mobile_code', 'mobile_country_iso']
    Object.entries(form).forEach(([k, v]) => {
      if (v != null && !skip.includes(k)) data.append(k, v)
    })
    if (selectedImage.value) {
      data.append('profile_pic', selectedImage.value, 'profile_pic.jpg')
    }
    data.append('_method', 'PATCH')
    const res = await http.post(`/my-profile`, data, {headers: {'Content-Type': 'multipart/form-data'}})
    successHandler(res, COMPONENT)
    // New picture shows in the header right away, no reload needed
    if (selectedImage.value) authStore.patchUser({ profile_pic: avatarPreview.value })
    savedSnapshot.value = JSON.stringify(form)
    selectedImage.value = null
  } catch (e) {
    errorHandler(e, COMPONENT, { setErrors, excludeFields: ['profile_pic'] })
  } finally {
    savingProfile.value = false
  }
}
</script>
