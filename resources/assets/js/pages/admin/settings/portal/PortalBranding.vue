<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="row">
            <!-- Settings -->
            <div class="col-xl-5">
                <div class="card card-light">
                    <div class="card-header">
                        <h4 class="card-title">{{ __('message.portal_branding') }}</h4>
                        <output class="card-tools small text-warning" aria-live="polite">
                            <span v-if="dirty">{{ __('message.unsaved_changes') }}</span>
                        </output>
                    </div>

                    <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

                    <template v-else>
                        <div class="card-body">
                            <ul class="nav nav-tabs mb-4">
                                <li v-for="t in TABS" :key="t.key" class="nav-item">
                                    <a class="nav-link" :class="{ active: tab === t.key }" href="#" @click.prevent="openTab(t.key)">{{ t.label }}</a>
                                </li>
                            </ul>

                            <!-- Brand: title, colour, logos -->
                            <div v-show="tab === 'brand'" data-tab="brand">
                                <TextField name="brand_title" :label="__('message.application_title')" :value="state.brand.title"
                                           :onChange="val => set('brand', 'title', val)" :error="errors['brand.title']" />
                                <div class="d-flex align-items-start gap-2">
                                    <TextField name="client_brand_color" :label="__('message.client_brand_color')" :hint="__('message.client_brand_color_help')"
                                               :value="state.brand.client_brand_color" :onChange="val => set('brand', 'client_brand_color', val)"
                                               :error="errors['brand.client_brand_color']" :max="7" :spellcheck="false" autocomplete="off" :inputStyle="{ maxWidth: '130px' }" />
                                    <div>
                                        <span class="form-label d-block invisible" aria-hidden="true">&nbsp;</span>
                                        <input type="color" class="form-control form-control-color" :value="pickerColour"
                                               :aria-label="__('message.client_brand_color')" @input="set('brand', 'client_brand_color', $event.target.value)">
                                    </div>
                                </div>
                                <h5 class="mt-3 mb-0 d-flex align-items-center gap-2">
                                    {{ __('message.portal_logos_icons') }}
                                    <Tooltip :message="__('message.portal_logos_help')" size="small" />
                                </h5>
                                <!-- The three logos on one line, an even gap between them -->
                                <div class="row g-3 mt-0">
                                    <div v-for="a in BRAND_ASSETS" :key="a.key" class="col-sm-4">
                                        <PortalAsset v-bind="assetProps(a)" stacked />
                                    </div>
                                </div>
                            </div>

                            <!-- Sign-in pages and Home page: a switch, texts and one image -->
                            <div v-for="s in SECTIONS" v-show="tab === s.key" :key="s.key" :data-tab="s.key">
                                <div class="d-flex align-items-center gap-2 mb-3">
                                    <span :id="s.key + '-show-label'" class="fw-bold">{{ s.showLabel }}</span>
                                    <Tooltip :message="s.help" size="small" />
                                    <Switch :name="s.key + '_show'" classname="ms-auto" :value="state[s.key].show" :labelledby="s.key + '-show-label'"
                                            :onChange="val => set(s.key, 'show', val)" />
                                </div>
                                <!-- Switched off: the fields stay visible but can't be changed -->
                                <fieldset :disabled="!state[s.key].show" class="border-0 p-0 m-0" style="min-width: 0">
                                    <h5 v-if="s.key === 'home'" class="mb-3">{{ __('message.portal_banner') }}</h5>
                                    <!-- Home page: the banner image comes first -->
                                    <PortalAsset v-if="s.key === 'home'" v-bind="assetProps(s.asset)" :last="true" class="pt-0 mb-2" />
                                    <TextField v-for="f in s.fields" :key="f.name" :name="s.key + '_' + f.name" :label="f.label"
                                               :value="state[s.key][f.name]" :onChange="val => set(s.key, f.name, val)" :error="errors[s.key + '.' + f.name]"
                                               :placeholder="f.placeholder" :hint="__('message.portal_default_text_hint')" length="255" />
                                    <!-- Sign-in pages: which half the form takes on large screens -->
                                    <div v-if="s.key === 'login'" class="mb-3">
                                        <span id="login-position-label" class="form-label fw-bold d-block">{{ __('message.auth_form_position') }}</span>
                                        <div class="btn-group" role="radiogroup" aria-labelledby="login-position-label">
                                            <button v-for="side in ['left', 'right']" :key="side" type="button" role="radio"
                                                    class="btn" :class="state.login.form_position === side ? 'btn-primary' : 'btn-light border'"
                                                    :aria-checked="state.login.form_position === side" @click="set('login', 'form_position', side)">
                                                {{ side === 'left' ? __('message.left') : __('message.right') }}
                                            </button>
                                        </div>
                                    </div>
                                    <PortalAsset v-if="s.key !== 'home'" v-bind="assetProps(s.asset)" :last="true" class="border-top" />

                                    <!-- Home page cards: switch each on or off and change its words; where it leads stays fixed -->
                                    <template v-if="s.key === 'home'">
                                        <h5 class="mt-4 mb-3 d-flex align-items-center gap-2">
                                            {{ __('message.portal_cards') }}
                                            <Tooltip :message="__('message.portal_cards_help')" size="small" />
                                        </h5>
                                        <!-- One line per card (icon, title, on/off); click it to edit that card. One open at a time. -->
                                        <div v-for="(c, n) in CARDS" :key="c.key" class="border rounded mb-2" :class="{ 'border-danger': cardHasError(c.key) }" :data-card="c.key">
                                            <div class="d-flex align-items-center gap-2 px-3 py-2">
                                                <button type="button" class="btn btn-link text-reset text-decoration-none p-0 d-flex align-items-center gap-2 flex-grow-1 text-start overflow-hidden"
                                                        :aria-expanded="openCard === c.key" :aria-controls="'card-' + c.key + '-body'" @click="openCard = openCard === c.key ? '' : c.key">
                                                    <i class="fas fa-fw fa-xs text-muted" :class="openCard === c.key ? 'fa-chevron-down' : 'fa-chevron-right'" aria-hidden="true"></i>
                                                    <i :class="state.home[c.key + '_icon'] || c.icon" class="fa-fw text-muted" aria-hidden="true"></i>
                                                    <span :id="'card-' + c.key + '-label'" class="text-truncate">
                                                        <span class="small text-muted me-1">{{ __('message.portal_card_n', { n: n + 1 }) }}</span>
                                                        <span :class="{ 'text-muted': !state.home[c.key + '_title'] }">{{ state.home[c.key + '_title'] || c.title }}</span>
                                                    </span>
                                                </button>
                                                <Tooltip v-if="c.help" :message="c.help" size="small" />
                                                <Switch :name="c.key + '_show'" :value="state.home[c.key + '_show']"
                                                        :labelledby="'card-' + c.key + '-label'" :onChange="val => set('home', c.key + '_show', val)" />
                                            </div>
                                            <fieldset v-show="openCard === c.key" :id="'card-' + c.key + '-body'" :disabled="!state.home[c.key + '_show']"
                                                      class="border-0 border-top px-3 pt-3 pb-1 m-0" style="min-width: 0">
                                                <div class="row g-2">
                                                    <div class="col-sm-8">
                                                        <TextField :name="c.key + '_title'" :label="__('message.title')" :value="state.home[c.key + '_title']" :placeholder="c.title"
                                                                   :onChange="val => set('home', c.key + '_title', val)" :error="errors['home.' + c.key + '_title']" length="255" />
                                                    </div>
                                                    <div class="col-sm-4">
                                                        <IconPicker :name="c.key + '_icon'" :label="__('message.icon')" :value="state.home[c.key + '_icon']" :defaultIcon="c.icon"
                                                                    :onChange="val => set('home', c.key + '_icon', val)" :error="errors['home.' + c.key + '_icon']" />
                                                    </div>
                                                </div>
                                                <TextField :name="c.key + '_text'" :label="__('message.text')" :value="state.home[c.key + '_text']" :placeholder="c.text"
                                                           :onChange="val => set('home', c.key + '_text', val)" :error="errors['home.' + c.key + '_text']" length="255" />
                                                <!-- Empty = the card's usual action -->
                                                <TextField :name="c.key + '_url'" :label="__('message.portal_card_link')" :value="state.home[c.key + '_url']" :placeholder="c.link"
                                                           :hint="__('message.portal_card_link_help')" :onChange="val => set('home', c.key + '_url', val)"
                                                           :error="errors['home.' + c.key + '_url']" length="255" />
                                            </fieldset>
                                        </div>
                                    </template>
                                </fieldset>
                            </div>
                        </div>

                        <div class="card-footer d-flex gap-2">
                            <action-button action="save" :loading="saving" :disabled="!dirty" @click="save" />
                            <button type="button" class="btn btn-light border" :disabled="!dirty || saving" @click="discard">{{ __('message.discard') }}</button>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Live preview of the unsaved settings -->
            <div class="col-xl-7">
                <div class="card card-light">
                    <div class="card-header">
                        <h4 class="card-title">{{ __('message.preview') }}</h4>
                        <div class="card-tools d-flex gap-2">
                            <select v-model="view" class="form-select form-select-sm w-auto" :aria-label="__('message.portal_preview_page')">
                                <option v-for="v in VIEWS" :key="v.key" :value="v.key">{{ v.label }}</option>
                            </select>
                            <div class="btn-group btn-group-sm" role="radiogroup" :aria-label="__('message.portal_preview_device')">
                                <button v-for="d in ['desktop', 'mobile']" :key="d" type="button" role="radio" class="btn"
                                        :class="device === d ? 'btn-primary' : 'btn-light border'" :aria-checked="device === d" @click="device = d">
                                    {{ __('message.' + d) }}
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <PortalPreview :view="view" :mobile="device === 'mobile'" :brand="state.brand" :login="state.login" :home="state.home" :images="previewImages" />
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import IconPicker from '@/components/Reusable/FormField/IconPicker.vue'
import PortalAsset from './PortalAsset.vue'
import PortalPreview from './PortalPreview.vue'

