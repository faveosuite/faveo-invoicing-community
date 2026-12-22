<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ isEdit ? __('organizations.edit') : __('organizations.create') }}</h4>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <!-- Never the blank form: saving it would wipe the organisation. -->
            <div v-else-if="loadFailed" class="card-body"><LoadFailed :message="__('organizations.load_failed')" @retry="load" /></div>

            <template v-else>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <TextField name="name" :label="__('organizations.name')" :required="true" :value="form.name" :onChange="onChange" :error="errors.name" placeholder="Acme Ltd" />
                            <!-- Checked only for a new name, so editing an organisation's notes does not nag. -->
                            <DuplicateOrganizationNotice v-if="form.name.trim() !== originalName" :name="form.name" :excludeId="id ?? null" />
                        </div>
                        <div class="col-md-6">
                            <DynamicSelect
                                name="account_manager"
                                :label="__('organizations.account_manager')"
                                apiEndpoint="/search-admins"
                                optionLabel="name"
                                :value="form.account_manager"
                                :error="errors.account_manager_id"
                                :onChange="onChange"
                            />
                        </div>
                        <div class="col-md-6" data-test="sales-manager">
                            <DynamicSelect
                                name="sales_manager"
                                :label="__('organizations.sales_manager')"
                                apiEndpoint="/search-admins"
                                optionLabel="name"
                                :value="form.sales_manager"
                                :error="errors.sales_manager_id"
                                :onChange="onChange"
                            />
                        </div>
                    </div>

                    <div class="mb-3" data-test="domains">
                        <label class="form-label fw-bold" for="domain-input">{{ __('organizations.domains') }}</label>
                        <div ref="chipsEl" class="d-flex flex-wrap gap-1 mb-2">
                            <span v-for="(domain, i) in form.domains" :key="domain" class="badge bg-secondary d-inline-flex align-items-center">
                                {{ domain }}
                                <button type="button" class="btn-close btn-close-white ms-1 remove-domain" :aria-label="__('organizations.remove_domain', { domain })" :title="__('organizations.remove_domain', { domain })" data-test="remove-domain" @click="removeDomain(i)"></button>
                            </span>
                        </div>
                        <div class="input-group">
                            <input id="domain-input" ref="domainInputEl" v-model="domainInput" class="form-control" :class="{ 'is-invalid': domainError }" :aria-invalid="domainError ? 'true' : undefined" :aria-describedby="domainError ? 'domain-input-error' : undefined" placeholder="acme.test" @keydown.enter.prevent="addDomain">
                            <button class="btn btn-outline-secondary" type="button" data-test="add-domain" @click="addDomain">{{ __('organizations.add_domain') }}</button>
                        </div>
                        <div v-if="domainError" id="domain-input-error" class="invalid-feedback d-block" role="alert">{{ domainError }}</div>
                        <div class="form-text">{{ __('organizations.domains_help') }}</div>
                    </div>

                    <TextField name="notes" type="textarea" :rows="3" :label="__('organizations.notes')" :value="form.notes" :onChange="onChange" :error="errors.notes" />
                </div>
                <div class="card-footer">
                    <action-button :action="isEdit ? 'update' : 'save'" :loading="saving" data-test="submit" @click="submit" />
                </div>
            </template>
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { normaliseDomain } from './organizationUtils.js'
import LoadFailed from '@/components/Reusable/LoadFailed.vue'
import DuplicateOrganizationNotice from './components/DuplicateOrganizationNotice.vue'

const COMPONENT = 'organization-form'
const SHOW_COMPONENT = 'organization-show'

const route = useRoute()
const router = useRouter()
const id = route.params.id
const isEdit = computed(() => Boolean(id))

const loading = ref(isEdit.value)
const loadFailed = ref(false)
const saving = ref(false)
const domainInput = ref('')
const domainError = ref('')
const chipsEl = ref(null)
const domainInputEl = ref(null)

// Staff pickers: the form keeps {id, name}; the API takes and reports errors on `<field>_id`.
const STAFF_FIELDS = ['account_manager', 'sales_manager']
const form = reactive({ name: '', domains: [], account_manager: null, sales_manager: null, notes: '' })
// The saved name of the organisation being edited (empty when creating).
const originalName = ref('')
const errors = reactive({})

function onChange(value, name) {
    form[name] = value
    errors[STAFF_FIELDS.includes(name) ? `${name}_id` : name] = undefined
}

// Returns false when the typed text is not a domain (the message is shown under the input).
function addDomain() {
    const raw = domainInput.value
    if (!raw.trim()) return true
    const domain = normaliseDomain(raw)
    if (!domain) {
        domainError.value = __('organizations.domain_invalid', { domain: raw })
        return false
    }
    if (!form.domains.includes(domain)) form.domains.push(domain)
    domainInput.value = ''
    domainError.value = ''
    return true
}

// Editing or clearing the domain input makes the old message stale; it must not linger (or block Save).
watch(domainInput, () => { domainError.value = '' })

// Removing a chip may remove the domain the server refused, so the old message no longer applies
// (and must not keep blocking Save); the server checks the remaining domains again.
// The pressed Remove button goes with its chip, so focus moves to the next chip's (the previous one
// for the last chip), or to the domain input when no chip is left.
async function removeDomain(index) {
    form.domains.splice(index, 1)
    domainError.value = ''
    await nextTick()
    const buttons = chipsEl.value?.querySelectorAll('[data-test="remove-domain"]') ?? []
    const next = buttons[Math.min(index, buttons.length - 1)] ?? domainInputEl.value
    next?.focus()
}

// A staff member from the API ({id, name, email}) as the option the picker shows.
function staffOption(staff) {
    return staff ? { id: staff.id, name: staff.name } : null
}

async function load() {
    loading.value = true
    loadFailed.value = false
    try {
        const res = await http.get(`/organizations/${id}`)
        const org = res.data?.data
        if (!org) {
            loadFailed.value = true
            return
        }
        Object.assign(form, {
            name: org.name ?? '',
            domains: org.domains ?? [],
            account_manager: staffOption(org.account_manager),
            sales_manager: staffOption(org.sales_manager),
            notes: org.notes ?? '',
        })
        originalName.value = form.name.trim()
    } catch (e) {
        loadFailed.value = true
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

async function submit() {
    // Only text still in the domain input that is not a domain stops the save; a message from an
    // earlier attempt does not (the server checks the domains again).
    if (!addDomain()) return
    if (!form.name.trim()) {
        errors.name = __('validation.required', { attribute: __('organizations.name') })
        return
    }

    saving.value = true
    const payload = {
        name: form.name.trim(),
        domains: form.domains,
        account_manager_id: form.account_manager?.id ?? null,
        sales_manager_id: form.sales_manager?.id ?? null,
        notes: form.notes || null,
    }
    try {
        const res = isEdit.value ? await http.patch(`/organizations/${id}`, payload) : await http.post('/organizations', payload)
        // Handed to the detail page's alert: this form's own alert unmounts with the redirect.
        successHandler(res, SHOW_COMPONENT)
        const newId = res.data?.data?.id ?? id
        router.push(`/organizations/${newId}`)
    } catch (e) {
        errorHandler(e, COMPONENT, {
            setErrors: (errs) => {
                Object.entries(errs ?? {}).forEach(([key, msg]) => {
                    if (key.startsWith('domains')) domainError.value = msg
                    else errors[key] = msg
                })
            },
        })
    } finally {
        saving.value = false
    }
}

onMounted(() => { if (isEdit.value) load() })
</script>

<style scoped>
.remove-domain { font-size: .6rem; }
</style>
