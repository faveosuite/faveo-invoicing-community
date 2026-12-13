<template>
    <!-- Download a release of the order's product: latest up front, older ones on request. Shared by the orders list and the order page. -->
    <modal v-if="order" :showModal="!!order" :onClose="closeDownloadModal" classname="modal-lg" :showCloseBtn="false" :showControls="false">
        <template #title>
            <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.download_product', { product: downloadRow?.product_name ?? '' }) }}</h2>
        </template>
        <template #fields>
            <alert componentName="order-download" />

            <Skeleton v-if="versionsLoading" class="flex flex-col gap-3 py-2"><span v-for="n in 3" :key="n" class="skel skel-box !min-h-16"></span></Skeleton>

            <div v-else-if="!featured.length" class="px-3 py-10 text-center">
                <i class="fa-solid fa-box-open mb-3 block text-4xl text-ink-4" aria-hidden="true"></i>
                <h3 class="m-0 mb-1 text-[16px] font-semibold text-ink-1">{{ __('message.no_versions_yet') }}</h3>
                <p class="m-0 text-[13px] text-ink-3">{{ __('message.no_versions_yet_hint') }}</p>
            </div>

            <template v-else>
                <!-- A notice, not an error: older versions still download. One line on wider screens,
                     with the single main Renew action at the end. -->
                <div v-if="versionsMeta.updates_ended_on" class="mb-4 flex flex-wrap items-center gap-2 rounded-lg border border-solid border-state-warn-rule bg-state-warn-bg px-3 py-2 text-[14px] text-state-warn-ink sm:flex-nowrap" role="status">
                    <i class="fa-solid fa-circle-exclamation shrink-0" aria-hidden="true"></i>
                    <span class="flex-1">
                        {{ __('message.updates_ended_download_older', { date: formatDate(versionsMeta.updates_ended_on) }) }}
                    </span>
                    <button type="button" class="client-btn client-btn-sm shrink-0 whitespace-nowrap sm:ms-auto" @click="renewFromVersions">{{ __('message.renew_now') }}</button>
                </div>

                <!-- Latest release; when that's an RC/Beta, the latest official one follows it. -->
                <!-- With two cards, make the safe pick obvious: Official = recommended badge + solid button,
                     RC/Beta = outline button + an amber "not for live use" line. -->
                <div v-for="version in featured" :key="version.version" class="mb-3 rounded-lg border border-solid border-rule-soft p-5">
                    <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                        <div class="flex-1">
                            <div class="mb-1 text-[13px] text-ink-3">
                                {{ featuredLabel(version) }}
                                <span v-if="featured.length > 1 && version.release_type === 'official'" class="ms-2 inline-flex rounded-full bg-green-700 px-2.5 py-0.5 text-[12px] font-semibold text-white">{{ __('message.recommended') }}</span>
                            </div>
                            <div class="mb-2 text-[26px] leading-none font-semibold text-ink-1">{{ version.version }}</div>
                            <div class="flex flex-wrap gap-3 text-[13px] text-ink-3">
                                <span v-if="releaseTypes[version.release_type]">
                                    <i :class="[releaseTypes[version.release_type].icon, 'me-1']" aria-hidden="true"></i>{{ releaseTypes[version.release_type].label }}
                                </span>
                                <span>{{ __('message.released_on', { date: formatDate(version.created_at) }) }}</span>
                            </div>
                            <div v-if="featured.length > 1" :class="['mt-2 text-[13px]', isPreview(version) ? 'text-state-warn-ink' : 'text-ink-3']">
                                <i v-if="isPreview(version)" class="fa-solid fa-triangle-exclamation me-1" aria-hidden="true"></i>{{ releaseHint(version) }}
                            </div>
                        </div>
                        <button v-if="version.can_download && version.download_url" type="button"
                                :class="[isPreview(version) ? 'client-btn-alt' : 'client-btn', 'shrink-0 self-start md:self-center']"
                                @click="downloadVersion(version)">
                            <i class="fa-solid fa-download" aria-hidden="true"></i>{{ __('message.download') }}
                        </button>
                        <button v-else type="button" class="client-btn shrink-0 self-start md:self-center" @click="renewFromVersions">
                            <i class="fa-solid fa-lock" aria-hidden="true"></i>{{ __('message.renew_to_download') }}
                        </button>
                    </div>
                    <!-- One heading for every card (the upload's free-typed title varied card to card).
                         Notes keep their formatting (headings, lists); long ones are clamped until "Show more". -->
                    <div v-if="version.description" class="mt-3 border-0 border-t border-solid border-rule-soft pt-3">
                        <div class="mb-1 text-[14px] font-medium text-ink-1">{{ __('message.release_notes') }}</div>
                        <!-- HTML cleaned server-side (ClientController::safeReleaseNotes) -->
                        <div :id="`notes-${version.version}`"
                             :class="['release-notes text-[14px] text-ink-3', { 'release-notes-clamped': longNotes(version) && !openNotes.has(version.version) }]"
                             v-html="version.description"></div> <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
                        <button v-if="longNotes(version)" type="button" class="cursor-pointer border-0 bg-transparent p-0 text-[13px] font-medium text-portal-header hover:underline"
                                :aria-expanded="openNotes.has(version.version) ? 'true' : 'false'" :aria-controls="`notes-${version.version}`"
                                @click="toggleNotes(version.version)">
                            {{ openNotes.has(version.version) ? __('message.show_less') : __('message.show_more') }}
                        </button>
                    </div>
                </div>

                <!-- Only versions other than the cards above; hidden when there are none. -->
                <button v-if="versionsMeta.has_previous" type="button" class="cursor-pointer border-0 bg-transparent p-0 text-[14px] font-medium text-portal-header hover:underline" @click="showPrevious = !showPrevious">
                    {{ showPrevious ? __('message.hide_previous_versions') : __('message.show_previous_versions') }}
                    <i :class="[showPrevious ? 'fa-solid fa-chevron-up' : 'fa-solid fa-chevron-down', 'ms-2 text-xs']" aria-hidden="true"></i>
                </button>

                <div v-if="showPrevious && versionsMeta.has_previous" class="mt-2">
                    <div class="dt-sticky-shell dt-tab-shell">
                        <data-table :key="downloadVersionsUrl" :url="downloadVersionsUrl" :dataColumns="versionColumns" :option="versionOptions"
                                    scroll_to="order_versions" alertComponentName="order-download" :top-pager="true" />
                    </div>
                </div>
            </template>
        </template>
    </modal>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { h, ref, computed, watch } from 'vue'
import { makeRequestAdapter, paginatedResponse } from '@/helpers/tableUtils'
import { __ } from '@/plugins/i18n'
import { useDateTime } from '@/core/composables/useDateTime'
import { useDownload } from '@/core/composables/useDownload'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'

const { formatDate }   = useDateTime()
const { downloadFile } = useDownload()
const baseUrl = useBaseUrl()

// ─── Download Modal ──────────────────────────────────────────
// The order being downloaded (id, product_name); the popup shows while it's set.
const props = defineProps({ order: { type: Object, default: null } })
const emit  = defineEmits(['close', 'renew'])
const downloadRow         = computed(() => props.order)
const downloadVersionsUrl = computed(() => downloadRow.value ? `${baseUrl}/get-versions/${downloadRow.value.id}` : null)

const versionColumns = ['version', 'created_at', 'action']
// Icon + tooltip instead of a badge squeezed into the version text.
const releaseTypes = {
    official:    { icon: 'fa-solid fa-circle-check text-state-ok', label: __('message.official') },
    pre_release: { icon: 'fa-solid fa-flask text-state-warn',        label: __('message.release_candidate') },
    beta:        { icon: 'fa-solid fa-bug text-sky-600',             label: __('message.beta') },
}
const icon = cls => h('i', { class: cls, 'aria-hidden': 'true' })
const versionOptions = {
    headings: {
        version:    __('message.version'),
        created_at: __('message.released'),
        action:     __('message.file'),
    },
    templates: {
        version: (_, row) => {
            const type = releaseTypes[row.release_type]
            return h('span', { class: 'whitespace-nowrap' }, type
                ? [h('i', { class: `${type.icon} me-2`, title: type.label, 'aria-hidden': 'true' }), h('span', { class: 'sr-only' }, `${type.label}: `), row.version]
                : [row.version])
        },
        created_at: (_, row) => h('span', { class: 'whitespace-nowrap' }, formatDate(row.created_at)),
        action: (_, row) => (row.can_download && row.download_url
            ? h('button', { type: 'button', class: 'client-btn client-btn-sm whitespace-nowrap', onClick: () => downloadVersion(row) },
                [icon('fa-solid fa-download'), __('message.download')])
            : h('button', { type: 'button', class: 'client-btn-alt client-btn-sm whitespace-nowrap', onClick: renewFromVersions },
                [icon('fa-solid fa-lock'), __('message.renew_to_download')])),
    },
    sortable:   ['version', 'created_at'],
    filterable: true,
    texts: { filter: '', limit: '' },
    orderBy: { column: 'created_at', ascending: false },
    requestAdapter: makeRequestAdapter('created_at'),
    responseAdapter: paginatedResponse,
}

// Featured cards + "updates ended" notice come with page 1 of the same list.
const versionsLoading = ref(false)
const featured        = ref([])
const versionsMeta    = ref({})
const showPrevious    = ref(false)
const openNotes       = ref(new Set())

async function loadFeatured() {
    versionsLoading.value = true
    try {
        const res  = await http.get(downloadVersionsUrl.value, { params: { limit: 1 } })
        const data = res.data?.data ?? {}
        featured.value     = data.featured ?? []
        versionsMeta.value = { updates_ended_on: data.updates_ended_on, has_previous: !!data.has_previous }
    } catch (e) {
        errorHandler(e, 'order-download')
    } finally {
        versionsLoading.value = false
    }
}

const isPreview = (version) => ['pre_release', 'beta'].includes(version.release_type)

function releaseHint(version) {
    if (version.release_type === 'beta') return __('message.release_hint_beta')
    return isPreview(version) ? __('message.release_hint_pre_release') : __('message.release_hint_official')
}

function featuredLabel(version) {
    if (featured.value.length === 1) return __('message.latest_version')
    if (version.release_type === 'official') return __('message.latest_official_version')
    return version.release_type === 'beta' ? __('message.latest_beta_version') : __('message.latest_release_candidate')
}

// Release notes are HTML (GitHub Markdown is converted server-side); long ones get clamped.
const NOTES_PREVIEW = 150
// Parsed once per release (not on every render): cached by its HTML
const notesLength = new Map()
function longNotes(version) {
    const html = version.description ?? ''
    if (!notesLength.has(html)) notesLength.set(html, new DOMParser().parseFromString(html, 'text/html').body.textContent.trim().length)
    return notesLength.get(html) > NOTES_PREVIEW
}

function toggleNotes(key) {
    const next = new Set(openNotes.value)
    next.has(key) ? next.delete(key) : next.add(key)
    openNotes.value = next
}

// Each newly opened order starts fresh and loads its latest releases.
watch(() => props.order?.id, (id) => {
    if (!id) return
    featured.value     = []
    versionsMeta.value = {}
    showPrevious.value = false
    openNotes.value    = new Set()
    loadFeatured()
}, { immediate: true })

function closeDownloadModal() {
    emit('close')
}

// Google-Drive style: close the popup and let the download tray show progress (the tray
// can't sit above a modal with Bootstrap classes alone). Name first — closing clears the row.
function downloadVersion(version) {
    const name = `${downloadRow.value?.product_name ?? ''} ${version.version}`.trim()
    closeDownloadModal()
    downloadFile(version.download_url, name)
}

function renewFromVersions() {
    const row = downloadRow.value
    closeDownloadModal()
    emit('renew', row)
}
</script>

<style scoped>
.release-notes-clamped { max-height: 4.5em; overflow: hidden; }
.release-notes :deep(:is(h1, h2, h3, h4, h5, h6)) { font-size: 1rem; font-weight: 600; margin: .75rem 0 .25rem; }
.release-notes :deep(:first-child) { margin-top: 0; }
.release-notes :deep(:is(p, ul, ol)) { margin-bottom: .5rem; }
.release-notes :deep(ul), .release-notes :deep(ol) { padding-inline-start: 1.25rem; }
.release-notes :deep(img) { max-width: 100%; height: auto; }
</style>