const COMPONENT = 'portal-branding'
const base = useBaseUrl()
const WITH_WEBP = ['image/png', 'image/jpeg', 'image/webp']

// Images. key = the upload field the server takes; useDefault = the flag that clears a logo; view = where it shows in the preview
// (the preview shows the client pages only: the admin logo is not in it).
const BRAND_ASSETS = [
    { key: 'fav-icon',   label: __('message.fav-icon'),    size: '32 × 32 px',  useDefault: 'defaulticon',       view: null,    fallback: `${base}/images/faveo.png` },
    { key: 'admin-logo', label: __('message.admin-logo'),  size: '240 × 64 px', useDefault: 'defaultlogo',       view: null, fallback: `${base}/images/faveo_invoicing.png` },
    { key: 'logo',       label: __('message.client-logo'), size: '240 × 64 px', useDefault: 'defaultclientlogo', view: 'login', fallback: `${base}/images/faveo_invoicing.png` },
]
const SECTIONS = [
    { key: 'login', showLabel: __('message.portal_show_banner'), help: __('message.portal_sign_in_pages_help'),
      asset: { key: 'login', label: __('message.portal_banner_image'), size: '900 × 600 px', view: 'login', types: WITH_WEBP, fallback: `${base}/images/auth-brand.svg` },
      fields: [
          { name: 'title',       label: __('message.title'),       placeholder: __('message.auth_brand_title') },
          { name: 'description', label: __('message.description'), placeholder: __('message.auth_brand_description') },
          { name: 'tagline',     label: __('message.tagline'),     placeholder: __('message.auth_brand_tagline') },
      ] },
    { key: 'home', showLabel: __('message.portal_show_home_page'), help: __('message.home_page_show_help'),
      asset: { key: 'home', label: __('message.portal_background_image'), size: '1600 × 600 px', view: 'home', types: WITH_WEBP, fallback: '' },
      fields: [
          { name: 'title',    label: __('message.title'),    placeholder: __('message.home_title') },
          { name: 'subtitle', label: __('message.subtitle'), placeholder: __('message.home_subtitle') },
      ] },
]
// The home page cards; placeholders are the defaults (words, where the card leads, icon)
const CARDS = [
    { key: 'plans',   title: __('message.home_plans_title'),   text: __('message.home_plans_text'),   link: '/store', icon: 'fas fa-tags' },
    { key: 'quote',   title: __('message.home_quote_title'),   text: __('message.home_quote_text'),   link: '/contact-us', icon: 'fas fa-handshake' },
    { key: 'account', title: __('message.home_account_title'), text: __('message.home_account_text'), link: '/login', icon: 'fas fa-user-lock' },
]
const HOME_CARD_DEFAULTS = Object.fromEntries(CARDS.flatMap(c => [[c.key + '_show', true], ...['title', 'text', 'url', 'icon'].map(f => [c.key + '_' + f, ''])]))
const TABS = [
    { key: 'brand', label: __('message.portal_brand') },
    { key: 'login', label: __('message.portal_sign_in_pages') },
    { key: 'home',  label: __('message.home_page') },
]
const VIEWS = [
    { key: 'login', label: __('message.portal_sign_in_pages') },
    { key: 'home',  label: __('message.home_page') },
]

