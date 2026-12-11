<template>
  <div ref="headerRef" class="header-body border-0 border-bottom-light" :class="{ 'navbar-scrolled': isScrolled }">
    <div class="header-container container-fluid p-0 client-navbar">
      <!-- Top strip (desktop): contact on the left; social, then the trial/demo buttons on the right.
           Hidden once the header turns sticky, so only the main row follows the page. -->
      <div v-if="phone || companyEmail || socialMedia.length || cloudEnabled || demoEnabled" v-show="!isScrolled" class="navbar-topbar">
        <div class="container navbar-topbar-inner">
          <div class="navbar-info-bar">
            <a v-if="phone" class="navbar-contact" :href="`tel:+${phoneCode}${phone}`">
              <i class="fas fa-phone" aria-hidden="true"></i><span>+{{ phoneCode }} {{ phone }}</span>
            </a>
            <span v-if="phone && companyEmail" class="navbar-divider" aria-hidden="true"></span>
            <a v-if="companyEmail" class="navbar-contact" :href="`mailto:${companyEmail}`">
              <i class="fas fa-envelope" aria-hidden="true"></i><span class="text-truncate">{{ companyEmail }}</span>
            </a>
          </div>
          <div class="navbar-topbar-end">
            <div v-if="socialMedia.length" class="navbar-social">
              <ul class="navbar-social-list">
                <li v-for="media in socialMedia" :key="media.name"
                    :class="media.class || `social-icons-${(media.name || '').toLowerCase()}`">
                  <a :href="media.link" target="_blank" rel="noopener"
                     :title="media.name" :aria-label="media.name">
                    <i :class="`${resolveSocialFaClass(media)} text-2`" aria-hidden="true"></i>
                  </a>
                </li>
              </ul>
            </div>
            <span v-if="socialMedia.length && (cloudEnabled || demoEnabled)" class="navbar-divider navbar-social-divider" aria-hidden="true"></span>
            <div v-if="cloudEnabled || demoEnabled" class="navbar-cta-group">
              <button v-if="cloudEnabled" type="button"
                 class="btn btn-dark btn-sm navbar-cta-btn"
                 @click="showCloudTrialModal = true">
                {{ __('message.start_free_trial') }}
              </button>
              <button v-if="demoEnabled" type="button"
                 class="btn btn-primary btn-sm navbar-cta-btn"
                 @click="showDemoModal = true">
                {{ __('message.request_for_demo') }}
              </button>
            </div>
            </div>
        </div>
      </div>

      <!-- Main row: logo, menu, then cart / language / account -->
      <div class="container navbar-main">
        <RouterLink id="main-logo" :to="isAuthenticated ? '/client-dashboard' : '/'"
                  class="navbar-logo-wrapper d-flex align-items-center justify-content-center text-decoration-none">
          <img v-if="logoUrl" :src="logoUrl" :alt="appCompany || __('message.logo')" class="img-fluid navbar-logo-img"
               width="180" height="50" fetchpriority="high">
          <span v-else class="brand-text fw-bold text-dark" translate="no">{{ appCompany }}</span>
        </RouterLink>

      <nav id="client-primary-navigation" ref="navigationRef" class="client-primary-nav"
           :class="{ 'is-expanded': isMobileMenuOpen }" :aria-label="__('message.primary_navigation')">
        <ul class="client-nav-list">
          <li class="client-nav-entry" :class="{ 'is-current': isStoreRoute }" @focusout="onEntryFocusOut">
            <!-- An item with a dropdown only opens it (never navigates). /store just opens the first group, so the groups are the whole menu -->
            <template v-if="productGroups.length">
              <button type="button" class="client-nav-link client-nav-toggle"
                      :aria-expanded="openDropdownKey === 'store'" aria-controls="client-store-menu"
                      @click="toggleDropdown('store')">
                {{ __('message.store') }}<i class="fas fa-chevron-down client-nav-toggle-caret" aria-hidden="true"></i>
              </button>
              <ul v-show="openDropdownKey === 'store'" id="client-store-menu" class="client-submenu">
                <li v-for="group in productGroups" :key="group.id">
                  <RouterLink :to="'/store/' + group.id" class="client-nav-link" @click="closeNavigation">{{ group.name }}</RouterLink>
                </li>
              </ul>
            </template>
            <RouterLink v-else to="/store" class="client-nav-link" @click="closeNavigation">{{ __('message.store') }}</RouterLink>
          </li>

          <li v-for="page in topLevelPages" :key="page.id" class="client-nav-entry" @focusout="onEntryFocusOut"
              :class="{ 'is-current': childPages(page.id).some(isCurrentPage) }">
            <template v-if="childPages(page.id).length">
              <button type="button" class="client-nav-link client-nav-toggle"
                      :aria-expanded="openDropdownKey === page.id" :aria-controls="`client-page-menu-${page.id}`"
                      @click="toggleDropdown(page.id)">
                {{ ucfirst(page.name) }}<i class="fas fa-chevron-down client-nav-toggle-caret" aria-hidden="true"></i>
              </button>
              <ul v-show="openDropdownKey === page.id" :id="`client-page-menu-${page.id}`" class="client-submenu">
                <li>
                  <component :is="pageTag(page)" v-bind="pageHref(page)" class="client-nav-link" @click="closeNavigation">
                    {{ ucfirst(page.name) }}
                  </component>
                </li>
                <li v-for="child in childPages(page.id)" :key="child.id">
                  <component :is="pageTag(child)" v-bind="pageHref(child)" class="client-nav-link" @click="closeNavigation">
                    {{ ucfirst(child.name) }}
                  </component>
                </li>
              </ul>
            </template>
            <component v-else :is="pageTag(page)" v-bind="pageHref(page)" class="client-nav-link" @click="closeNavigation">
              {{ ucfirst(page.name) }}
            </component>
          </li>

          <li v-if="!isAuthenticated" class="mobile-nav-register">
            <RouterLink to="/register" class="client-nav-link" @click="closeNavigation">{{ __('message.create_account') }}</RouterLink>
          </li>

          <li v-if="cloudEnabled || demoEnabled" class="mobile-nav-cta-wrapper">
            <div class="d-flex flex-column flex-sm-row gap-2">
              <button v-if="cloudEnabled" type="button"
                 class="btn btn-dark text-white w-100 py-2 px-3 text-2 fw-semibold d-flex align-items-center justify-content-center text-center text-decoration-none"
                 @click="openMobileOffer('trial')">
                {{ __('message.start_free_trial') }}
              </button>
              <button v-if="demoEnabled" type="button"
                 class="btn btn-primary text-white w-100 py-2 px-3 text-2 fw-semibold d-flex align-items-center justify-content-center text-center text-decoration-none"
                 @click="openMobileOffer('demo')">
                {{ __('message.request_for_demo') }}
              </button>
            </div>
          </li>

          <li v-if="phone || companyEmail || socialMedia.length" class="mobile-nav-contact">
            <div class="py-2">
              <div v-if="phone" class="mb-2">
                <a class="text-color-default text-2 text-decoration-none d-flex align-items-center gap-2"
                   :href="`tel:+${phoneCode}${phone}`">
                  <i class="fas fa-phone text-3 text-primary" aria-hidden="true"></i>
                  <span>+{{ phoneCode }} {{ phone }}</span>
                </a>
              </div>
              <div v-if="companyEmail" class="mb-2">
                <a class="text-color-default text-2 text-decoration-none d-flex align-items-center gap-2"
                   :href="`mailto:${companyEmail}`">
                  <i class="fas fa-envelope text-3 text-primary" aria-hidden="true"></i>
                  <span class="text-break">{{ companyEmail }}</span>
                </a>
              </div>
              <div v-if="socialMedia.length" class="mt-2 pt-1">
                <ul class="header-social-icons social-icons p-0 m-0 d-flex flex-row align-items-center">
                  <li v-for="media in socialMedia" :key="media.name"
                      :class="media.class || `social-icons-${(media.name || '').toLowerCase()}`">
                    <a :href="media.link" target="_blank" rel="noopener"
                       :title="media.name" :aria-label="media.name">
                      <i :class="`${resolveSocialFaClass(media)} text-2`" aria-hidden="true"></i>
                    </a>
                  </li>
                </ul>
              </div>
            </div>
          </li>
        </ul>
      </nav>

      <div class="header-nav-actions">
        <div class="navbar-utilities">
          <div
              class="header-nav-features header-nav-features-no-border m-0 p-0">
            <div class="header-nav-feature header-nav-features-cart d-inline-flex m-0 p-0 dropdown">
              <button type="button"
                 class="header-nav-features-toggle text-decoration-none d-flex align-items-center navbar-feature-toggle"
                 data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-display="static"
                 aria-expanded="false" aria-controls="headerTopCartDropdown"
                 :aria-label="cartLabel">
                <span class="cart-toggle-content d-inline-flex align-items-center">
                  <span class="cart-label d-none d-xl-inline me-1">{{ __('message.cart') }}</span>
                  <span class="cart-icon-wrapper position-relative d-inline-flex align-items-center justify-content-center">
                    <i class="fas fa-shopping-cart cart-icon-main" aria-hidden="true"></i>
                    <span v-if="badgeCount > 0" class="cart-qty-badge" aria-hidden="true">{{ badgeCount }}</span>
                  </span>
                </span>
              </button>
              <span class="visually-hidden" aria-live="polite">{{ cartAnnouncement }}</span>

              <div class="header-nav-features-dropdown dropdown-menu"
                   id="headerTopCartDropdown">
                <!-- Empty cart -->
                <div v-if="!cartItems.length" class="cart-dropdown-empty text-center">
                  <i class="fas fa-shopping-cart cart-dropdown-empty-icon" aria-hidden="true"></i>
                  <span class="d-block">{{ __('message.no_item_cart') }}</span>
                </div>

                <!-- Cart has items -->
                <div v-else>
                  <ol class="mini-products-list">
                    <li v-for="item in cartItems" :key="item.id" class="item">
                      <span class="product-image">
                        <img v-if="item.image" :src="item.image" alt="" width="70" height="70">
                      </span>
                      <div class="product-details">
                        <p class="product-name">
                          <RouterLink to="/cart" @click="closeUtilityDropdowns">{{ item.name }}</RouterLink><br>
                          <span class="amount"><strong>{{ item.currency_symbol }}{{ item.unit_price }}</strong></span>
                        </p>
                        <button type="button" class="btn-remove border-0 p-0" :title="__('message.remove')"
                           :aria-label="`${__('message.remove')} ${item.name}`"
                           @click="removeCartItem(item.id)">
                          <i class="fas fa-times" aria-hidden="true"></i>
                        </button>
                      </div>
                    </li>
                  </ol>
                  <div class="totals">
                    <span class="label">{{ __('message.total') }}:</span>
                    <span class="price-total">
                      <span class="price">{{ cartStore.currencySymbol }}{{ cartStore.total }}</span>
                    </span>
                  </div>
                  <div class="actions">
                    <RouterLink class="btn btn-outline-dark" to="/cart" @click="closeUtilityDropdowns">
                      {{ __('message.view_cart') }}
                    </RouterLink>
                    <button type="button" class="btn btn-primary" @click="handleCheckout">
                      {{ __('message.checkout') }}
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div v-if="languages.length"
              class="header-nav-features header-nav-features-no-border m-0 p-0">
            <div class="header-nav-feature header-nav-features-cart d-inline-flex m-0 p-0 dropdown">
              <button type="button" class="header-nav-features-toggle text-decoration-none d-flex align-items-center navbar-feature-toggle nav-lang-btn"
                 data-bs-toggle="dropdown" data-bs-display="static"
                 aria-expanded="false" aria-controls="language-dropdown" :aria-label="__('message.change_language_current', { locale: currentLocale })">
                <span :class="`fi fi-${flagCodeFor(currentLocale)}`" aria-hidden="true"></span>
                <span class="nav-lang-code">{{ currentLocale.toUpperCase() }}</span>
                <i class="fas fa-chevron-down nav-account-caret" aria-hidden="true"></i>
              </button>
              <div class="header-nav-features-dropdown dropdown-menu lang-dropdown" id="language-dropdown">
                <ul class="list-unstyled m-0">
                  <li v-for="lang in languages" :key="lang.locale">
                    <button type="button" class="lang-item d-flex align-items-center gap-2"
                        :class="{ active: lang.locale.toLowerCase() === currentLocale }"
                        :aria-current="lang.locale.toLowerCase() === currentLocale ? 'true' : undefined"
                        @click="selectLang(lang)">
                      <span :class="`fi fi-${flagCodeFor(lang.locale)}`" aria-hidden="true"></span>
                      <span class="flex-grow-1 text-truncate">{{ lang.name }}<template v-if="lang.translation"> (<span translate="no" :lang="lang.locale">{{ lang.translation }}</span>)</template></span>
                    </button>
                  </li>
                </ul>
              </div>
            </div>
          </div>

          <span class="navbar-divider navbar-account-divider" aria-hidden="true"></span>

          <div v-if="isAuthenticated" class="header-nav-features header-nav-features-no-border m-0 p-0">
            <div class="header-nav-feature header-nav-features-cart d-inline-flex m-0 p-0 dropdown">
              <button type="button" class="header-nav-features-toggle text-decoration-none d-flex align-items-center navbar-feature-toggle nav-profile-btn"
                 data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" aria-controls="client-account-dropdown" :aria-label="__('message.my_account')">
                <span class="nav-account-icon" aria-hidden="true">
                  <img v-if="authStore.user?.profile_pic" :src="authStore.user.profile_pic" alt="" width="32" height="32">
                  <i v-else class="fas fa-user"></i>
                </span>
                <span v-if="authStore.user?.first_name" class="nav-profile-name d-none d-sm-inline" :title="authStore.user.first_name">{{ authStore.user.first_name }}</span>
                <i class="fas fa-chevron-down nav-account-caret" aria-hidden="true"></i>
              </button>
              <div id="client-account-dropdown" class="header-nav-features-dropdown dropdown-menu nav-account-menu">
                <div class="nav-account-who">
                  <span class="nav-account-icon nav-account-icon-lg" aria-hidden="true">
                    <img v-if="authStore.user?.profile_pic" :src="authStore.user.profile_pic" alt="" width="44" height="44">
                    <i v-else class="fas fa-user"></i>
                  </span>
                  <span class="nav-account-who-text">
                    <strong v-if="fullName" class="d-block text-truncate">{{ fullName }}</strong>
                    <span v-if="authStore.user?.email" class="d-block text-truncate">{{ authStore.user?.email }}</span>
                  </span>
                </div>
                <RouterLink v-for="link in menuLinks" :key="link.to" :to="link.to" class="dropdown-item"
                            :class="{ 'is-current': activeAccountPath === link.to }"
                            :aria-current="activeAccountPath === link.to ? (route.path === link.to ? 'page' : 'location') : undefined"
                            @click="closeUtilityDropdowns">
                  <i :class="link.icon" class="fa-fw" aria-hidden="true"></i>{{ __(link.label) }}
                </RouterLink>
                <div class="nav-account-sep"></div>
                <a v-if="isAdmin" :href="adminDashboardUrl" class="dropdown-item">
                  <i class="fas fa-user-shield fa-fw" aria-hidden="true"></i>{{ __('message.admin_dashboard') }}
                </a>
                <LogoutForm>
                  <button type="submit" class="dropdown-item nav-logout">
                    <i class="fas fa-right-from-bracket fa-fw" aria-hidden="true"></i>{{ __('message.logout') }}
                  </button>
                </LogoutForm>
              </div>
            </div>
          </div>

          <RouterLink v-else :to="loginLink" class="btn btn-primary nav-login-btn"
                      :aria-label="__('message.log_in')">
            <i class="fas fa-right-to-bracket" aria-hidden="true"></i>
            <span class="d-none d-lg-inline">{{ __('message.log_in') }}</span>
          </RouterLink>

          <button ref="mobileToggleRef" type="button" class="navbar-feature-toggle mobile-nav-toggle"
                  aria-controls="client-primary-navigation" :aria-expanded="isMobileMenuOpen"
                  :aria-label="__('message.toggle_navigation')" @click="toggleMobileMenu">
            <i :class="isMobileMenuOpen ? 'fas fa-times' : 'fas fa-bars'" aria-hidden="true"></i>
          </button>
        </div>
      </div>
      </div>
    </div>
  </div>

  <!-- Cloud trial modal -->
  <CloudTrialModal
    :show="showCloudTrialModal"
    @close="showCloudTrialModal = false"
  />

  <!-- Book a demo modal -->
  <BookDemoModal
    :show="showDemoModal"
    @close="showDemoModal = false"
  />
