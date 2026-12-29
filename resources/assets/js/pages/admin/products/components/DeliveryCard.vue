<template>
    <!-- What a customer gets when they buy the product, asked first; then only what that needs, each explained
         in its tooltip. Sets the same fields as before. -->
    <div class="card card-light mb-4">
        <div class="card-header">
            <h4 class="card-title"><i class="fas fa-truck-fast text-muted me-2" aria-hidden="true"></i>{{ __('message.delivery_title') }}</h4>
        </div>
        <div class="card-body">
            <!-- What it is: one tooltip on each question explains every choice -->
            <RadioButton name="delivery_kind" :label="__('message.delivery_kind')" :hint="__('message.delivery_kind_help')" :value="kind"
                         :options="KINDS.map(k => ({ name: k.label, value: k.id }))" :onChange="setKind" classname="mb-3" />
            <!-- Only a product with a license can be an add-on: a plugin unlocks on a customer's license and
                 installation, which a service doesn't have -->
            <RadioButton v-if="form.issues_license" name="product_type" :label="__('message.delivery_sold_as')" :hint="__('message.delivery_sold_as_help')" :value="form.product_type"
                         classname="mb-3" :onChange="onChange" :options="[{ name: __('message.delivery_main'), value: 'independent' }, { name: __('message.delivery_addon'), value: 'addon' }]" />

            <!-- The on/off options, together -->
            <div class="d-flex flex-column gap-2">
                <!-- More than 1 per order: only for a service (a licensed order makes a single license) -->
                <Checkbox v-if="!form.issues_license" name="can_modify_quantity" :label="__('message.delivery_quantity')" :value="form.can_modify_quantity"
                          :onChange="v => (form.can_modify_quantity = v)" classname="mb-0" />
                <!-- The installed copy's license is tied to one domain, asked in the cart -->
                <div v-if="form.downloadable" class="d-flex align-items-center gap-1">
                    <Checkbox name="require_domain" :label="__('message.delivery_require_domain')" :value="form.require_domain" :onChange="v => (form.require_domain = v)" classname="mb-0" />
                    <Tooltip :message="__('message.delivery_require_domain_help')" />
                </div>
                <!-- On the customer's order page: the WhatsApp channel setup (when WhatsApp is on in Settings) -->
                <div v-if="form.issues_license" class="d-flex align-items-center gap-1">
                    <Checkbox name="whatsapp_integration" :label="__('message.delivery_whatsapp')" :value="form.whatsapp_integration" :onChange="v => (form.whatsapp_integration = v)" classname="mb-0" />
                    <Tooltip :message="__('message.delivery_whatsapp_help')" />
                </div>
            </div>

            <!-- Files and downloads: only what customers install themselves -->
            <template v-if="form.downloadable">
                <hr class="my-4">
                <h6 class="text-uppercase text-muted small fw-semibold mb-3">{{ __('message.delivery_files') }}</h6>
                <template v-if="githubEnabled">
                    <DynamicSelect name="file_source" :label="__('message.delivery_source')" classname="mb-3" :elements="SOURCES" :clearable="false" :searchable="false"
                                   :value="SOURCES.find(s => s.id === form.file_source) ?? SOURCES[0]" :onChange="v => (form.file_source = v?.id ?? 'filesystem')" />
                    <div v-if="form.file_source === 'github'" class="row g-3">
                        <div class="col-md-6">
                            <TextField name="github_owner" :label="__('message.github-owner')" :required="true" :value="form.github_owner" :onChange="onChange" :error="errors.github_owner" />
                        </div>
                        <div class="col-md-6">
                            <TextField name="github_repository" :label="__('message.github-repository-name')" :required="true" :value="form.github_repository" :onChange="onChange" :error="errors.github_repository" />
                        </div>
                    </div>
                </template>
                <!-- Where the build gets the product's identity and (File licensing only) its signed license -->
                <div class="row g-3">
                    <div class="col-md-6">
                        <TextField name="config_file_path" :label="__('message.config_file_path')" :hint="__('message.delivery_config_path_help')" classname="mb-0"
                                   :value="form.config_file_path" :onChange="onChange" :error="errors.config_file_path" />
                    </div>
                    <div class="col-md-6">
                        <TextField name="license_file_path" :label="__('message.license_file_path')" :hint="__('message.delivery_license_path_help')" classname="mb-0"
                                   :value="form.license_file_path" :onChange="onChange" :error="errors.license_file_path" />
                    </div>
                    <div v-if="form.product_type === 'addon'" class="col-md-6">
                        <TextField name="product_path" :label="__('message.product_path')" :hint="__('message.delivery_plugin_path_help')" classname="mb-0"
                                   :value="form.product_path" :onChange="onChange" :error="errors.product_path" />
                    </div>
                </div>

                <hr class="my-4">
                <h6 class="text-uppercase text-muted small fw-semibold mb-3">{{ __('message.delivery_downloads') }}</h6>
                <!-- Which date feature ends downloads (or none), then what's left after it ends -->
                <div class="row g-3">
                    <div class="col-md-6">
                        <DynamicSelect name="downloads_limited_by" :label="__('message.delivery_dl_end')" :tooltip="__('message.delivery_dl_end_help')" classname="mb-0" :elements="limits"
                                       :clearable="false" :searchable="false"
                                       :value="limits.find(o => o.id === form.downloads_limited_by) ?? limits[0]" :onChange="v => (form.downloads_limited_by = v?.id ?? '')" />
                    </div>
                    <div v-if="form.downloads_limited_by" class="col-md-6">
                        <RadioButton name="download_rule" :label="__('message.delivery_dl_after')" :hint="__('message.delivery_dl_after_help', { date: dateName })"
                                     :value="form.keep_old_downloads ? 'keep' : 'stop'" :options="RULES" :onChange="v => (form.keep_old_downloads = v === 'keep')" classname="mb-0" />
                    </div>
                </div>
            </template>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'