const { errors, setFieldError } = useForm()
const loading = ref(true)
const saving = ref(false)
const tab = ref('brand')
const openCard = ref('')  // the home page card being edited ('' = all closed)
const cardHasError = key => Object.keys(errors.value).some(f => f.startsWith('home.' + key + '_'))
const view = ref('login')
const device = ref('desktop')

// Everything the page edits, in one place: texts per part, and each image as { url, custom, file }
const state = reactive({
    brand: { title: '', client_brand_color: '#3da6d7' },
    login: { show: true, form_position: 'left', title: '', description: '', tagline: '' },
    home:  { show: true, title: '', subtitle: '', ...HOME_CARD_DEFAULTS },
    images: {},
})
let saved = ''   // the last loaded/saved state, for "Unsaved changes" and Discard
const snapshot = () => JSON.stringify({ ...state, images: Object.fromEntries(Object.entries(state.images).map(([k, v]) => [k, { url: v.url, custom: v.custom }])) })
const dirty = ref(false)
const markDirty = () => { dirty.value = snapshot() !== saved }

const ALL_ASSETS = [...BRAND_ASSETS, ...SECTIONS.map(s => s.asset)]
const imageUrl = key => (state.images[key]?.custom ? state.images[key].url : ALL_ASSETS.find(a => a.key === key).fallback)
const pickerColour = computed(() => (/^#[0-9a-fA-F]{6}$/.test(state.brand.client_brand_color) ? state.brand.client_brand_color : '#3da6d7'))
const previewImages = computed(() => ({
    favicon: imageUrl('fav-icon'), clientLogo: imageUrl('logo'), banner: imageUrl('login'), homeBg: imageUrl('home'),
}))

function set(part, field, value) {
    setFieldError(part + '.' + field, undefined)
    state[part][field] = value
    markDirty()
}

function openTab(key) {
    tab.value = key
    if (key !== 'brand') view.value = key // the preview follows the tab
}

// Props for one image row: picking shows it at once (and moves the preview to where it appears)
function assetProps(a) {
    return {
        name: a.key, label: a.label, size: a.size, types: a.types, url: imageUrl(a.key), custom: !!state.images[a.key]?.custom, componentName: COMPONENT,
        onPick: ({ file, url, name }) => {
            state.images[a.key] = { url, custom: true, file, name }
            if (a.view) { view.value = a.view }
            markDirty()
        },
        canRestore: !!state.images[a.key]?.previous,
        // Back to the default, keeping the own image so unticking "Use default" can bring it back
        onReset: () => { const img = state.images[a.key]; state.images[a.key] = { url: '', custom: false, file: null, previous: img?.custom ? img : img?.previous }; markDirty() },
        onRestore: () => {
            const prev = state.images[a.key]?.previous
            if (prev) { state.images[a.key] = { ...prev, previous: null } }
            markDirty()
        },
    }
}

async function load() {
    const [brand, login, home] = (await Promise.all(['brand', 'login', 'home'].map(p => http.get('/portal-branding/' + p)))).map(r => r.data?.data ?? {})
    state.brand = { title: brand.title ?? '', client_brand_color: brand.client_brand_color ?? '#3da6d7' }
    state.login = { show: login.show !== false, form_position: login.form_position === 'right' ? 'right' : 'left',
                    title: login.title ?? '', description: login.description ?? '', tagline: login.tagline ?? '' }
    state.home = { show: home.show !== false, title: home.title ?? '', subtitle: home.subtitle ?? '',
                   ...Object.fromEntries(Object.entries(HOME_CARD_DEFAULTS).map(([k, v]) => [k, typeof v === 'boolean' ? home[k] !== false : (home[k] ?? '')])) }
    const keyOf = { 'fav-icon': 'fav_icon', 'admin-logo': 'admin_logo', logo: 'logo' }
    BRAND_ASSETS.forEach(a => { state.images[a.key] = { url: brand[keyOf[a.key]] ?? '', custom: !!brand.custom?.[a.key], file: null } })
    state.images.login = { url: login.image ?? '', custom: !!login.image, file: null }
    state.images.home = { url: home.image ?? '', custom: !!home.image, file: null }
    saved = snapshot()
    dirty.value = false
}

onMounted(async () => {
    try {
        await load()
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})

// A form sends text only: on/off as 1 or 0, nothing as ''
function formValue(v) {
    if (typeof v === 'boolean') return v ? 1 : 0
    return v ?? ''
}

// The form data for one part: its texts, its images (new file, or "use default" when none is set)
function formData(part) {
    const fd = new FormData()
    Object.entries(state[part]).forEach(([k, v]) => fd.append(k, formValue(v)))
    const assets = part === 'brand' ? BRAND_ASSETS : [SECTIONS.find(s => s.key === part).asset]
    assets.forEach(a => {
        const img = state.images[a.key]
        fd.append(a.useDefault ?? 'use_default_image', img.custom ? 0 : 1)
        if (img.file) fd.append(part === 'brand' ? a.key : 'image', img.file, img.name || 'image.png') // the cropped image is a Blob: give it a name
    })
    return fd
}

// Shows what the server refused in one part, each on its field
function showFieldErrors(part, fields) {
    Object.entries(fields).forEach(([f, m]) => {
        setFieldError(part + '.' + f, m)
        const card = part === 'home' && CARDS.find(c => f.startsWith(c.key + '_'))
        if (card) openCard.value = card.key // open the card that has the problem
    })
}

// The images have no place for an error beside them: theirs show in the page alert
const IMAGE_FIELDS = ['image', ...BRAND_ASSETS.map(a => a.key)]

// One Save for all three parts; a refused part shows its field errors and the page keeps the changes.
async function save() {
    saving.value = true
    const results = await Promise.allSettled(['brand', 'login', 'home'].map(part =>
        http.post('/portal-branding/' + part, formData(part), { headers: { 'Content-Type': 'multipart/form-data' } })
            .catch(e => {
                errorHandler(e, COMPONENT, { setErrors: fields => showFieldErrors(part, fields), excludeFields: IMAGE_FIELDS })
                throw e
            })))
    if (results.every(r => r.status === 'fulfilled')) {
        successHandler(results[0].value, COMPONENT)
        try { await load() } catch (e) { errorHandler(e, COMPONENT) }
    }
    saving.value = false
}

function discard() {
    const old = JSON.parse(saved)
    Object.assign(state, { brand: old.brand, login: old.login, home: old.home })
    Object.entries(old.images).forEach(([k, v]) => { state.images[k] = { ...v, file: null } })
    dirty.value = false
}

onBeforeRouteLeave(() => !dirty.value || confirm(__('message.unsaved_changes_confirm')))

defineExpose({ state, dirty, view, save, discard })
</script>