</template>

<script setup>
import {computed, nextTick, onMounted, onUnmounted, ref, watch} from 'vue'
import {useCartStore} from '@/core/stores/cart'
import {useAlertStore} from '@/core/stores/alert'
import {isStickyActive} from '../../composables/useStickyHeader.js'
import { useLanguages } from '../../composables/useLanguages.js'
import CloudTrialModal, { PENDING_TRIAL_KEY } from '../store/CloudTrialModal.vue'
import BookDemoModal from '../store/BookDemoModal.vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { useAuthStore } from '@/core/stores/auth'
import LogoutForm from './LogoutForm.vue'
import { ACCOUNT_LINKS } from '../../accountLinks.js'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

const router     = useRouter()
const route      = useRoute()
const cartStore  = useCartStore()
const alertStore = useAlertStore()
const isScrolled = isStickyActive

const showCloudTrialModal = ref(false)
const showDemoModal       = ref(false)
const headerRef = ref(null)
const navigationRef = ref(null)
const mobileToggleRef = ref(null)
const isMobileMenuOpen = ref(false)
const openDropdownKey = ref(null)
const desktopQuery = window.matchMedia('(min-width: 992px)')

function closeUtilityDropdowns() {
  for (const toggle of headerRef.value?.querySelectorAll('[data-bs-toggle="dropdown"].show') ?? []) {
    globalThis.bootstrap?.Dropdown?.getInstance(toggle)?.hide()
  }
}

