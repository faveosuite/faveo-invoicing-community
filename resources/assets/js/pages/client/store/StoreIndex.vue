<template>
    <div>
        <!-- Loading: a row of grey product cards -->
        <Skeleton v-if="loadingGroups" class="row g-4 justify-content-center">
            <div v-for="n in 3" :key="n" class="col-md-6 col-lg-4">
                <div class="skel-card p-4 d-flex flex-column gap-3"><span class="skel skel-lg" style="width: 55%"></span><span class="skel skel-xl" style="width: 40%"></span><span v-for="w in ['80%', '65%', '75%', '60%', '70%']" :key="w" class="skel" :style="{ width: w }"></span><span class="skel skel-xl mt-2"></span></div>
            </div>
        </Skeleton>

        <template v-else>
            <!-- Every product group, to switch here instead of only from the Store menu -->
            <nav v-if="groups.length > 1" class="store-groups" :aria-label="__('message.store_product_groups')">
                <RouterLink v-for="g in groups" :key="g.id" :to="`/store/${g.id}`" class="store-group"
                            :class="{ active: g.id === selectedGroupId }" :aria-current="g.id === selectedGroupId ? 'page' : undefined">{{ g.name }}</RouterLink>
            </nav>

            <!-- Tagline only — the group heading is shown in the page header via setPageTitle() -->
            <div v-if="currentGroup?.tagline" class="text-center mb-5">
                <p class="text-muted">{{ currentGroup.tagline }}</p>
            </div>

            <!-- Products -->
            <!-- Loading: a row of grey product cards -->
            <Skeleton v-if="loadingProducts" class="row g-4 justify-content-center">
                <div v-for="n in 3" :key="n" class="col-md-6 col-lg-4">
                    <div class="skel-card p-4 d-flex flex-column gap-3"><span class="skel skel-lg" style="width: 55%"></span><span class="skel skel-xl" style="width: 40%"></span><span v-for="w in ['80%', '65%', '75%', '60%', '70%']" :key="w" class="skel" :style="{ width: w }"></span><span class="skel skel-xl mt-2"></span></div>
                </div>
            </Skeleton>
            <div v-else-if="products.length === 0" class="text-center text-muted py-5">
                {{ __('message.no_products_in_group') }}
            </div>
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
        </template>
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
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

    try {
        const res  = await http.get(`/store/${groupId}/products`)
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
        errorHandler(e, 'client-page')
    } finally {
        loadingProducts.value = false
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
