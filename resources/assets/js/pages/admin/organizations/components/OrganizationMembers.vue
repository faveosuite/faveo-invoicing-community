<template>
    <div>
        <div class="row g-2 align-items-end mb-3" data-test="add-members">
            <div class="col-lg-4 col-md-6">
                <DynamicSelect
                    name="clients"
                    :label="__('organizations.search_clients')"
                    apiEndpoint="/users"
                    :apiParams="{ role: 'user', limit: CLIENT_SEARCH_LIMIT }"
                    optionLabel="email"
                    :multiple="true"
                    :value="pickedClients"
                    :onChange="(val) => pickedClients = val ?? []"
                />
            </div>
            <!-- A refused address is reported on this box (aria-invalid + described by the message), not only at the top of the page. -->
            <div ref="emailsEl" class="col-lg-4 col-md-6" data-test="emails-field">
                <TextField name="emails" type="textarea" :rows="1" :label="__('organizations.add_by_email')" :value="emailText" :onChange="onEmailsInput" :error="emailError || undefined" placeholder="jane@acme.test" />
            </div>
            <!-- Wide enough for the longest role ("Technical contact") at any width. -->
            <div class="col-lg col-md new-member-role" data-test="member-role-col">
                <!-- Applies to clients who join now; existing members keep their role (change it in the list). -->
                <label class="form-label fw-bold" for="member-role" data-test="member-role-label">{{ __('organizations.role_for_new_members') }}</label>
                <select id="member-role" v-model="newRole" class="form-select mb-3">
                    <option v-for="role in ORGANIZATION_ROLES" :key="role" :value="role">{{ roleLabel(role) }}</option>
                </select>
            </div>
            <div class="col-auto mb-3">
                <action-button action="add" :iconOnly="false" :label="__('organizations.add_members')" :loading="adding" data-test="add-members-btn" @click="addMembers" />
            </div>
        </div>

        <!-- Focus lands here when the row a control belonged to is removed or redrawn. -->
        <section ref="tableEl" class="members-table" tabindex="-1" :aria-label="__('organizations.members')" data-test="members-table">
            <DataTable ref="dtRef" :url="`/organizations/${organizationId}/members`" :dataColumns="['name', 'email', 'role', 'is_primary', 'action']" :option="options" />
        </section>

        <DeleteModal
            v-if="removing"
            :showModal="true"
            :onClose="() => removing = null"
            :deleteUrl="`/organizations/${organizationId}/members/${removing.user_id}`"
            :title="__('organizations.remove_member')"
            :btnLabel="__('organizations.remove_member')"
            :message="__('organizations.remove_member_confirm', { name: removing.name || removing.email })"
            :componentName="componentName"
            @deleted="onRemoved"
        />
    </div>
</template>

<script setup>
import { h, nextTick, ref } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import { ORGANIZATION_ROLES, roleLabel } from '../organizationUtils.js'

const props = defineProps({
    organizationId: { type: Number, required: true },
    componentName: { type: String, default: 'organization-show' },
})
const emit = defineEmits(['changed'])

const CLIENT_SEARCH_LIMIT = 20

const dtRef = ref(null)
const pickedClients = ref([])
const emailText = ref('')
const newRole = ref('member')
const adding = ref(false)
const removing = ref(null)
const tableEl = ref(null)
const emailsEl = ref(null)
const emailError = ref('')

function onEmailsInput(value) {
    emailText.value = value
    emailError.value = ''
}

// The server's refusals of what was typed in the e-mail box ("emails", or "emails.2" for one line).
function emailErrors(e) {
    const messages = e?.response?.data?.message
    if (!messages || typeof messages !== 'object') return []
    return Object.entries(messages).filter(([key]) => key === 'emails' || key.startsWith('emails.')).map(([, text]) => String(text))
}

function refresh() {
    dtRef.value?.refresh?.()
    emit('changed')
}