function closeNavigation() {
  openDropdownKey.value = null
  isMobileMenuOpen.value = false
}

async function toggleMobileMenu() {
  if (isMobileMenuOpen.value) {
    closeNavigation()
    return
  }

  closeUtilityDropdowns()
  isMobileMenuOpen.value = true
  await nextTick()
  if (isMobileMenuOpen.value) navigationRef.value?.querySelector('a, button')?.focus({ preventScroll: true })
}

function toggleDropdown(key) {
  closeUtilityDropdowns()
  openDropdownKey.value = openDropdownKey.value === key ? null : key
}

function onDocumentClick(event) {
  if (mobileToggleRef.value?.contains(event.target)) return
  if (!navigationRef.value?.contains(event.target)) closeNavigation()
  else if (!event.target.closest('.client-nav-entry')) openDropdownKey.value = null
}

function onEscape(event) {
  if (event.key !== 'Escape' || event.defaultPrevented || !headerRef.value?.contains(event.target)) return

  if (openDropdownKey.value !== null) {
    const toggle = navigationRef.value?.querySelector('.client-nav-toggle[aria-expanded="true"]')
    openDropdownKey.value = null
    toggle?.focus({ preventScroll: true })
  } else if (isMobileMenuOpen.value) {
    closeNavigation()
    mobileToggleRef.value?.focus({ preventScroll: true })
  } else {
    return
  }
  event.preventDefault()
}

