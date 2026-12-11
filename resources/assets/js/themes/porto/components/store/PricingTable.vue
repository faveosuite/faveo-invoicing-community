<template>
    <div>
        <!-- Monthly / Yearly toggle (only when switcher is enabled) -->
        <div v-if="switcher" class="d-flex justify-content-center align-items-center mb-5">
            <!-- Both words are clickable; the switch itself reads "Yearly billing, on/off" -->
            <button type="button" class="btn btn-link p-0 text-3 text-decoration-none p-relative top-1"
                    :class="isYearly ? 'text-color-grey' : 'text-color-dark fw-semibold'" aria-hidden="true" tabindex="-1"
                    @click="isYearly = false">{{ __('message.monthly') }}</button>
            <div class="px-2">
                <div class="form-check form-switch form-switch-md mb-0">
                    <input :id="switchId" type="checkbox" class="form-check-input" role="switch" v-model="isYearly" />
                </div>
            </div>
            <label :for="switchId" class="text-3 p-relative top-1 mb-0 cur-pointer"
                   :class="isYearly ? 'text-color-dark fw-semibold' : 'text-color-grey'">
                {{ __('message.yearly') }}<span class="visually-hidden"> ({{ __('message.billing_cycle') }})</span>
            </label>
        </div>

        <!-- Cards carousel with rounded navigation -->
        <div
            class="pricing-carousel owl-carousel owl-theme stage-margin rounded-nav"
            :data-plugin-options="carouselOptions"
        >
            <div v-for="product in products" :key="product.id" class="py-2">
                <PlanCard
                    :product="product"
                    :currencySymbol="currencySymbol"
                    :cloudSubdomain="cloudSubdomain"
                    :dataCenters="dataCenters"
                    :billingCycle="switcher ? billingCycle : null"
                />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch, useId } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PlanCard from './PlanCard.vue'
import { useCarousel } from '../../composables/useCarousel.js'

const props = defineProps({
    products:       { type: Array,   required: true },
    currencySymbol: { type: String,  default: '$' },
    cloudSubdomain: { type: String,  default: '' },
    dataCenters:    { type: Array,   default: () => [] },
    switcher:       { type: Boolean, default: false },
    defaultCycle:   { type: String,  default: 'yearly' },
})

useCarousel('.pricing-carousel')

const switchId = `cycle-${useId()}`
// The chosen cycle lives in ?cycle=, so a reload or shared link shows the same prices
const route  = useRoute()
const router = useRouter()
const isYearly = ref(route.query.cycle ? route.query.cycle === 'yearly' : props.defaultCycle === 'yearly')
watch(isYearly, (yearly) => {
    const cycle = yearly ? 'yearly' : 'monthly'
    router.replace({ query: { ...route.query, cycle: cycle === props.defaultCycle ? undefined : cycle } })
})
const billingCycle = computed(() => isYearly.value ? 'yearly' : 'monthly')


// Card width = stage width / items at the current breakpoint (see useCarousel's
// _layout()) — clamping items to the product count made each card stretch to
// fill the row when there were fewer than 3 products. Keeping items fixed
// keeps card width consistent regardless of how many products there are.
const carouselOptions = computed(() => JSON.stringify({
    responsive: {
        0:   { items: 1 },
        600: { items: 2 },
        992: { items: 3 },
    },
    margin: 20,
    loop:   false,
    nav:    true,
    dots:   false,
}))
</script>

<style scoped>
/* Owl centers .owl-nav on the whole carousel (top: 50%), i.e. on the
   tallest card — since product.description is admin-controlled and varies
   a lot in length, that drags the arrows way down on any long description.
   Pin them to the Order button row instead, which sits at roughly the same
   height on every card. */
/* ponytail: eyeballed offset, not measured against a live render — nudge
   this if it doesn't land on the button row. */
.pricing-carousel :deep(.owl-nav) {
    top: 300px;
    transform: none;
}

/* Fewer products than fit at this breakpoint — center them instead of
   leaving them stuck at the left edge with empty space on the right. */
.pricing-carousel.owl-underfilled :deep(.owl-stage-outer) {
    display: flex;
    justify-content: center;
}
</style>
