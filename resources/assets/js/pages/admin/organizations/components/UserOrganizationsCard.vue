<template>
    <div class="card card-light card-outline" data-test="user-organizations">
        <div class="card-header">
            <h5 id="user-organizations-title" class="card-title mb-0">{{ __('organizations.organizations') }}</h5>
        </div>
        <div class="card-body">
            <div v-if="loading" class="row justify-content-center py-2"><loader /></div>
            <template v-else>
                <div v-if="!organizations.length" class="mb-3" data-test="user-orgs-empty">
                    <p class="mb-1">{{ __('organizations.not_in_any') }}</p>
                    <p class="text-muted small mb-0">{{ __('organizations.not_in_any_hint') }}</p>
                </div>
                <ul v-else class="list-unstyled mb-3" aria-labelledby="user-organizations-title" data-test="user-orgs-list">
                    <li v-for="org in organizations" :key="org.id" class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <OrganizationChips :organizations="[org]" />
                        <span class="d-flex align-items-center gap-1 flex-shrink-0">
                            <span v-if="org.is_primary && organizations.length > 1" class="badge text-bg-warning" data-test="user-org-primary">
                                <i class="fas fa-star me-1" aria-hidden="true"></i>{{ __('organizations.primary') }}
                            </span>
                            <span class="badge text-bg-light border">{{ roleLabel(org.role) }}</span>
                        </span>
                    </li>
                </ul>

                <!-- Add to an existing organisation -->
                <div class="d-flex gap-2 align-items-end">
                    <div class="flex-grow-1 min-w-0">
                        <DynamicSelect
                            ref="selectRef"
                            name="add_to_organization"
                            :label="__('organizations.add_to_organization')"
                            :placeholder="__('organizations.search_organizations')"
                            apiEndpoint="/organizations"
                            optionLabel="name"
                            :value="target"
                            :onChange="(val) => target = val"
                        >
                            <template #option="option">
                                <span>{{ option.name }}</span>
                                <span v-if="option.domains?.length" class="text-muted small ms-1">{{ option.domains.join(', ') }}</span>
                            </template>
                        </DynamicSelect>
                    </div>
                    <div class="mb-3">
                        <action-button action="add" :iconOnly="true" :label="addLabel" :disabled="!target" :loading="saving" data-test="add-to-org" @click="add" />
                    </div>
                </div>

                <!-- …or create one on the spot -->
                <div v-if="!creating" class="small">
                    <span class="text-muted">{{ __('organizations.or') }}</span>
                    <button ref="showCreateEl" type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline" data-test="show-create" @click="openCreate">
                        <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('organizations.create_new') }}
                    </button>
                </div>
                <form v-else class="border rounded p-2" data-test="create-form" @submit.prevent="createAndAdd">
                    <label class="form-label fw-bold small" for="new-organization-name">{{ __('organizations.new_organization_name') }}</label>
                    <input id="new-organization-name" ref="nameInput" v-model="newName" class="form-control form-control-sm mb-2" :maxlength="ORGANIZATION_NAME_MAX" required data-test="new-org-name">
                    <!-- The prefilled company often names an organisation that already exists: offer it. -->
                    <DuplicateOrganizationNotice :name="newName" useLabel="organizations.add_instead" @use="addInstead" />
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary btn-sm" :disabled="newName.trim().length < ORGANIZATION_NAME_MIN || saving" data-test="create-and-add">
                            <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('organizations.create_and_add') }}
                        </button>
                        <button type="button" class="btn btn-light btn-sm" @click="closeCreate">{{ __('message.cancel') }}</button>
                    </div>
                </form>
            </template>
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { ORGANIZATION_NAME_MAX, ORGANIZATION_NAME_MIN, roleLabel } from '../organizationUtils.js'
import OrganizationChips from './OrganizationChips.vue'
import DuplicateOrganizationNotice from './DuplicateOrganizationNotice.vue'

const props = defineProps({
    userId: { type: [Number, String], required: true },
    // The client's free-text company, offered as the new organisation's name.
    company: { type: String, default: '' },
    componentName: { type: String, default: 'user-show' },
})

const emit = defineEmits(['loaded'])

const loading = ref(true)
const saving = ref(false)
const organizations = ref([])
const target = ref(null)
const creating = ref(false)
const newName = ref('')
const nameInput = ref(null)
const selectRef = ref(null)
const showCreateEl = ref(null)

// The icon-only Add button says which organisation it adds to.
const addLabel = computed(() => target.value
    ? `${__('organizations.add_to_organization')}: ${target.value.name}`
    : __('organizations.add_to_organization'))

async function load() {
    try {
        const res = await http.get(`/users/${props.userId}/organizations`)
        organizations.value = res.data?.data ?? []
        emit('loaded', organizations.value)
    } catch (e) {
        errorHandler(e, props.componentName)
    } finally {
        loading.value = false
    }
}

// No role is sent: a client who is already a member keeps the role they have, and is told so.
async function addTo(organization, message) {
    const res = await http.post(`/organizations/${organization.id}/members`, { user_ids: [Number(props.userId)] })
    const added = (res.data?.data?.added ?? []).map(Number).includes(Number(props.userId))
    const text = added ? message : __('organizations.already_member_of', { name: organization.name })
    successHandler({ ...res, data: { ...res.data, message: text } }, props.componentName)
    await load()
}

async function add() {
    if (!target.value) return
    saving.value = true
    try {
        await addTo(target.value, __('organizations.added_to', { name: target.value.name }))
        target.value = null
        saving.value = false
        // The Add button is disabled once the choice is cleared: focus goes back to the search box,
        // ready for another organisation, instead of falling to the page.
        await nextTick()
        selectRef.value?.focus()
    } catch (e) {
        errorHandler(e, props.componentName)
    } finally {
        saving.value = false
    }
}

async function addInstead(organization) {
    saving.value = true
    try {
        await addTo(organization, __('organizations.added_to', { name: organization.name }))
        newName.value = ''
        await closeCreate()
    } catch (e) {
        errorHandler(e, props.componentName)
    } finally {
        saving.value = false
    }
}

// The form, and the button that had focus in it, go away: focus returns to "Create new".
async function closeCreate() {
    creating.value = false
    await nextTick()
    showCreateEl.value?.focus()
}

function openCreate() {
    creating.value = true
    newName.value = newName.value || (props.company ?? '').trim()
    nextTick(() => nameInput.value?.focus())
}

async function createAndAdd() {
    const name = newName.value.trim()
    if (name.length < ORGANIZATION_NAME_MIN) return
    saving.value = true
    try {
        const res = await http.post('/organizations', { name })
        const organization = res.data?.data
        await addTo(organization, __('organizations.created_and_added', { name: organization.name }))
        newName.value = ''
        await closeCreate()
    } catch (e) {
        errorHandler(e, props.componentName)
    } finally {
        saving.value = false
    }
}

onMounted(load)
</script>
