<template>
  <PlaceOrderPage :guest="guest" />
</template>

<script setup>
// Pay page opened from a signed guest payment link (/pay/invoice/:id?link=…&expires=…&signature=…)
// that staff sent from the helpdesk. No login: the link itself authorises paying this one invoice.
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import PlaceOrderPage from '@/pages/client/checkout/PlaceOrderPage.vue'

const route = useRoute()

const guest = computed(() => ({
  invoiceId: route.params.id,
  params: {
    link: route.query.link ?? '',
    expires: route.query.expires ?? '',
    signature: route.query.signature ?? '',
  },
}))
</script>
