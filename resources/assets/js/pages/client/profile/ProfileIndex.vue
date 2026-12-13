<template>
  <div>
    <alert componentName="client-page" />
    <!-- loading: the section rows in grey -->
    <Skeleton v-if="!hasDataPopulated" class="flex flex-col gap-10">
        <div v-for="n in 4" :key="n" class="grid gap-x-10 gap-y-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,5fr)]">
            <div><span class="skel skel-lg mb-2" style="width: 50%"></span><span class="skel" style="width: 85%"></span></div>
            <div class="grid gap-4 md:grid-cols-2"><span v-for="f in 4" :key="f" class="skel skel-box !min-h-10" :class="{ 'md:col-span-2': 4 === 1 }"></span></div>
        </div>
    </Skeleton>

    <!-- Each section: heading on the left, fields on the right. Any click or keystroke inside the
         form counts as the user touching it (see isDirty). -->
    <form v-else class="flex flex-col gap-10" @submit.prevent="submitProfile" @input="touched = true" @keydown="touched = true" @mousedown="touched = true" novalidate>

      <SettingsSection id="profile-sec-photo" :title="__('message.settings_photo')" :description="__('message.settings_photo_hint')">
        <div class="flex items-center gap-4">
          <ProfileImageUpload ref="photo" small :src="avatarPreview" :initials="initials" :alt="form.first_name" @change="onImageChange" />
          <button type="button" class="client-btn-alt client-btn-sm" @click="photo?.pick()">{{ __('message.change_photo') }}</button>
        </div>
      </SettingsSection>

      <SettingsSection id="profile-sec-1" :title="__('message.personal_details')" :description="__('message.settings_personal_hint')">
        <div class="grid gap-x-4 md:grid-cols-2">
          <text-field id="profile_first_name" name="first_name" :label="__('message.first_name')" :value="form.first_name"
                      :onChange="set" placehold="" autocomplete="given-name" :required="true" />
          <text-field id="profile_last_name" name="last_name" :label="__('message.last_name')" :value="form.last_name"
                      :onChange="set" placehold="" autocomplete="family-name" :required="true" />
          <text-field id="profile_user_name" name="user_name" :label="__('message.user_name')" :value="form.user_name"
                      :onChange="set" placehold="" autocomplete="username" :spellcheck="false" :required="true" />
          <text-field id="profile_company" name="company" :label="__('message.company')" :value="form.company"
                      :onChange="set" placehold="" autocomplete="organization" :required="true" />
        </div>
      </SettingsSection>

      <!-- Email and mobile change through their own verified flow -->
      <SettingsSection id="profile-sec-2" :title="__('message.settings_contact_title')" :description="__('message.settings_contact_hint')">
        <!-- one box, a row per contact: small label, the value, whether it's verified, and Change -->
        <div class="divide-y divide-rule-soft overflow-hidden rounded-lg border border-solid border-rule-soft bg-surface">
          <div v-for="c in contacts" :key="c.key" class="flex items-center gap-3.5 px-4 py-4">
            <span class="hidden h-9 w-9 shrink-0 items-center justify-center rounded-[10px] bg-sky-500/10 text-[16px] text-sky-600 sm:flex">
              <mat-icon :icon="c.icon" />
            </span>
            <div class="min-w-0 flex-1">
              <!-- label with its verified badge on top, the value under it -->
              <div class="flex flex-wrap items-center gap-2">
                <span class="text-[11px] leading-4 font-semibold tracking-[0.05em] text-ink-4 uppercase">{{ c.label }}</span>
                <span v-if="c.value" class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11.5px] leading-4 font-medium"
                      :class="c.verified ? 'bg-green-50 text-green-700' : 'bg-amber-50 text-amber-700'">
                  <mat-icon :icon="c.verified ? 'fas fa-check-circle' : 'fas fa-exclamation-triangle'" class="text-[12px]" />
                  {{ c.verified ? __('message.verified') : __('message.not_verified') }}
                </span>
              </div>
              <!-- the number with its flag and dial code, as the phone field shows it -->
              <div class="mt-1 flex min-w-0 items-center gap-1.5 text-[14px] font-medium text-ink-1" :dir="c.key === 'mobile' ? 'ltr' : undefined">
                <template v-if="c.key === 'mobile'">
                  <span v-if="form.mobile_country_iso" :class="`fi fi-${form.mobile_country_iso.toLowerCase()}`" aria-hidden="true"></span>
                  <span v-if="form.mobile_code">+{{ form.mobile_code }}</span>
                </template>
                <span class="truncate">{{ c.value || '—' }}</span>
              </div>
            </div>
            <button type="button" class="client-btn-alt client-btn-sm shrink-0 whitespace-nowrap" @click="c.open()" :aria-label="c.changeLabel">
              {{ __('message.change') }}
            </button>
          </div>
        </div>
      </SettingsSection>

      <SettingsSection id="profile-sec-3" :title="__('message.address')" :description="__('message.settings_address_hint')">
        <text-field id="profile_address" name="address" :label="__('message.address')" :value="form.address"
                    :onChange="set" placehold="" autocomplete="street-address" :required="true" />
        <div class="grid gap-x-4 md:grid-cols-2">
          <text-field id="profile_town" name="town" :label="__('message.town')" :value="form.town"
                      :onChange="set" placehold="" autocomplete="address-level2" />
          <dynamic-select name="state" panel="client" :label="__('message.state')" :elements="states" optionLabel="name"
                          :value="states.find(s => s.id === form.state) ?? null"
                          :onChange="(v) => form.state = v?.id ?? ''" />
          <!-- Country is managed by the admin: read-only here -->
          <dynamic-select name="country" panel="client" :label="__('message.country')" :elements="countries" optionLabel="name"
                          :value="countries.find(c => c.code === form.country) ?? null"
                          :onChange="(v) => form.country = v?.code ?? ''" :disabled="true" />
        </div>
      </SettingsSection>

      <!-- Timezone is a preference, not part of the billing address -->
      <SettingsSection id="profile-sec-4" :title="__('message.settings_preferences')" :description="__('message.settings_preferences_hint')">
        <div class="grid gap-x-4 md:grid-cols-2">
          <dynamic-select name="timezone_id" panel="client" :label="__('message.timezone')" :required="true"
                          :apiEndpoint="`${baseUrl}/dependency/time-zones`" data_key="time_zones" optionLabel="name"
                          :value="selectedTimezone" :onChange="onTimezoneChange" />
        </div>
      </SettingsSection>

      <!-- Save at the end of the form; live once something changed -->
      <div class="flex justify-end">
        <button type="submit" class="client-btn w-full sm:w-auto" :disabled="savingProfile || !isDirty()">
          <mat-icon v-if="savingProfile" icon="fas fa-circle-notch fa-spin" />{{ __('message.save_changes') }}
        </button>
      </div>
    </form>

    <EmailChangeModal v-model:show="showEmailModal" :currentEmail="form.email" @updated="onEmailUpdated" />

    <MobileChangeModal v-model:show="showMobileModal" :currentEmail="form.email" :currentCode="form.mobile_code"
                       :currentIso="form.mobile_country_iso" @updated="onMobileUpdated" />
  </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import {reactive, ref, computed, onMounted, onBeforeUnmount} from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import http from '@/plugins/axios'