function openMobileOffer(offer) {
  closeNavigation()
  if (offer === 'trial') showCloudTrialModal.value = true
  else showDemoModal.value = true
}

const stopCloseOnRoute = router.afterEach((_to, _from, failure) => {
  if (failure) return
  closeNavigation()
  closeUtilityDropdowns()
})

function handleCheckout() {
  closeUtilityDropdowns()
  if (!isAuthenticated.value) {
    // Back to the cart after login (it handles the domain prompt before checkout).
    router.push({ path: '/login', query: { redirect: '/cart' } }).then(() => {
      alertStore.setAlert({
        message: __('message.please_login_to_checkout'),
        type: 'warning',
        component_name: 'client-page',
      })
    })
    return
  }
  router.push('/checkout')
}

function removeCartItem(id) {
  cartStore.removeItem(id)
}

const el        = document.getElementById('app-client')
const authStore = useAuthStore()

const isAuthenticated = computed(() => authStore.isAuthenticated)
const isAdmin         = computed(() => authStore.isAdmin)
const logoUrl         = computed(() => el?.dataset?.appLogo ?? '')
const appCompany      = computed(() => el?.dataset?.company ?? '')
const baseUrl           = useBaseUrl()
const adminDashboardUrl = computed(() => `${baseUrl}/admin/dashboard`)
const AUTH_PAGES = ['/', '/login', '/register', '/password', '/verify', '/2fa']
const loginLink = computed(() => (AUTH_PAGES.some(p => p === '/' ? route.path === '/' : route.path.startsWith(p))
    ? '/login' : { path: '/login', query: { redirect: route.fullPath } }))
const fullName = computed(() => [authStore.user?.first_name, authStore.user?.last_name].filter(Boolean).join(' ') || authStore.user?.user_name || '')

const isStoreRoute = computed(() => route.path === '/store' || route.path.startsWith('/store/'))
// The profile menu is short: the pages people come back for, plus one "Account settings"
// entry for the three profile pages (the account sidebar lists those separately).
const menuLinks = [
  ...ACCOUNT_LINKS,
  { to: '/my-profile', icon: 'fas fa-gear', label: 'message.account_settings' },
]
const activeAccountPath = computed(() => {
  if (route.path.startsWith('/my-order/')) return '/my-orders'
  if (route.path.startsWith('/my-invoice/')) return '/my-invoices'
  if (route.path.startsWith('/my-profile')) return '/my-profile'
  return route.path
})

const phone = computed(() => el?.dataset?.phone ?? '')
const phoneCode = computed(() => el?.dataset?.phoneCode ?? '')
const companyEmail = computed(() => el?.dataset?.companyEmail ?? '')
const cloudEnabled = computed(() => el?.dataset?.cloud === 'true')
const demoEnabled = computed(() => el?.dataset?.demo === 'true')
const cartCount = ref(parseInt(el?.dataset?.cartCount ?? '0', 10))

// Live store count once the cart is loaded (0 included — `||` would fall back
// to the stale page-load count after the last item is removed); until then,
// the server-rendered count attribute.
const cartItems = computed(() => Array.isArray(cartStore.items) ? cartStore.items : [])
const badgeCount = computed(() => cartStore.cart ? cartStore.itemCount : cartCount.value)
const cartLabel  = computed(() => badgeCount.value === 1
  ? __('message.cart_with_one_item')
  : __('message.cart_with_count', { count: badgeCount.value }))
// Screen readers hear the new count when items are added or removed
const cartAnnouncement = ref('')
watch(badgeCount, () => { cartAnnouncement.value = cartLabel.value })

// A desktop submenu closes once keyboard focus leaves its entry
function onEntryFocusOut(event) {
  if (!event.currentTarget.contains(event.relatedTarget)) openDropdownKey.value = null
}

