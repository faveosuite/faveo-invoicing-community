<template>
    <div class="py-3">
        <Skeleton v-if="loading" title :lines="8" />

        <!-- Content is sanitized server-side by HTMLPurifier on save (see BaseModel) -->
        <div v-else-if="page" class="page-body client-prose text-[14px] leading-6 text-ink-2" v-html="page.content"></div> <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->

        <div v-else class="py-12 text-center">
            <mat-icon icon="fa-solid fa-file-lines" class="mb-4 text-5xl text-ink-4" />
            <h1 class="m-0 text-2xl font-semibold text-ink-3">{{ __('message.page_not_found') }}</h1>
            <RouterLink to="/" class="client-btn mt-4">{{ __('message.go_to_home') }}</RouterLink>
        </div>
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, watch, onUnmounted } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler } from '@/helpers/responseHandler.js'
import { setPageTitle } from '@/core/composables/useBreadcrumb.js'
import { setMetaDescription } from '@/core/composables/useSeoMeta.js'

const route   = useRoute()
const loading = ref(true)
const page    = ref(null)

async function loadPage(slug) {
    loading.value = true
    page.value = null
    try {
        const { data } = await http.get(`page-content/${slug}`)
        page.value = data?.data ?? null
        if (page.value?.name) {
            // Page-header banner title = the page name.
            setPageTitle(page.value.name)
            // No " | Company" suffix here — this page has its own real SEO
            // title (admin-editable, same one server-rendered in <title>
            // before Vue mounted). Appending a suffix client-side would make
            // the JS-rendered DOM title diverge from the indexed one.
            document.title = page.value.meta_title || page.value.name
            setMetaDescription(page.value.meta_description)
        } else {
            // This route owns document.title (clientRouter.js's afterEach
            // skips it entirely), so an unpublished/unknown slug must set its
            // own title here or the previous page's title stays in the tab.
            setPageTitle(__('message.page_not_found'))
            document.title = __('message.page_not_found')
        }
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        loading.value = false
    }
}

// Re-fetch when navigating directly between pages (slug changes, same route).
// slug is gone when navigating away (the route updates before this page unmounts).
watch(() => route.params.slug, (slug) => slug && loadPage(slug), { immediate: true })

// Clear the override when leaving so other routes keep their own titles.
onUnmounted(() => setPageTitle(null))
</script>

<style scoped>
/* client-prose (components.css) styles headings, lists, links and images. Tables and a few
   classes older pages were written with are covered here; :deep reaches the v-html content. */
.page-body :deep(table) { display: block; max-width: 100%; overflow-x: auto; margin: 0 0 12px; border-collapse: collapse; }
.page-body :deep(th),
.page-body :deep(td) { border: 1px solid var(--color-rule-soft); padding: 8px 12px; text-align: start; vertical-align: top; }
.page-body :deep(th),
.page-body :deep(thead td) { background-color: var(--color-page); font-weight: 600; color: var(--color-ink-1); }
.page-body :deep(figure) { margin: 0 0 12px; }
.page-body :deep(img) { border-radius: 6px; }
.page-body :deep(.img-fluid) { max-width: 100%; height: auto; }
</style>