import {__} from '@/plugins/i18n'
import {successHandler, errorHandler} from '@/helpers/responseHandler.js'
import {profileSchema} from '@/validations/client/profile.js'
import SettingsSection from './components/SettingsSection.vue'
import ProfileImageUpload from '@/pages/client/profile/components/ProfileImageUpload.vue'
import EmailChangeModal from './components/EmailChangeModal.vue'
import MobileChangeModal from './components/MobileChangeModal.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useAuthStore } from '@/core/stores/auth'

const el      = document.getElementById('app-client')
const baseUrl = useBaseUrl()
const authStore = useAuthStore()
const avatarPreview = ref(el?.dataset?.userAvatar ?? '')
const selectedImage = ref(null)
const photo = ref(null)  // the photo picker, opened by the "Change photo" button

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
// Only once the user has touched the form: the fields settle their own values after loading
// (a select normalising the saved state, autofill), which is not an edit of theirs and used to
// make switching tabs warn about "unsaved changes" on an untouched form.
const savedSnapshot = ref('')
const touched = ref(false)
const isDirty = () => !!selectedImage.value || (touched.value && savedSnapshot.value !== '' && JSON.stringify(form) !== savedSnapshot.value)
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
    verified.email = Boolean(user.email_verified)
    verified.mobile = Boolean(user.mobile_verified)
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

// Text fields report (value, name)
function set(value, name) {
  form[name] = value
  setFieldError(name, undefined)
}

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

// Verified flags come with the profile; shown only, never sent back on save
const verified = reactive({ email: false, mobile: false })
const contacts = computed(() => [
  { key: 'email', icon: 'fas fa-envelope', label: __('message.email'), value: form.email, verified: verified.email,
    changeLabel: __('message.change_email'), open: () => (showEmailModal.value = true) },
  { key: 'mobile', icon: 'fas fa-mobile-screen-button', label: __('message.mobile'), value: form.mobile, verified: verified.mobile,
    changeLabel: __('message.change_mobile_number'), open: () => (showMobileModal.value = true) },
])

function onEmailUpdated(email) {
  form.email = email
  verified.email = true
  markSaved({ email })
}

function onMobileUpdated({ mobile, mobile_code, mobile_country_iso }) {
  form.mobile = mobile
  form.mobile_code = mobile_code
  form.mobile_country_iso = mobile_country_iso
  verified.mobile = true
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
    touched.value = false
    selectedImage.value = null
  } catch (e) {
    errorHandler(e, COMPONENT, { setErrors, excludeFields: ['profile_pic'] })
  } finally {
    savingProfile.value = false
  }
}
</script>