const socialMedia = computed(() => {
  try {
    return JSON.parse(el?.dataset?.social ?? '[]')
  } catch {
    return []
  }
})

function resolveSocialFaClass(media) {
  if (media?.fa_class) {
    let fa = media.fa_class
    if (fa.startsWith('fa fa-')) fa = fa.replace(/^fa fa-/, 'fab fa-')
    else if (fa.startsWith('fa-')) fa = `fab ${fa}`
    if (fa === 'fab fa-twitter') {
      return 'fab fa-x-twitter'
    }
    return fa
  }
  const name = (media?.name || '').toLowerCase()
  if (name === 'twitter' || name === 'x' || media?.class === 'social-icons-x') return 'fab fa-x-twitter'
  if (name === 'facebook') return 'fab fa-facebook-f'
  if (name === 'linkedin') return 'fab fa-linkedin-in'
  return `fab fa-${name}`
}

const { currentLocale, languages, selectLang, flagCodeFor } = useLanguages()

const productGroups = ref(
  Object.entries(JSON.parse(el?.dataset?.productGroups ?? '{}')).map(([id, g]) => ({ id: parseInt(id), ...g }))
)

// Published CMS pages shown in the navbar (public).
const publishedPages = ref(JSON.parse(el?.dataset?.publishedPages ?? '[]'))
const ucfirst = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : s)
const topLevelPages = computed(() =>
    publishedPages.value.filter(p => !p.parent_page_id || p.parent_page_id === 0)
)
const childPages = (parentId) =>
    publishedPages.value.filter(p => p.parent_page_id === parentId)
// A page with a URL configured is a link to that URL, not a /pages/{slug}
// content page - same rule as PageController::showPage() and SeoFileGenerator.
// Same-origin URLs (e.g. the built-in "contactus" page's /contact-us) stay
// in-SPA as RouterLinks; anything else is a plain external anchor.
const pageHref = (page) => {
    if (!page.url) return { to: '/pages/' + page.slug }
    if (page.url.startsWith(baseUrl)) return { to: page.url.slice(baseUrl.length) || '/' }
    return { href: page.url, target: '_blank', rel: 'noopener' }
}
const pageTag = (page) => (pageHref(page).to ? RouterLink : 'a')

const isCurrentPage = (page) => {
  const { to } = pageHref(page)
  return to ? router.resolve(to).path === route.path : false
}

onMounted(() => {
  headerRef.value?.addEventListener('show.bs.dropdown', closeNavigation)
  document.addEventListener('click', onDocumentClick)
  document.addEventListener('keydown', onEscape)
  desktopQuery.addEventListener('change', closeNavigation)
  cartStore.fetchCart()
  // Guest started a trial, then logged in: reopen it with what they typed.
  if (cloudEnabled.value && isAuthenticated.value && sessionStorage.getItem(PENDING_TRIAL_KEY)) {
    showCloudTrialModal.value = true
  }
})

onUnmounted(() => {
  document.removeEventListener('click', onDocumentClick)
  document.removeEventListener('keydown', onEscape)
  desktopQuery.removeEventListener('change', closeNavigation)
  stopCloseOnRoute()
})
</script>

<style scoped>
/* Logo: sits in the main row; height follows the row */
.navbar-logo-wrapper {
  flex-shrink: 0;
  height: 64px;
  padding: 8px 0;
}

/* width:auto: the box is exactly as wide as the logo, so the menu starts right after it
   (the width/height attributes only reserve space while it loads) */
.navbar-logo-img {
  width: auto;
  max-height: 46px;
  max-width: 190px;
}

@media (max-width: 991.98px) {
  .navbar-logo-wrapper { height: 60px; }
  .navbar-logo-img { max-height: 40px; max-width: 150px; }
}

/* Brand Text Fallback */
.brand-text {
  display: inline-block;
  max-width: 100%;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-size: 1.25rem;
  line-height: 1.2;
}

@media (max-width: 1199px) {
  .brand-text {
    font-size: 1.1rem;
  }
}

@media (max-width: 576px) {
  .brand-text {
    font-size: 0.95rem;
  }
}

@media (max-width: 360px) {
  .brand-text {
    font-size: 0.85rem;
  }
}

#header .client-navbar {
  display: block;
  position: relative; /* the phone menu panel opens full width under the header */
  --client-nav-accent: var(--c-primary);
  --client-nav-ink: var(--c-ink);
  --client-nav-muted: var(--c-muted);
  --client-nav-hover: var(--c-primary-soft);
  --client-nav-border: var(--c-line);
  --client-nav-shadow: var(--c-shadow-lg);
}

/* ---------- Top strip: light grey, 44px, page-width content ---------- */
.navbar-topbar {
  background: var(--c-page);
  border-bottom: 1px solid var(--client-nav-border);
  font-size: .8125rem;
}

.navbar-topbar-inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  height: 44px;
}

.navbar-info-bar,
.navbar-topbar-end,
.navbar-social-list {
  display: flex;
  align-items: center;
  min-width: 0;
}

.navbar-info-bar { gap: .75rem; }
.navbar-topbar-end { gap: .75rem; flex-shrink: 0; }

.navbar-contact {
  display: inline-flex;
  align-items: center;
  gap: .4rem;
  min-width: 0;
  color: var(--c-text);
  font-weight: 500;
  white-space: nowrap;
  text-decoration: none !important;
}
.navbar-contact i { color: var(--c-subtle); font-size: .75rem; }
.navbar-contact:hover, .navbar-contact:focus { color: var(--client-nav-accent); }

.navbar-divider {
  width: 1px;
  height: 16px;
  background: var(--c-line-strong);
  flex-shrink: 0;
}

.navbar-social-list { gap: .25rem; margin: 0; padding: 0; list-style: none; }
.navbar-social-list a {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border-radius: var(--c-radius-sm);
  color: var(--c-muted);
  text-decoration: none !important;
}
.navbar-social-list a:hover, .navbar-social-list a:focus { color: var(--client-nav-accent); background: var(--c-line); }
.navbar-social-list i { font-size: .8rem !important; }

