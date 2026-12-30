<template>
    <div>
        <!-- One billing term for the whole page (every card follows it), only when there's a choice -->
        <div v-if="terms.length > 1" class="mx-auto mb-8 flex w-fit max-w-full flex-wrap justify-center gap-1 rounded-full border border-solid border-rule-soft bg-surface p-1"
             role="group" :aria-label="__('message.store_billing_term')">
            <button v-for="t in terms" :key="t" type="button"
                    class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-full border-0 px-4 py-1.5 text-sm font-semibold transition-colors"
                    :class="t === term ? 'bg-portal-header text-portal-btn-fg' : 'bg-transparent text-ink-2 hover:bg-hover hover:text-ink-1'"
                    :aria-pressed="t === term" @click="setTerm(t)">
                {{ t }}
                <!-- How much cheaper a month than the shortest term, worked out by the server from real prices -->
                <span v-if="termSavings[t]" class="rounded-full bg-state-ok-bg px-1.5 py-px text-[12px] font-bold text-state-ok-ink">
                    {{ __(termSavings[t].up_to ? 'message.store_save_up_to' : 'message.store_save', { pct: termSavings[t].pct }) }}
                </span>
            </button>
        </div>

        <!-- Carousel: 3 cards in view (2 on tablets), arrows slide to the rest; swipe on touch. Phones show
             one card and the edge of the next, which says "swipe" without an arrow over the card.
             One sliding grid with 5 rows, so names, prices and buttons line up across the cards. -->
        <div class="relative mx-auto max-w-[1140px]">
            <button v-show="canPrev" type="button" :class="[arrow, 'start-0 xl:-start-[22px]']" :aria-label="__('message.previous')" @click="slide(-1)">
                <mat-icon icon="fas fa-chevron-left icon-flip" />
            </button>
            <div ref="track" class="grid snap-x snap-mandatory grid-flow-col grid-rows-[repeat(5,auto)] gap-x-5 overflow-x-auto overscroll-x-contain scroll-px-1 px-1 pt-2 pb-4
                                    auto-cols-[88%] sm:auto-cols-[calc((100%-1.25rem)/2)] lg:auto-cols-[calc((100%-2.5rem)/3)]
                                    [scrollbar-width:none] motion-safe:scroll-smooth [&::-webkit-scrollbar]:hidden"
                 :class="{ 'justify-center': products.length < 3 }" @scroll.passive="updateNav">
                <PlanCard v-for="product in products" :key="product.id"
                          :product="product"
                          :term="terms.length > 1 ? term : null"
                          :currencySymbol="currencySymbol"
                          :cloudSubdomain="cloudSubdomain"
                          :dataCenters="dataCenters" />
            </div>
            <button v-show="canNext" type="button" :class="[arrow, 'end-0 xl:-end-[22px]']" :aria-label="__('message.next')" @click="slide(1)">
                <mat-icon icon="fas fa-chevron-right icon-flip" />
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

const arrow = 'absolute top-[220px] z-[2] grid max-sm:hidden size-11 cursor-pointer place-items-center rounded-full border border-solid border-rule-soft bg-surface text-ink-1 shadow-md transition-colors hover:bg-portal-header hover:text-portal-btn-fg'

// The chosen term lives in ?term=, so a reload or a shared link shows the same prices
const route  = useRoute()
const router = useRouter()
const term = computed(() => (props.terms.includes(route.query.term) ? route.query.term : props.defaultTerm))
function setTerm(t) {
    router.replace({ query: { ...route.query, term: t === props.defaultTerm ? undefined : t } })
}

// Arrows: show only when there is more to slide to; each click moves one card.
// Right-to-left pages scroll the other way (scrollLeft runs negative), hence abs() and the flip.
const track   = ref(null)
const canPrev = ref(false)
const canNext = ref(false)
const isRtl = () => getComputedStyle(track.value).direction === 'rtl'
function updateNav() {
    const el = track.value
    if (!el) return
    const pos = Math.abs(el.scrollLeft)
    canPrev.value = pos > 4
    canNext.value = pos + el.clientWidth < el.scrollWidth - 4
}
function slide(dir) {
    const el = track.value
    const card = el?.firstElementChild
    if (!card) return
    const gap = Number.parseFloat(getComputedStyle(el).columnGap) || 0
    el.scrollBy({ left: (isRtl() ? -dir : dir) * (card.offsetWidth + gap) }) // smooth via CSS, off under reduced motion
}
watch(() => props.products, () => nextTick(() => { track.value?.scrollTo({ left: 0 }); updateNav() }))
onMounted(() => { updateNav(); addEventListener('resize', updateNav) })
onBeforeUnmount(() => removeEventListener('resize', updateNav))
</script>
