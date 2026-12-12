<template>
    <div>
        <!-- One billing term for the whole page (every card follows it), only when there's a choice -->
        <div v-if="terms.length > 1" class="store-terms" role="group" :aria-label="__('message.store_billing_term')">
            <button v-for="t in terms" :key="t" type="button" class="store-term"
                    :class="{ active: t === term }" :aria-pressed="t === term" @click="setTerm(t)">
                {{ t }}
                <!-- How much cheaper a month than the shortest term, worked out by the server from real prices -->
                <span v-if="termSavings[t]" class="store-term-save">
                    {{ __(termSavings[t].up_to ? 'message.store_save_up_to' : 'message.store_save', { pct: termSavings[t].pct }) }}
                </span>
            </button>
        </div>

        <!-- Carousel: 3 cards in view (2 on tablets, 1 on phones), arrows slide to the rest; swipe on touch.
             One sliding grid row, so names, prices and buttons line up across the cards. -->
        <div class="store-carousel">
            <button v-show="canPrev" type="button" class="store-nav store-nav-prev" :aria-label="__('message.previous')" @click="slide(-1)">
                <i class="fas fa-chevron-left" aria-hidden="true"></i>
            </button>
            <div ref="track" class="store-grid" :class="{ 'is-few': products.length < 3 }" @scroll.passive="updateNav">
                <PlanCard v-for="product in products" :key="product.id"
                          :product="product"
                          :term="terms.length > 1 ? term : null"
                          :currencySymbol="currencySymbol"
                          :cloudSubdomain="cloudSubdomain"
                          :dataCenters="dataCenters" />
            </div>
            <button v-show="canNext" type="button" class="store-nav store-nav-next" :aria-label="__('message.next')" @click="slide(1)">
                <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PlanCard from './PlanCard.vue'

const props = defineProps({
    products:       { type: Array,  required: true },
    terms:          { type: Array,  default: () => [] }, // ["1 Month", "1 Year"], from the server
    defaultTerm:    { type: String, default: null },
    termSavings:    { type: Object, default: () => ({}) }, // { "1 Year": { pct: 17, up_to: true } }
    currencySymbol: { type: String, default: '$' },
    cloudSubdomain: { type: String, default: '' },
    dataCenters:    { type: Array,  default: () => [] },
})

// The chosen term lives in ?term=, so a reload or a shared link shows the same prices
const route  = useRoute()
const router = useRouter()
const term = computed(() => (props.terms.includes(route.query.term) ? route.query.term : props.defaultTerm))
function setTerm(t) {
    router.replace({ query: { ...route.query, term: t === props.defaultTerm ? undefined : t } })
}

// Arrows: show only when there is more to slide to; each click moves one card
const track   = ref(null)
const canPrev = ref(false)
const canNext = ref(false)
function updateNav() {
    const el = track.value
    if (!el) return
    canPrev.value = el.scrollLeft > 4
    canNext.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 4
}
function slide(dir) {
    const el = track.value
    const card = el?.firstElementChild
    if (!card) return
    const gap = parseFloat(getComputedStyle(el).columnGap) || 0
    el.scrollBy({ left: dir * (card.offsetWidth + gap) }) // smooth via CSS, off under reduced motion
}
watch(() => props.products, () => nextTick(() => { track.value?.scrollTo({ left: 0 }); updateNav() }))
onMounted(() => { updateNav(); addEventListener('resize', updateNav) })
onBeforeUnmount(() => removeEventListener('resize', updateNav))
</script>