/* Trial / demo: one compact pair that fits the strip */
.navbar-cta-group { display: flex; align-items: center; gap: var(--c-btn-gap); }
.navbar-cta-btn { white-space: nowrap; }

/* Full-width line under the header so the page clearly starts below it */
#header .client-navbar {
  border-bottom: 1px solid var(--c-line);
  box-shadow: 0 1px 3px rgba(15, 23, 42, .04);
}

/* ---------- Main row: 64px, logo | menu | cart · language · account ---------- */
.navbar-main {
  display: flex;
  align-items: center;
  gap: 1.5rem;
  min-height: 64px;
}

.client-primary-nav {
  flex: 1;
  min-width: 0;
}

.client-nav-list,
.client-submenu {
  list-style: none;
  padding: 0;
  margin: 0;
}

.client-nav-list,
.client-nav-entry {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
}

.client-nav-list {
  gap: .25rem;
}

.client-nav-entry {
  position: relative;
  min-width: 0;
  max-width: 100%;
}

.client-nav-link,
.navbar-feature-toggle {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  border: 0;
  border-radius: var(--c-radius-sm);
  background: transparent;
  color: var(--client-nav-ink);
  font-size: .875rem;
  font-weight: 600;
  line-height: 1.25;
  text-decoration: none;
}


/* The theme underlines links on hover; menu items show hover by colour/background instead */
.client-nav-link:hover, .client-nav-link:focus { text-decoration: none !important; }

.client-nav-link {
  min-width: 0;
  padding: .5rem .65rem;
  overflow-wrap: anywhere;
}

/* Word + arrow in one button */
.client-nav-toggle { gap: .35rem; cursor: pointer; }
.client-nav-toggle-caret { font-size: .6rem; opacity: .55; transition: transform .15s; }
.client-nav-toggle[aria-expanded="true"] .client-nav-toggle-caret { transform: rotate(180deg); }

.client-nav-entry.is-current,
.client-nav-link[aria-current="page"],
.client-nav-link:hover,
.client-nav-toggle[aria-expanded="true"],
.navbar-feature-toggle:hover,
.navbar-feature-toggle[aria-expanded="true"],
.nav-account-menu .dropdown-item.is-current {
  color: var(--client-nav-accent);
  background-color: var(--client-nav-hover);
  border-radius: var(--c-radius-sm);
}

.client-nav-entry.is-current > .client-nav-link {
  color: var(--client-nav-accent);
}

.client-nav-link:focus-visible,
.navbar-feature-toggle:focus-visible,
.nav-account-menu .dropdown-item:focus-visible {
  outline: 2px solid var(--client-nav-accent) !important; /* Porto: body a { outline: none !important } */
  outline-offset: -2px;
}

.client-submenu {
  position: absolute;
  inset-block-start: calc(100% + .25rem);
  inset-inline-start: 0;
  min-width: min(13rem, calc(100vw - 2rem));
  width: max-content;
  max-width: 20rem;
  overscroll-behavior: contain;
  max-height: 65vh;
  overflow: auto;
  padding: .35rem;
  background: #fff;
  border: 1px solid var(--client-nav-border);
  border-radius: var(--c-radius);
  box-shadow: var(--client-nav-shadow);
  z-index: 10;
}

.client-submenu .client-nav-link {
  display: flex;
  font-weight: 500;
}

.header-nav-actions { flex-shrink: 0; }

.navbar-utilities {
  display: flex;
  align-items: center;
  gap: .375rem;
}

.navbar-account-divider { height: 20px; margin-inline: .125rem; }

.nav-login-btn {
  text-transform: none;
}

.navbar-feature-toggle {
  justify-content: center;
  gap: .4rem;
  min-width: 40px;
  padding: 0 .5rem;
}

.nav-login-btn {
  gap: .5rem;
  background: var(--client-nav-hover);
  color: var(--client-nav-accent);
  padding-inline: 1rem;
}

.nav-account-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border-radius: 50%;
  background: var(--client-nav-hover);
  color: var(--client-nav-accent);
}

.nav-account-icon { overflow: hidden; flex-shrink: 0; }
.nav-account-icon img { width: 100%; height: 100%; object-fit: cover; }
.nav-account-icon-lg { width: 44px; height: 44px; font-size: 1.1rem; }

.nav-account-caret {
  font-size: .6rem;
  opacity: .55;
}

#header .navbar-utilities .header-nav-features-dropdown {
  inset: calc(100% + .35rem) auto auto auto !important;
  inset-inline-end: 0 !important;
  margin: 0 !important;
  min-width: 0;
  max-height: 75vh;
  max-height: 75dvh;
  overflow-y: auto;
  overscroll-behavior: contain;
  border: 1px solid var(--client-nav-border);
  border-radius: var(--c-radius);
  box-shadow: var(--client-nav-shadow);
}

#header .navbar-utilities .header-nav-features-dropdown::before {
  content: none;
}

#headerTopCartDropdown {
  width: min(22rem, calc(100vw - 1.5rem));
}

#header .navbar-utilities :is(.nav-account-menu, .lang-dropdown) {
  width: min(17rem, calc(100vw - 1.5rem));
  padding: .35rem;
}

.nav-account-menu .dropdown-item {
  display: flex;
  align-items: center;
  gap: .5rem;
  min-height: 40px;
  padding: .5rem .65rem;
  border-radius: var(--c-radius-sm);
  font-size: .875rem;
  white-space: normal;
  overflow-wrap: anywhere;
}

.nav-account-menu .dropdown-item i {
  flex-shrink: 0;
}

.nav-account-who {
  display: flex;
  align-items: center;
  gap: .75rem;
  padding: .5rem .65rem .75rem;
  margin-bottom: .25rem;
  border-bottom: 1px solid var(--client-nav-border);
  font-size: .8rem;
  color: var(--c-muted);
  line-height: 1.4;
}

