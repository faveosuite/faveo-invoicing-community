<template>
    <div>
        <template v-if="!loadingGroups">
            <!-- Every product group, to switch here instead of only from the Store menu -->
            <nav v-if="groups.length > 1" class="mx-auto mb-6 flex flex-wrap justify-center gap-2" :aria-label="__('message.store_product_groups')">
                <RouterLink v-for="g in groups" :key="g.id" :to="`/store/${g.id}`"
                            class="rounded-full border border-solid px-[18px] py-2.5 text-[14px] font-semibold no-underline transition-colors"
                            :class="g.id === selectedGroupId ? 'border-ink-1 bg-ink-1 text-white' : 'border-rule bg-surface text-ink-1 hover:border-portal-header hover:text-portal-header'"
                            :aria-current="g.id === selectedGroupId ? 'page' : undefined">{{ g.name }}</RouterLink>
            </nav>

            <!-- Tagline only — the group heading is shown in the page header via setPageTitle() -->
            <p v-if="currentGroup?.tagline" class="m-0 mb-8 text-center text-ink-3">{{ currentGroup.tagline }}</p>
        </template>

        <!-- loading: a row of plan cards in grey -->
        <Skeleton v-if="loadingGroups || loadingProducts" class="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
            <div v-for="n in 4" :key="n" class="client-panel-card flex flex-col gap-3">
                <span class="skel skel-lg" style="width: 60%"></span><span class="skel" style="width: 85%"></span>
                <span class="skel skel-xl my-3" style="width: 45%"></span><span class="skel skel-box !min-h-10"></span>
                <span v-for="l in 5" :key="l" class="skel" :style="{ width: `${90 - l * 8}%` }"></span>
            </div>
        </Skeleton>
        <p v-else-if="products.length === 0" class="m-0 py-12 text-center text-ink-3">
            {{ __('message.no_products_in_group') }}
        </p>
        <PricingTable
            v-else
            :products="products"
            :currencySymbol="currencySymbol"
            :cloudSubdomain="cloudSubdomain"
            :dataCenters="dataCenters"
            :terms="terms"
            :defaultTerm="defaultTerm"
            :termSavings="termSavings"
        />
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import PricingTable from './components/PricingTable.vue'
import { ref, onMounted, onBeforeUnmount, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler } from '@/helpers/responseHandler.js'
import { setPageTitle } from '@/core/composables/useBreadcrumb.js'
import { setMetaDescription } from '@/core/composables/useSeoMeta.js'

const route  = useRoute()
const router = useRouter()

const groups          = ref([])
const selectedGroupId = ref(null)
const currentGroup    = ref(null)
const products        = ref([])
const currencySymbol  = ref('$')
const cloudSubdomain  = ref('')
const dataCenters     = ref([])
const loadingGroups   = ref(true)
const loadingProducts = ref(false)
const terms           = ref([])
const defaultTerm     = ref(null)
const termSavings     = ref({})

async function loadGroups() {
    try {
        const res = await http.get(`/store/groups`)
        groups.value = res.data?.data ?? []

        if (groups.value.length === 0) {
            // This route owns document.title (clientRouter.js's afterEach
            // skips it entirely); selectGroup() is what normally sets it, so
            // with no groups to select we must set a fallback here or the
            // previous page's title stays in the tab.
            setPageTitle(__('message.store'))
            document.title = __('message.store')
            return
        }

        const paramId = route.params.groupId ? parseInt(route.params.groupId) : null
        const target  = paramId && groups.value.find(g => g.id === paramId)
            ? paramId
            : groups.value[0].id

        await selectGroup(target)
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        loadingGroups.value = false
    }
}

async function selectGroup(groupId) {
    selectedGroupId.value = groupId
    loadingProducts.value = true
    const replaced = () => selectedGroupId.value !== groupId // another group was picked while this one loaded

    try {
        const res  = await http.get(`/store/${groupId}/products`)
        if (replaced()) return
        const data = res.data?.data ?? {}

        currentGroup.value    = data.group ?? null
        products.value        = data.products ?? []
        currencySymbol.value  = data.currency_symbol ?? '$'
        cloudSubdomain.value  = data.cloud_subdomain ?? ''
        dataCenters.value     = data.data_centers ?? []
        terms.value           = data.terms ?? []
        defaultTerm.value     = data.default_term ?? null
        termSavings.value     = data.term_savings ?? {}

        // heading = headline, falling back to name (resolved server-side).
        setPageTitle(data.group?.heading)

        const groupTitle = data.group?.meta_title || data.group?.name
        // No " | Company" suffix — this group has its own real SEO title
        // (admin-editable, same one server-rendered in <title> before Vue
        // mounted). Appending a suffix client-side would make the
        // JS-rendered DOM title diverge from the indexed one.
        if (groupTitle) document.title = groupTitle
        setMetaDescription(data.group?.meta_description || data.group?.tagline || data.group?.headline)

        if (route.params.groupId !== String(groupId)) {
            router.replace({ path: `/store/${groupId}` })
        }
    } catch (e) {
        if (!replaced()) errorHandler(e, 'client-page')
    } finally {
        if (!replaced()) loadingProducts.value = false
    }
}

watch(() => route.params.groupId, (id) => {
    if (id && parseInt(id) !== selectedGroupId.value) {
        selectGroup(parseInt(id))
    }
})

onMounted(loadGroups)
onBeforeUnmount(() => setPageTitle(null))
</script>