async function addMembers() {
    const userIds = pickedClients.value.map(c => c.id)
    const emails = emailText.value.split(/[\s,;]+/).map(e => e.trim()).filter(Boolean)
    if (!userIds.length && !emails.length) return

    adding.value = true
    try {
        const payload = { role: newRole.value }
        if (userIds.length) payload.user_ids = userIds
        if (emails.length) payload.emails = emails
        const res = await http.post(`/organizations/${props.organizationId}/members`, payload)
        successHandler(res, props.componentName)
        pickedClients.value = []
        emailText.value = ''
        emailError.value = ''
        refresh()
    } catch (e) {
        const refused = emailErrors(e)
        if (refused.length) {
            // Shown under the box (it says nobody was added), and focus goes to the box to fix it.
            emailError.value = refused.join(' ')
            await nextTick()
            emailsEl.value?.querySelector?.('textarea')?.focus()
        } else {
            errorHandler(e, props.componentName)
        }
    } finally {
        adding.value = false
    }
}

// The removed member's row, and the Remove button the dialog would hand focus back to, are gone:
// focus moves to the members table instead of falling to the page (after the dialog has closed).
async function onRemoved() {
    removing.value = null
    refresh()
    await nextTick()
    tableEl.value?.focus()
}

// Returns false when the server refused the change.
async function updateMember(row, data) {
    try {
        const res = await http.patch(`/organizations/${props.organizationId}/members/${row.user_id}`, data)
        successHandler(res, props.componentName)
        // "Make primary" turns into the star, so the button that had focus goes away.
        if ('is_primary' in data) tableEl.value?.focus()
        refresh()
        return true
    } catch (e) {
        errorHandler(e, props.componentName)
        return false
    }
}

// A refused role goes back to the one the member still has.
async function changeRole(row, select) {
    if (!await updateMember(row, { role: select.value })) select.value = row.role
}

// Per-row controls are named after the member, so a screen reader can tell the rows apart (the
// e-mail too, since two clients can share a name).
function memberName(row) {
    if (row.name && row.email) return `${row.name} (${row.email})`
    return row.name || row.email || ''
}

const options = {
    headings: {
        name: __('message.name'),
        email: __('message.email'),
        role: __('organizations.role'),
        is_primary: __('organizations.primary'),
        action: __('message.actions'),
    },
    templates: {
        name: (f, row) => h(RouterLink, { to: `/users/${row.user_id}` }, () => row.name || '—'),
        role: (f, row) => h('select', {
            class: 'form-select form-select-sm member-role-select',
            value: row.role,
            'aria-label': __('organizations.role_of', { name: memberName(row) }),
            onChange: (e) => changeRole(row, e.target),
        }, ORGANIZATION_ROLES.map(role => h('option', { value: role, selected: role === row.role }, roleLabel(role)))),
        // The primary member's star is named for screen readers, as the other rows' buttons are.
        is_primary: (f, row) => row.is_primary
            ? h('span', { title: __('organizations.primary'), 'data-test': 'primary-marker' }, [
                h('i', { class: 'fas fa-star text-warning', 'aria-hidden': 'true' }),
                h('span', { class: 'visually-hidden' }, __('organizations.primary_organization_of', { name: memberName(row) })),
            ])
            : h('button', {
                class: 'btn btn-xs btn-light',
                type: 'button',
                title: __('organizations.make_primary'),
                'aria-label': __('organizations.make_primary_for', { name: memberName(row) }),
                onClick: () => updateMember(row, { is_primary: true }),
            }, h('i', { class: 'far fa-star', 'aria-hidden': 'true' })),
        action: (f, row) => h('button', {
            class: 'btn btn-light table_btn',
            type: 'button',
            title: __('organizations.remove_member'),
            'aria-label': __('organizations.remove_member_named', { name: memberName(row) }),
            onClick: () => { removing.value = row },
        }, h('i', { class: 'fas fa-user-minus', 'aria-hidden': 'true' })),
    },
    sortable: [],
    filterable: true,
}
</script>

<style scoped>
/* Focus is moved here by script only (tabindex -1): no outline box around the whole table. */
.members-table:focus { outline: none; }
.new-member-role { min-width: 12rem; }
.members-table :deep(.member-role-select) { min-width: 9.5rem; }
</style>