.nav-account-who-text { min-width: 0; }

.nav-account-who strong {
  color: var(--client-nav-ink);
  font-size: .875rem;
}

.nav-account-sep {
  margin: .25rem 0;
  border-top: 1px solid var(--client-nav-border);
}

.mobile-nav-toggle,
.mobile-nav-register,
.mobile-nav-cta-wrapper,
.mobile-nav-contact {
  display: none;
}

@media (min-width: 992px) {
  .client-nav-link { padding-inline: .875rem; }
}

/* Small laptops: social icons leave the strip (they're also in the footer) */
@media (min-width: 992px) and (max-width: 1199.98px) {
  .navbar-social, .navbar-social-divider { display: none !important; }
}

/* Sticky: the strip hides; the main row keeps a soft shadow */
.navbar-scrolled { box-shadow: 0 4px 12px rgba(15, 23, 42, .08); }

@media (max-width: 991.98px) {
  .navbar-main { justify-content: space-between; gap: .5rem; min-height: 60px; }

  .navbar-topbar,
  .navbar-account-divider,
  .nav-account-caret,
  .client-primary-nav:not(.is-expanded) {
    display: none;
  }


  .navbar-utilities {
    gap: .125rem;
  }

  .navbar-feature-toggle {
    min-width: 42px;
    min-height: 44px;
    padding-inline: .35rem;
  }

  .mobile-nav-toggle {
    display: inline-flex;
  }

  .mobile-nav-register,
  .mobile-nav-cta-wrapper,
  .mobile-nav-contact {
    display: block;
  }

  .client-primary-nav {
    position: absolute;
    inset: 100% 0 auto;
    z-index: 5;
    max-height: 75vh;
    max-height: 75dvh;
    overflow-y: auto;
    overscroll-behavior: contain;
    padding: .5rem .75rem .75rem;
    border-block-start: 1px solid var(--client-nav-border);
    background: #fff;
    box-shadow: var(--client-nav-shadow);
  }

  .client-nav-list {
    display: block;
  }

  .client-nav-entry > .client-nav-link {
    flex: 1;
  }

  .client-nav-link {
    min-height: 44px;
  }

  /* Phones: the toggle spans the row, arrow at the far end */
  .client-nav-toggle {
    width: 100%;
    justify-content: space-between;
  }

  .client-submenu {
    position: static;
    width: 100%;
    max-width: none;
    max-height: none;
    margin-inline-start: .65rem;
    padding: .125rem .35rem;
    border: 0;
    border-inline-start: 1px solid var(--client-nav-border);
    border-radius: 0;
    background: transparent;
    box-shadow: none;
  }

  .mobile-nav-cta-wrapper {
    padding: .5rem .65rem;
  }

  .mobile-nav-contact {
    padding-inline: .65rem;
    border-block-start: 1px solid var(--client-nav-border);
  }

  /* Anchor every utility panel to the header edge so it fits on narrow screens. */
  #header .navbar-utilities :is(.header-nav-features, .header-nav-feature) {
    position: static;
  }

  #header .navbar-utilities .header-nav-features-dropdown {
    inset-inline-end: .75rem !important;
    max-width: calc(100% - 1.5rem);
  }
}

/* Cart icon wrapper & tightly anchored superscript badge */
.cart-toggle-content {
  line-height: 1;
}

.cart-icon-wrapper {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  line-height: 1;
}

.cart-icon-main {
  font-size: 1.05rem;
  color: inherit;
}

/* Superscript badge anchored directly to the top-right corner of the cart icon */
.cart-qty-badge {
  position: absolute !important;
  top: -7px !important;
  right: -9px !important;
  background-color: var(--c-danger) !important;
  color: #ffffff !important;
  font-weight: 700 !important;
  font-size: 9px !important;
  min-width: 16px !important;
  height: 16px !important;
  line-height: 13px !important;
  text-align: center;
  border-radius: var(--c-radius-sm) !important;
  border: 1.5px solid #ffffff !important;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25) !important;
  padding: 0 3px !important;
  pointer-events: none;
  z-index: 2;
  display: inline-flex !important;
  align-items: center !important;
  justify-content: center !important;
}

/* De-shout the cart panel: sentence case instead of legacy ALL-CAPS, and
   round the product thumbnails to match the new card language. */
#header .header-nav-features .header-nav-features-cart .totals .label,
#header .header-nav-features .header-nav-features-cart .totals .price-total,
#header .header-nav-features .header-nav-features-cart .actions .btn {
  text-transform: none !important;
}

#header .header-nav-features .header-nav-features-cart .totals .label {
  font-weight: 600;
  color: var(--c-muted);
}

#header .header-nav-features .header-nav-features-cart .totals .price-total {
  font-size: 1.05rem;
}

#header .header-nav-features .header-nav-features-cart .mini-products-list li .product-image {
  border-radius: var(--c-radius-sm);
  overflow: hidden;
}

.cart-dropdown-empty {
  padding: 28px 8px 20px;
  color: var(--c-muted);
}

.cart-dropdown-empty-icon {
  display: block;
  font-size: 1.6rem;
  margin: 0 auto 10px;
  opacity: 0.35;
}

.lang-dropdown .lang-item {
  width: 100%;
  border: 0;
  background: transparent;
  text-align: start;
  padding: 8px 12px;
  margin: 1px 0;
  border-radius: var(--c-radius-sm);
  color: var(--c-ink);
  text-decoration: none;
  font-size: 0.9rem;
  display: flex;
  align-items: center;
  gap: 8px;
}

.lang-dropdown .lang-item:hover {
  background-color: var(--c-bg);
  color: var(--c-primary);
}

.lang-dropdown .lang-item.active {
  background-color: var(--c-bg);
  font-weight: 600;
  color: var(--c-primary);
}