// The product form, shared with the page: this card edits its delivery fields
const form = defineModel('form', { type: Object, required: true })
const props = defineProps({
    errors:        { type: Object, default: () => ({}) },
    onChange:      { type: Function, required: true }, // the page's field setter (clears the field's error)
    githubEnabled: { type: Boolean, default: false },
    dateFeatures:  { type: Array, default: () => [] }, // the date features that can limit downloads: { code, label }
})

// The three kinds of product, as the orders know them (self-hosted, cloud, service)
const KINDS = [
    { id: 'self_hosted', label: __('message.delivery_self_hosted'), license: true, download: true },
    { id: 'cloud', label: __('message.delivery_cloud'), license: true, download: false },
    { id: 'service', label: __('message.delivery_service'), license: false, download: false },
]
// No license is a service (as Order::kind() reads it); a license without files is hosted
const kind = computed(() => {
    if (!form.value.issues_license) return 'service'
    return form.value.downloadable ? 'self_hosted' : 'cloud'
})
function setKind(id) {
    const k = KINDS.find(x => x.id === id)
    if (!k || id === kind.value) return
    form.value.issues_license = k.license
    form.value.downloadable = k.download
    // A service has no license to unlock a plugin on: it's always a main product.
    // A licensed product sells one per order.
    if (k.license) form.value.can_modify_quantity = false
    else {
        form.value.product_type = 'independent'
        form.value.whatsapp_integration = false // its setup lives on a licensed order
    }
    // A domain lock is for a copy customers install
    if (!k.download) {
        form.value.require_domain = false
        form.value.file_source = 'filesystem' // the GitHub fields are hidden now, so they can't stay required
    }
}

const SOURCES = [
    { id: 'filesystem', name: __('message.delivery_source_upload') },
    { id: 'github', name: __('message.delivery_source_github') },
]
// The date features that can end downloads (Updates, Support…), after "Never"
const dates = computed(() => props.dateFeatures.map(f => ({ id: f.code, name: f.label })))
const limits = computed(() => [{ id: '', name: __('message.delivery_dl_never') }, ...dates.value])
const dateName = computed(() => dates.value.find(o => o.id === form.value.downloads_limited_by)?.name ?? form.value.downloads_limited_by)

// What's left once that date ends
const RULES = [
    { name: __('message.delivery_dl_keep'), value: 'keep' },
    { name: __('message.delivery_dl_stop'), value: 'stop' },
]

</script>
