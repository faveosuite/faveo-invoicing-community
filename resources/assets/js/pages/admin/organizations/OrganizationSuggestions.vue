<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 ref="titleEl" class="card-title focus-target" tabindex="-1">{{ __('organizations.suggestions') }}</h4>
                <div class="card-tools">
                    <button class="btn btn-tool" type="button" data-test="refresh" :aria-disabled="refreshing ? 'true' : 'false'" :aria-busy="refreshing ? 'true' : 'false'" :aria-label="__('organizations.refresh_suggestions')" v-tooltip="__('organizations.refresh_suggestions')" @click="refresh">
                        <i class="fas fa-sync" :class="{ 'fa-spin': refreshing }" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <p class="text-muted">{{ __('organizations.suggestions_intro') }}</p>

                <!-- Last action, with a one-click undo -->
                <output v-if="lastAction" class="alert alert-success d-flex flex-wrap align-items-center gap-2 py-2" data-test="last-action">
                    <i class="fas fa-check-circle" aria-hidden="true"></i>
                    <span>{{ lastAction.message }}</span>
                    <button ref="undoLastEl" type="button" class="btn btn-xs btn-light ms-auto" :aria-disabled="busy === lastAction.row.id ? 'true' : 'false'" :aria-busy="busy === lastAction.row.id ? 'true' : 'false'" :aria-label="__('organizations.undo_named', { name: lastAction.row.name })" data-test="undo-last" @click="undo(lastAction.row)">
                        <i class="fas fa-undo me-1" aria-hidden="true"></i>{{ __('organizations.undo') }}
                    </button>
                </output>

                <div class="d-flex flex-wrap gap-2 mb-3">
                    <select v-model="status" class="form-select form-select-sm w-auto" :aria-label="__('message.status')" data-test="status" @change="lastAction = null; load(1)">
                        <option value="pending">{{ __('organizations.status_pending') }}</option>
                        <option value="accepted">{{ __('organizations.status_accepted') }}</option>
                        <option value="merged">{{ __('organizations.status_merged') }}</option>
                        <option value="ignored">{{ __('organizations.status_ignored') }}</option>
                    </select>
                    <select v-model="strength" class="form-select form-select-sm w-auto" :aria-label="__('organizations.strength')" data-test="strength" @change="load(1)">
                        <option value="">{{ __('organizations.any') }}</option>
                        <option value="strong">{{ __('organizations.strength_strong') }}</option>
                        <option value="medium">{{ __('organizations.strength_medium') }}</option>
                        <option value="weak">{{ __('organizations.strength_weak') }}</option>
                    </select>
                    <input v-model="search" class="form-control form-control-sm w-auto" type="search" :placeholder="__('message.search')" :aria-label="__('message.search')" @keydown.enter="load(1)">
                </div>

                <div v-if="loading" class="row justify-content-center py-3"><loader /></div>
                <LoadFailed v-else-if="loadFailed" :message="__('organizations.suggestions_load_failed')" @retry="load()" />
                <p v-else-if="!rows.length" class="text-muted" data-test="empty">{{ __('organizations.no_suggestions') }}</p>
                <div v-else class="table-responsive">
                    <table class="table align-middle" data-test="suggestions">
                        <thead>
                            <tr>
                                <th>{{ __('organizations.name') }}</th>
                                <th>{{ __('organizations.domains') }}</th>
                                <th>{{ __('organizations.why_suggested') }}</th>
                                <th>{{ __('organizations.members') }}</th>
                                <th class="text-end">{{ __('message.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id" :data-test="`suggestion-${row.id}`">
                                <td>
                                    <template v-if="status === 'pending' && row.matches_organization">
                                        <span>{{ row.name }}</span>
                                        <div class="small" :data-test="`matches-${row.id}`">
                                            <span class="badge bg-info text-dark">{{ __('organizations.matches_organization', { name: row.matches_organization.name }) }}</span>
                                            <RouterLink :to="`/organizations/${row.matches_organization.id}`" class="ms-1" :aria-label="__('organizations.view_named', { name: row.matches_organization.name })" :data-test="`matches-link-${row.id}`">{{ __('message.view') }}</RouterLink>
                                        </div>
                                    </template>
                                    <input v-else-if="status === 'pending'" v-model="names[row.id]" class="form-control form-control-sm suggestion-name" :aria-label="__('organizations.suggestion_name_for', { domain: row.domain || row.name })" :data-test="`name-${row.id}`">
                                    <template v-else>
                                        <span>{{ row.name }}</span>
                                        <div v-if="row.organization_id && status !== 'ignored'" class="small" :data-test="`resolved-${row.id}`">
                                            <RouterLink v-if="row.organization_name" :to="`/organizations/${row.organization_id}`">{{ __('organizations.resolved_into', { name: row.organization_name }) }}</RouterLink>
                                        </div>
                                    </template>
                                </td>
                                <td>{{ row.domain || '—' }}</td>
                                <td class="small suggestion-reasons">
                                    <span :class="strengthBadge(row.strength)">{{ __(`organizations.strength_${row.strength}`) }}</span>
                                    <ul v-if="row.reasons?.length" class="mb-0 mt-1 ps-3" :data-test="`reasons-${row.id}`">
                                        <li v-for="(reason, i) in row.reasons" :key="i">{{ reason }}</li>
                                    </ul>
                                </td>
                                <td class="small">
                                    <div v-for="m in row.members" :key="m.id">
                                        <RouterLink :to="`/users/${m.id}`">{{ m.name || m.email }}</RouterLink>
                                        <span class="text-muted text-break"> &lt;{{ m.email }}&gt;</span>
                                    </div>
                                    <div v-if="row.members_count > row.members.length" class="text-muted">{{ __('organizations.more_members', { count: row.members_count - row.members.length }) }}</div>
                                </td>
                                <td v-if="status === 'pending'" class="text-end">
                                    <!-- Stacked, so all three actions fit the card at laptop widths. Each names its row for screen readers.
                                         While a request runs they are marked busy (aria-disabled), not disabled: a disabled
                                         button drops keyboard focus to the page. A press meanwhile is ignored. -->
                                    <div class="d-flex flex-column align-items-end gap-1">
                                        <!-- The domain already belongs to an organisation: merge into it, never create a second one. -->
                                        <button v-if="row.matches_organization" class="btn btn-xs btn-primary text-nowrap" type="button" :data-test="`merge-match-${row.id}`" :aria-label="__('organizations.merge_into_named', { suggestion: row.name, name: row.matches_organization.name })" :aria-disabled="busy === row.id ? 'true' : 'false'" :aria-busy="busy === row.id ? 'true' : 'false'" @click="mergeInto(row, row.matches_organization)">{{ __('organizations.merge_into_name', { name: row.matches_organization.name }) }}</button>
                                        <template v-else>
                                            <button class="btn btn-xs btn-primary text-nowrap" type="button" :data-test="`accept-${row.id}`" :aria-label="__('organizations.accept_named', { name: names[row.id] || row.name })" :aria-disabled="busy === row.id ? 'true' : 'false'" :aria-busy="busy === row.id ? 'true' : 'false'" @click="accept(row)">{{ __('organizations.accept') }}</button>
                                            <button class="btn btn-xs btn-light text-nowrap" type="button" :data-test="`merge-${row.id}`" :aria-label="__('organizations.merge_named', { name: row.name })" :aria-disabled="busy === row.id ? 'true' : 'false'" :aria-busy="busy === row.id ? 'true' : 'false'" @click="openMerge(row)">{{ __('organizations.merge') }}</button>
                                        </template>
                                        <button class="btn btn-xs btn-light text-nowrap" type="button" :data-test="`ignore-${row.id}`" :aria-label="__('organizations.ignore_named', { name: row.name })" :aria-disabled="busy === row.id ? 'true' : 'false'" :aria-busy="busy === row.id ? 'true' : 'false'" @click="ignore(row)">{{ __('organizations.ignore') }}</button>
                                    </div>
                                </td>
                                <td v-else class="text-end">
                                    <button v-if="row.can_undo" class="btn btn-xs btn-light text-nowrap" type="button" :data-test="`undo-${row.id}`" :aria-label="__('organizations.undo_named', { name: row.name })" :aria-disabled="busy === row.id ? 'true' : 'false'" :aria-busy="busy === row.id ? 'true' : 'false'" @click="undo(row)">
                                        <i class="fas fa-undo me-1" aria-hidden="true"></i>{{ __('organizations.undo') }}
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="lastPage > 1 && !loadFailed" class="d-flex justify-content-end gap-2 align-items-center">
                    <button class="btn btn-sm btn-light" type="button" :disabled="page <= 1" :aria-label="__('message.previous')" data-test="previous-page" @click="load(page - 1)">&lsaquo;</button>
                    <span class="small">{{ page }} / {{ lastPage }}</span>
                    <button class="btn btn-sm btn-light" type="button" :disabled="page >= lastPage" :aria-label="__('message.next')" data-test="next-page" @click="load(page + 1)">&rsaquo;</button>
                </div>
            </div>
        </div>

        <AppModal :showModal="Boolean(mergeRow)" :onClose="() => { mergeRow = null; mergeTarget = null }" :showCloseBtn="false">
            <template #title><h4>{{ __('organizations.merge_into') }}</h4></template>
            <template #fields>
                <DynamicSelect
                    name="merge_target"
                    :label="__('organizations.select_organization')"
                    apiEndpoint="/organizations"
                    optionLabel="name"
                    :value="mergeTarget"
                    :onChange="(val) => mergeTarget = val"
                />
            </template>
            <template #controls>
                <action-button action="save" :label="__('organizations.merge_into')" :disabled="!mergeTarget" :loading="busy === mergeRow?.id" data-test="confirm-merge" @click="merge" />
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { nextTick, onMounted, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import LoadFailed from '@/components/Reusable/LoadFailed.vue'
import { strengthBadge } from './organizationUtils.js'

const COMPONENT = 'organization-suggestions'
const API = '/organization-suggestions'

const loading = ref(true)
const loadFailed = ref(false)
const refreshing = ref(false)
const rows = ref([])
// The name box of each pending row, and the name the server last offered for it.
const names = reactive({})
const offeredNames = {}
const status = ref('pending')
const strength = ref('')
const search = ref('')
const page = ref(1)
const lastPage = ref(1)
const busy = ref(null)
const mergeRow = ref(null)
const mergeTarget = ref(null)
const lastAction = ref(null)
const titleEl = ref(null)
const undoLastEl = ref(null)
let latestLoad = 0

// The row (or banner) an action was taken from re-renders or goes away, which would drop focus to
// the page. Focus moves on instead: to the new Undo button after an action, to the list's heading
// after an undo, and back to the button that was pressed when the request failed.
async function moveFocus(target, opener = null) {
    await nextTick()
    const el = target?.value ?? (opener?.isConnected ? opener : null)
    el?.focus()
}

// Fills the name boxes, but keeps a name staff have typed: acting on one row reloads the others.
function offerNames() {
    rows.value.forEach(row => {
        if (names[row.id] === undefined || names[row.id] === offeredNames[row.id]) names[row.id] = row.name
        offeredNames[row.id] = row.name
    })
}

// After an action the list is reloaded in place (quiet): swapping it for the loader would remove
// the button that has focus while the request runs.
async function load(p = page.value, { quiet = false } = {}) {
    const request = ++latestLoad
    if (!quiet) loading.value = true
    try {
        const res = await http.get(API, { params: { status: status.value, strength: strength.value || undefined, 'search-query': search.value || undefined, page: p } })
        // The filters changed meanwhile: a newer request is on its way.
        if (request !== latestLoad) return
        const data = res.data?.data ?? {}
        rows.value = data.data ?? []
        page.value = data.current_page ?? 1
        lastPage.value = data.last_page ?? 1
        loadFailed.value = false
        // Acting on the last row of the last page empties it: show the page that is now the last.
        if (!rows.value.length && page.value > lastPage.value) {
            await load(lastPage.value, { quiet })
            return
        }
        offerNames()
    } catch (e) {
        if (request !== latestLoad) return
        loadFailed.value = true
        errorHandler(e, COMPONENT)
    } finally {
        if (request === latestLoad) loading.value = false
    }
}

// The button stays enabled (aria-disabled) while refreshing: disabling it would drop keyboard
// focus to the page. A second press while one refresh runs is ignored.
async function refresh() {
    if (refreshing.value) return
    refreshing.value = true
    try {
        successHandler(await http.post(`${API}/refresh`), COMPONENT)
        await load(1)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        refreshing.value = false
    }
}

async function act(row, path, payload = {}, opener = document.activeElement) {
    if (busy.value !== null) return false
    busy.value = row.id
    try {
        const res = await http.post(`${API}/${row.id}/${path}`, payload)
        // Shown in the undo banner rather than the page alert, so it carries its Undo button.
        lastAction.value = { row: { id: row.id, name: payload.name || row.name }, message: res.data?.message ?? '' }
        await load(page.value, { quiet: true })
        busy.value = null
        await moveFocus(undoLastEl)
        return true
    } catch (e) {
        errorHandler(e, COMPONENT)
        busy.value = null
        await moveFocus(null, opener)
        return false
    }
}

async function undo(row) {
    if (busy.value !== null) return
    const opener = document.activeElement
    busy.value = row.id
    try {
        successHandler(await http.post(`${API}/${row.id}/undo`), COMPONENT)
        await load(page.value, { quiet: true })
        // The banner (and its Undo button, which may have focus) goes only now, right before focus moves.
        lastAction.value = null
        busy.value = null
        await moveFocus(titleEl)
    } catch (e) {
        errorHandler(e, COMPONENT)
        busy.value = null
        await moveFocus(null, opener)
    }
}

const accept = (row) => act(row, 'accept', { name: (names[row.id] || row.name).trim() })
const openMerge = (row) => { if (busy.value === null) mergeRow.value = row }
const ignore = (row) => act(row, 'ignore')

const mergeInto = (row, organization, opener) => act(row, 'merge', { organization_id: organization.id }, opener)

// From the dialog: once it has closed (it hands focus back to the row's Merge button, which is gone
// by then), focus goes to the new Undo button.
async function merge() {
    if (!mergeRow.value || !mergeTarget.value) return
    if (await mergeInto(mergeRow.value, mergeTarget.value, document.activeElement)) {
        mergeRow.value = null
        mergeTarget.value = null
        await moveFocus(undoLastEl)
    }
}

onMounted(() => load(1))
</script>

<style scoped>
/* Focus is moved to the heading by script only (tabindex -1): no outline box around it. */
.focus-target:focus { outline: none; }
.suggestion-name { min-width: 10rem; }
.suggestion-reasons { min-width: 14rem; }
</style>