.lang-dropdown .fi {
  width: 1.33em;
  line-height: 1em;
  flex-shrink: 0;
}


.mini-products-list .product-image img {
  height: auto;
}

.mini-products-list .product-details .btn-remove {
  width: 28px;
  height: 28px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

@media (prefers-reduced-motion: reduce) {
  .navbar-logo-wrapper,
  .navbar-logo-img {
    transition: none;
  }
}

/* ── Cart, language, profile: same treatment as the helpdesk client top bar ──
   Neutral controls (grey hover, ink text), not blue-tinted ones; the language
   is a bordered pill with flag + code + chevron; the profile shows avatar +
   first name + chevron; guests get one solid Login button. */
.navbar-utilities { gap: .5rem; }
.navbar-feature-toggle:hover,
.navbar-feature-toggle[aria-expanded="true"] { background-color: var(--c-bg); color: var(--c-ink); }

.cart-toggle-content { gap: .4rem; color: var(--c-ink); font-size: .875rem; font-weight: 500; }
.cart-label { margin: 0 !important; }
.cart-icon-main { color: var(--c-muted); font-size: 1rem; }
.navbar-feature-toggle:hover .cart-icon-main { color: var(--c-ink); }
.cart-qty-badge {
  top: -8px !important; right: -10px !important; min-width: 18px !important; height: 18px !important;
  padding: 0 5px !important; border: 2px solid #fff !important; border-radius: var(--c-radius-pill) !important;
  background-color: var(--c-brand) !important; box-shadow: none !important;
  font-size: 10.5px !important; font-weight: 600 !important; line-height: 1 !important;
}

/* One height, corner and hover for every control in the bar: menu items on the left,
   cart / language / profile / login on the right */
.navbar-utilities :is(.navbar-feature-toggle, .nav-login-btn) { height: 40px; min-height: 40px !important; border-radius: var(--c-btn-radius) !important; }
@media (min-width: 992px) {
  .client-nav-list > .client-nav-entry > .client-nav-link { min-height: 40px; padding-block: 0; border-radius: var(--c-btn-radius); }
  .client-nav-list > .client-nav-entry > .client-nav-link:hover,
  .client-nav-toggle[aria-expanded="true"] { background-color: var(--c-bg); color: var(--c-ink); }
}
.navbar-utilities .navbar-feature-toggle:not(.nav-lang-btn) { padding: 0 .625rem !important; }

.nav-lang-btn {
  gap: .5rem; padding: 0 .75rem !important;
  border: 1px solid var(--c-line-strong) !important; border-radius: var(--c-btn-radius) !important;
  background: var(--c-surface); color: var(--c-ink);
}
.nav-lang-btn:hover, .nav-lang-btn[aria-expanded="true"] { background: var(--c-bg) !important; color: var(--c-brand) !important; }
.nav-lang-code { font-size: 13px; font-weight: 600; letter-spacing: .03em; }
.nav-account-caret { font-size: .7rem; opacity: 1; color: var(--c-subtle); }

.nav-profile-btn { gap: .5rem; padding-inline-start: .375rem !important; }
.nav-profile-btn .nav-account-icon { background: var(--c-bg); color: var(--c-muted); box-shadow: inset 0 0 0 1px var(--c-line-strong); }
.nav-profile-name { max-width: 7.5rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--c-text); font-size: 13.5px; font-weight: 500; }
.nav-account-who .nav-account-icon { width: 36px; height: 36px; background: var(--c-bg); color: var(--c-muted); box-shadow: inset 0 0 0 1px var(--c-line-strong); }

#header .navbar-utilities :is(.nav-account-menu, .lang-dropdown) { width: max-content; min-width: 11rem; max-width: calc(100vw - 1.5rem); padding: .375rem; border-radius: var(--c-radius-lg); }
:is(.nav-account-menu .dropdown-item, .lang-dropdown .lang-item) { white-space: nowrap; }
.nav-account-menu .dropdown-item { min-height: 0; padding: .55rem .625rem; border-radius: var(--c-btn-radius); color: var(--c-text); font-size: 14px; font-weight: 400; }
.nav-account-menu .dropdown-item i { width: 1rem; color: var(--c-subtle); font-size: 13px; text-align: center; }
.nav-account-menu .dropdown-item:hover { background: var(--c-bg); color: var(--c-brand); }
.nav-account-menu .dropdown-item:hover i { color: var(--c-brand); }
.nav-account-menu .dropdown-item.is-current { background: color-mix(in srgb, var(--c-brand) 10%, #fff); color: var(--c-brand); font-weight: 500; }
.nav-account-menu .dropdown-item.is-current i { color: var(--c-brand); }
.nav-account-menu .dropdown-item.nav-logout, .nav-account-menu .dropdown-item.nav-logout i { color: #c0362c; }

.nav-login-btn { gap: .5rem; }

/* Language list: helpdesk style -- compact rows, flag + "Name (native)", the current
   one tinted in brand (no tick), scrolls past ~26rem */
#header .navbar-utilities .lang-dropdown { max-height: 26rem; }
.lang-dropdown .lang-item { gap: .625rem !important; margin: 0 !important; padding: .5rem .625rem !important; border-radius: var(--c-btn-radius) !important; color: var(--c-text) !important; font-size: 13.5px !important; }
.lang-dropdown .lang-item:hover { background-color: var(--c-bg) !important; color: var(--c-brand) !important; }
.lang-dropdown .lang-item.active { background-color: color-mix(in srgb, var(--c-brand) 10%, #fff) !important; color: var(--c-brand) !important; font-weight: 500 !important; }
.lang-dropdown .fi { width: 16px !important; height: 11px; line-height: 11px !important; background-size: cover; border-radius: 1px; }
.lang-dropdown::-webkit-scrollbar { width: 6px; }
.lang-dropdown::-webkit-scrollbar-thumb { background: var(--c-line-strong); border-radius: 10px; }
</style>
