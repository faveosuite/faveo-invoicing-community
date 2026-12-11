<template>
    <div class="order-page">

        <!-- Loading: the same header, facts, menu and panels, as grey blocks -->
        <Skeleton v-if="loading">
            <section class="order-hero mb-4">
                <div class="order-hero-main">
                    <span class="skel flex-shrink-0" style="width: 52px; height: 52px; border-radius: 14px"></span>
                    <div class="flex-grow-1"><span class="skel skel-xl mb-2" style="width: 40%"></span><span class="skel" style="width: 25%"></span></div>
                </div>
                <dl class="order-facts">
                    <div v-for="n in 4" :key="n"><span class="skel mb-2" style="width: 50%"></span><span class="skel skel-lg" style="width: 70%"></span></div>
                </dl>
            </section>
            <div class="row g-4 align-items-start">
                <aside class="col-lg-3"><div class="order-menu"><span v-for="n in 5" :key="n" class="skel skel-lg my-2"></span></div></aside>
                <div class="col-lg-9 d-flex flex-column gap-4">
                    <section v-for="n in 2" :key="n" class="order-panel">
                        <header class="order-panel-head"><span class="skel skel-lg" style="width: 30%"></span></header>
                        <div class="order-panel-body"><span class="skel mb-3" style="width: 80%"></span><span class="skel mb-3" style="width: 60%"></span><span class="skel" style="width: 70%"></span></div>
                    </section>
                </div>
            </div>
        </Skeleton>

        <template v-else-if="!order">
            <div class="alert alert-warning">{{ __('message.no_records_found') }}</div>
        </template>

        <template v-else>

            <!-- Instance deleted (expiry cron, or by the client/admin): the order still reads
                 "Executed", so say why Renew is gone and the helpdesk no longer loads. -->
            <div v-if="order.is_cloud_deleted && order.status !== 'Terminated'" class="alert alert-danger mb-3">
                <strong>{{ __('message.instance_deleted') }}</strong>
                <p class="mb-0 mt-1 text-reset">{{ __('message.cloud_instance_deleted_no_renew') }}</p>
            </div>

            <!-- Terminated because of a plan/agent change: explain why this order stopped working
                 and point at what replaced it (someone can land here from an old link). -->
            <div v-if="order.status === 'Terminated' && order.replacement_order" class="alert alert-warning mb-3">
                <strong>{{ __('message.order_terminated_notice_title') }}</strong>
                <p class="mb-0 mt-1">{{ __('message.order_terminated_notice_body') }}</p>
                <p class="mb-0 mt-1">
                    {{ __('message.order_terminated_replacement') }}
                    <RouterLink :to="'/my-order/' + order.replacement_order.id">#{{ order.replacement_order.number }}</RouterLink>
                </p>
            </div>

            <!-- The reverse: this order exists because an older one was terminated. -->
            <div v-else-if="order.predecessor_order" class="alert alert-info mb-3">
                {{ __('message.order_created_from_predecessor') }}
                <RouterLink :to="'/my-order/' + order.predecessor_order.id">#{{ order.predecessor_order.number }}</RouterLink>
            </div>

            <!-- ── Header: what was bought, its state, and the main actions ── -->
            <section class="order-hero mb-4" :class="`order-hero-${kind}`" aria-labelledby="order-title">
                <div class="order-hero-main">
                    <!-- The product's own image; its kind icon when there's none or it fails to load -->
                    <div class="order-hero-icon" :class="{ 'has-image': showImage }" aria-hidden="true">
                        <img v-if="showImage" :src="order.product_image" alt="" width="64" height="64" @error="imageFailed = true">
                        <i v-else :class="KIND[kind].icon"></i>
                    </div>
                    <div class="min-w-0 flex-grow-1">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <span class="order-type" :class="`order-type-${kind}`">{{ __(KIND[kind].label) }}</span>
                            <span class="order-pill" :class="`order-pill-${statusTone}`"><span class="order-dot"></span>{{ statusText }}</span>
                        </div>
                        <h2 id="order-title" class="order-hero-title text-break">{{ order.product_name || '—' }}</h2>
                        <p class="order-hero-hint mb-0">{{ __(KIND[kind].hint) }}</p>
                    </div>
                    <div class="order-hero-actions">
                        <button v-if="order.can_download" type="button" class="btn btn-outline-primary" @click="productDownload = order">
                            <i class="fas fa-download me-1" aria-hidden="true"></i>{{ __('message.download') }}
                        </button>
                        <button v-if="order.can_renew" type="button" class="btn btn-primary" @click="showRenewModal = true">
                            <i class="fas fa-sync-alt me-1" aria-hidden="true"></i>{{ __('message.order_renew_subscription') }}
                        </button>
                    </div>
                </div>
                <dl class="order-facts">
                    <div>
                        <dt>{{ __('message.order_number') }}</dt>
                        <dd class="font-monospace" translate="no">#{{ order.number }}</dd>
                    </div>
                    <div>
                        <dt>{{ __('message.plan') }}</dt>
                        <dd>{{ order.current_plan || '—' }}</dd>
                    </div>
                    <div>
                        <dt>{{ order.is_subscribed && order.license_ends_at ? __('message.order_renews') : __('message.order_ends') }}</dt>
                        <dd><EndDate :date="order.license_ends_at" /></dd>
                    </div>
                    <div>
                        <dt>{{ __('message.order_ordered_on') }}</dt>
                        <dd class="tabular-nums">{{ formatDate(order.order_date) }}</dd>
                    </div>
                </dl>
            </section>

            <div class="row g-4 align-items-start">
                <!-- Left: one menu for every section (a scrolling bar on phones) -->
                <aside class="col-lg-3">
                    <!-- Tabs: one Tab stop (the open one); arrow keys / Home / End move between them -->
                    <div class="order-menu" role="tablist" aria-orientation="vertical" :aria-label="__('message.order_sections')" @keydown="onTabKey">
                        <button v-for="t in tabs" :id="`tab-${t.id}`" :key="t.id" type="button" class="order-menu-item" :class="{ active: activeTab === t.id }" role="tab"
                                :tabindex="activeTab === t.id ? 0 : -1"
                                :aria-selected="activeTab === t.id" :aria-controls="`panel-${t.id}`" @click="openTab(t.id)">
                            <i :class="t.icon" class="fa-fw" aria-hidden="true"></i>
                            <span class="flex-grow-1 text-start">{{ t.label }}<span v-if="t.hint" class="order-menu-hint">{{ t.hint }}</span></span>
                            <span v-if="t.count != null" class="order-menu-count">{{ t.count }}</span>
                        </button>
                    </div>
                </aside>

                <!-- Right: the open section -->
                <div class="col-lg-9 min-w-0">
                    <!-- Overview: what matters for this kind of order, at a glance -->
                    <div v-if="activeTab === 'overview'" id="panel-overview" class="d-flex flex-column gap-4" role="tabpanel" aria-labelledby="tab-overview">
                        <div v-if="order.license_missing" class="alert alert-warning mb-0">
                            <i class="fas fa-key me-2" aria-hidden="true"></i>{{ __('message.order_license_missing_client') }}
                        </div>

                        <!-- Self-hosted: one License card: the key, then how many installations it has; managing them is in Installations -->
                        <section v-if="kind === 'self_hosted' && hasKey" class="order-panel" aria-labelledby="license-title">
                            <header class="order-panel-head"><h3 id="license-title"><i class="fas fa-key" aria-hidden="true"></i>{{ __('message.order_license') }}</h3></header>
                            <div class="order-panel-body">
                                <div class="order-field">
                                    <code class="order-field-value text-break" translate="no">{{ order.serial_key }}</code>
                                    <button type="button" class="order-field-action" :class="{ 'is-done': copied }" @click="copyLicense">
                                        <i :class="copied ? 'fas fa-check' : 'far fa-copy'" class="me-1" aria-hidden="true"></i>{{ copied ? __('message.copied') : __('message.copy') }}
                                    </button>
                                </div>
                                <span class="visually-hidden" aria-live="polite">{{ copyStatus }}</span>

                                <!-- Label, a bar of the allowed spots, then what's left in plain words -->
                                <div class="order-license-installs">
                                    <p class="fw-semibold mb-2">{{ __('message.order_installations') }}</p>
                                    <div v-if="installLimit && installLimit <= SLOT_SEGMENTS" class="order-slots" aria-hidden="true">
                                        <span v-for="n in installLimit" :key="n" :class="{ 'is-used': n <= installsUsed }"></span>
                                    </div>
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                        <span class="text-2">{{ installLeft }}</span>
                                        <button type="button" class="btn btn-link p-0 text-2" @click="openTab('installations')">{{ __('message.order_install_view') }}</button>
                                    </div>
                                </div>

                                <!-- Offline activation: say what the file is for, then the button -->
                                <div v-if="order.can_use_license_file" class="order-license-installs">
                                    <p class="fw-semibold mb-1">{{ __('message.order_license_file') }}</p>
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                        <span class="text-2">{{ __('message.order_license_file_hint') }}</span>
                                        <button type="button" class="btn btn-light btn-sm" @click="handleDownloadClick">
                                            <i class="fas fa-file-download me-1" aria-hidden="true"></i>{{ __('message.download_license_file') }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </section>

                        <!-- Cloud: their helpdesk address and plan -->
                        <div v-if="kind === 'cloud' && !order.is_cloud_deleted" class="row g-4">
                            <div class="col-md-7">
                                <section class="order-panel h-100" aria-labelledby="instance-title">
                                    <header class="order-panel-head"><h3 id="instance-title"><i class="fas fa-cloud" aria-hidden="true"></i>{{ __('message.order_cloud_instance') }}</h3></header>
                                    <div class="order-panel-body">
                                        <div v-if="cloudLoading" class="py-2"><loader /></div>
                                        <template v-else>
                                            <div v-if="cloud?.installation_path" class="order-field mb-3">
                                                <span class="order-field-value text-break" translate="no"><i class="fas fa-globe me-2 text-muted" aria-hidden="true"></i>{{ cloud.installation_path }}</span>
                                                <a :href="cloudUrl" target="_blank" rel="noopener" class="order-field-action">
                                                    {{ __('message.open') }}<i class="fas fa-arrow-up-right-from-square ms-2" aria-hidden="true"></i>
                                                </a>
                                            </div>
                                            <p v-else class="text-muted mb-3">{{ __('message.order_cloud_not_ready') }}</p>
                                            <div class="d-flex flex-wrap gap-2">
                                                <button v-if="order.can_manage_cloud" type="button" class="btn btn-light btn-sm" @click="openDomainModal">
                                                    <i class="fas fa-globe me-1" aria-hidden="true"></i>{{ __('message.chg_domain') }}
                                                </button>
                                            </div>
                                        </template>
                                    </div>
                                    <footer v-if="hasKey" class="order-panel-foot d-block">
                                        <span class="d-block text-2 mb-2">{{ __('message.order_license_key') }}</span>
                                        <div class="order-field order-field-sm">
                                            <code class="order-field-value text-break" translate="no">{{ order.serial_key }}</code>
                                            <button type="button" class="order-field-action" :class="{ 'is-done': copied }" @click="copyLicense">
                                                <i :class="copied ? 'fas fa-check' : 'far fa-copy'" class="me-1" aria-hidden="true"></i>{{ copied ? __('message.copied') : __('message.copy') }}
                                            </button>
                                        </div>
                                        <span class="visually-hidden" aria-live="polite">{{ copyStatus }}</span>
                                    </footer>
                                </section>
                            </div>
                            <div class="col-md-5">
                                <section class="order-panel h-100" aria-labelledby="plan-title">
                                    <header class="order-panel-head"><h3 id="plan-title"><i class="fas fa-layer-group" aria-hidden="true"></i>{{ __('message.plan') }}</h3></header>
                                    <div class="order-panel-body">
                                        <div class="order-domain mb-3">{{ cloud?.current_plan_name || order.current_plan || '—' }}</div>
                                        <button v-if="order.can_manage_cloud && cloud && !cloud.is_free_plan" type="button" class="btn btn-light btn-sm" @click="openPlanModal">
                                            <i class="fas fa-exchange-alt fa-rotate-90 me-1" aria-hidden="true"></i>{{ __('message.upgrade_downgrade_cloud') }}
                                        </button>
                                    </div>
                                </section>
                            </div>
                        </div>

                        <div class="row g-4">
                            <!-- Service: what the subscription gives them -->
                            <div v-if="kind === 'service'" class="col-md-7">
                                <section class="order-panel h-100" aria-labelledby="included-title">
                                    <header class="order-panel-head">
                                        <h3 id="included-title"><i class="fas fa-list-check" aria-hidden="true"></i>{{ __('message.order_whats_included') }}</h3>
                                        <button v-if="orderFeatures.length > INCLUDED_SHOWN" type="button" class="btn btn-link p-0 text-2" @click="openTab('features')">
                                            {{ __('message.order_view_all_features', { count: orderFeatures.length }) }}
                                        </button>
                                    </header>
                                    <div class="order-panel-body">
                                        <ul v-if="orderFeatures.length" class="order-included list-unstyled mb-0">
                                            <li v-for="item in orderFeatures.slice(0, INCLUDED_SHOWN)" :key="item.code">
                                                <i class="fas fa-check" aria-hidden="true"></i>
                                                <span class="flex-grow-1">{{ item.label }}</span>
                                                <strong v-if="featureValue(item) !== null" class="tabular-nums">{{ featureValue(item) }}</strong>
                                            </li>
                                        </ul>
                                        <p v-else class="mb-0">{{ __('message.order_no_features') }}</p>
                                    </div>
                                </section>
                            </div>

                            <!-- Every kind: when things end, and auto-renewal -->
                            <div :class="kind === 'service' ? 'col-md-5' : (featureLimits.length ? 'col-md-7' : 'col-12')">
                                <section class="order-panel h-100" aria-labelledby="renewal-title">
                                    <header class="order-panel-head"><h3 id="renewal-title"><i class="far fa-calendar-check" aria-hidden="true"></i>{{ __('message.order_lifecycle') }}</h3></header>
                                    <div class="order-panel-body">
                                        <!-- When the subscription ends, then any plan date (Updates, Support…) that ends on another day -->
                                        <dl class="order-dates mb-0">
                                            <div class="d-flex justify-content-between gap-2">
                                                <dt>{{ __('message.order_subscription_ends') }}</dt>
                                                <dd><EndDate :date="order.license_ends_at" /></dd>
                                            </div>
                                            <div v-for="d in order.dates ?? []" :key="d.code" class="d-flex justify-content-between gap-2">
                                                <dt>{{ __('message.order_date_until', { name: d.label }) }}</dt>
                                                <dd><EndDate :date="d.ends_at" /></dd>
                                            </div>
                                        </dl>

                                        <!-- Auto-renewal: the switch only moves once enabling/disabling succeeds -->
                                        <div v-if="showAutoRenewTab" class="order-autorenew">
                                            <div class="form-check form-switch d-flex justify-content-between align-items-center ps-0 mb-1">
                                                <label class="form-check-label fw-semibold d-flex flex-wrap align-items-center gap-2" for="auto-renew-switch">
                                                    {{ __('message.auto_renewal') }}
                                                    <span class="badge" :class="AR_CHIP[ar?.state] ?? 'bg-secondary'">{{ ar?.state_label ?? __('message.inactive') }}</span>
                                                </label>
                                                <input id="auto-renew-switch" class="form-check-input ms-2" type="checkbox" role="switch"
                                                       :checked="order.is_subscribed" :disabled="renewalBusy" @click.prevent="onAutoRenewToggleClick">
                                            </div>
                                            <template v-if="ar?.state_label && ar.state !== 'cancelled'">
                                                <p v-if="ar.next_charge_at" class="text-2 mb-0">
                                                    {{ __('message.auto_renewal_next_charge_line', { amount: ar.next_charge_amount ?? '', date: formatDate(ar.next_charge_at), method: ar.payment_method_label ?? '—' }) }}
                                                </p>
                                                <p v-if="ar.status_reason" class="text-2 text-danger mb-0">{{ ar.status_reason }}</p>
                                                <div class="d-flex gap-2 mt-2 flex-wrap">
                                                    <a v-if="ar.action_url" :href="ar.action_url" target="_blank" rel="noopener" class="btn btn-sm btn-warning">{{ __('message.auto_renewal_approve_payment') }}</a>
                                                    <button v-if="ar.state === 'setting_up'" type="button" class="btn btn-sm btn-primary" :disabled="renewalBusy" @click="startV2('enable', { gateway: ar.gateway })">{{ __('message.auto_renewal_finish') }}</button>
                                                    <button v-if="ar.can_change_payment_method" type="button" class="btn btn-sm btn-outline-primary" :disabled="renewalBusy" @click="openChangeMethod">{{ __('message.auto_renewal_change_method') }}</button>
                                                </div>
                                            </template>
                                            <p v-else class="text-2 mb-0">{{ __('message.auto_renewal_description') }}</p>
                                        </div>
                                        <p v-if="!order.can_renew && !order.is_subscribed" class="order-note mt-3 mb-0">{{ renewUnavailable }}</p>
                                    </div>
                                </section>
                            </div>

                            <!-- Licensed kinds: the plan's limits, each with a way to get more -->
                            <div v-if="kind !== 'service' && featureLimits.length" class="col-md-5">
                                <section class="order-panel h-100" aria-labelledby="limits-title">
                                    <header class="order-panel-head">
                                        <h3 id="limits-title"><i class="fas fa-sliders-h" aria-hidden="true"></i>{{ __('message.order_your_plan') }}</h3>
                                    </header>
                                    <div class="order-panel-body">
                                        <ul class="order-plan-rows list-unstyled mb-0">
                                            <li v-for="item in featureLimits" :key="item.code">
                                                <div class="min-w-0">
                                                    <div class="order-plan-name">{{ item.label }}</div>
                                                    <div v-if="extraFor(item)?.quantity" class="order-plan-bought">{{ __('message.order_plus_bought', { count: extraFor(item).quantity }) }}</div>
                                                </div>
                                                <div class="order-plan-value tabular-nums" :class="{ 'is-unlimited': item.value === null }">{{ item.value === null ? __('message.unlimited') : item.value }}</div>
                                                <button v-if="extraFor(item)?.can_buy" type="button" class="btn btn-light btn-sm order-plan-add" @click="buyingExtra = extraFor(item)">
                                                    <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('message.order_add_more') }}<span class="visually-hidden">: {{ item.label }}</span>
                                                </button>
                                            </li>
                                        </ul>
                                    </div>
                                    <footer v-if="orderFeatures.length" class="order-panel-foot">
                                        <button type="button" class="btn btn-link p-0 text-2" @click="openTab('features')">
                                            {{ __('message.order_view_all_features', { count: orderFeatures.length }) }}
                                        </button>
                                    </footer>
                                </section>
                            </div>
                        </div>

                        <!-- Upsell: add-ons they don't have yet, right on the overview -->
                        <section v-if="extrasAvailable.length || extrasLocked.length" class="order-panel order-upsell" aria-labelledby="upsell-title">
                            <header class="order-panel-head">
                                <h3 id="upsell-title"><i class="fas fa-gift" aria-hidden="true"></i>{{ __('message.order_upsell_title') }}</h3>
                                <button v-if="extrasAvailable.length > UPSELL_SHOWN" type="button" class="btn btn-link p-0 text-2" @click="openTab('extras')">
                                    {{ __('message.order_see_all_addons', { count: extrasAvailable.length }) }}
                                </button>
                            </header>
                            <div class="order-panel-body">
                                <p class="text-2 mb-3">{{ extrasAvailable.length ? __('message.order_upsell_body') : extrasLocked[0].reason }}</p>
                                <div class="row g-3">
                                    <div v-for="item in (extrasAvailable.length ? extrasAvailable : extrasLocked).slice(0, UPSELL_SHOWN)" :key="item.id" class="col-md-4">
                                        <div class="order-upsell-item" :class="{ 'is-locked': !item.can_buy }">
                                            <div class="min-w-0">
                                                <div class="fw-semibold text-dark text-break">{{ item.label }}</div>
                                                <div class="small text-muted">{{ extraPrice(item) }}</div>
                                            </div>
                                            <button v-if="item.can_buy" type="button" class="btn btn-primary btn-sm flex-shrink-0" @click="buyingExtra = item">
                                                <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('message.extra_add') }}<span class="visually-hidden">: {{ item.label }}</span>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>
                    </div>

                    <!-- Features & plugins: limits up top, then a checklist per category; a badge only when it isn't from the plan; then what they can add -->
                    <section v-if="activeTab === 'features'" id="panel-features" class="order-panel" role="tabpanel" aria-labelledby="tab-features">
                        <header class="order-panel-head">
                            <h3>{{ __('message.order_features_plugins') }}</h3>
                            <input v-if="orderFeatures.length" v-model="featureSearch" type="search" class="form-control form-control-sm order-feature-search" name="feature_search"
                                   :placeholder="__('message.order_filter_features')" :aria-label="__('message.order_filter_features')" autocomplete="off" spellcheck="false" />
                        </header>
                        <div class="order-panel-body">
                            <p v-if="orderFeatures.length" class="text-2 mb-0">{{ featureSummary }}</p>

                            <h4 v-if="limitsShown.length" class="order-group-name mt-4">{{ __('message.order_limits') }}</h4>
                            <div v-if="limitsShown.length" class="order-limits order-limits-wide">
                                <div v-for="item in limitsShown" :key="item.code" class="order-limit">
                                    <span class="text-2">{{ item.label }}</span>
                                    <span class="order-limit-value tabular-nums" :class="{ 'text-success': item.value === null }">{{ featureValue(item) }}</span>
                                    <span v-if="item.source !== 'plan'" class="badge align-self-start" :class="sourceChip(item).cls">{{ sourceChip(item).text }}</span>
                                </div>
                            </div>

                            <div v-for="group in featureGroups" :key="group.name" class="mt-4">
                                <h4 class="order-group-name">{{ group.name }}<span class="order-menu-count">{{ group.items.length }}</span></h4>
                                <ul class="order-checklist list-unstyled mb-0">
                                    <li v-for="item in groupShown(group)" :key="item.code">
                                        <i :class="item.category === PLUGINS ? 'fas fa-puzzle-piece' : 'fas fa-check'" aria-hidden="true"></i>
                                        <span class="min-w-0 text-break">{{ item.label }}</span>
                                        <button v-if="item.description" type="button" class="btn btn-link p-0 text-muted lh-1 flex-shrink-0"
                                                v-tooltip="item.description" :aria-label="`${item.label}: ${item.description}`">
                                            <i class="far fa-circle-question" aria-hidden="true"></i>
                                        </button>
                                        <button v-if="item.source === 'addon' && order.has_extras" type="button" class="badge bg-info border-0 flex-shrink-0"
                                                :aria-label="`${__('message.order_feature_addon')}: ${item.label}. ${__('message.order_feature_addon_manage')}`"
                                                @click="openTab('extras')">{{ __('message.order_feature_addon') }}</button>
                                        <span v-else-if="item.source !== 'plan'" class="badge flex-shrink-0" :class="sourceChip(item).cls">{{ sourceChip(item).text }}</span>
                                    </li>
                                </ul>
                                <div v-if="group.items.length > FEATURES_SHOWN && !featureSearch" class="mt-2">
                                    <button type="button" class="btn btn-link p-0 text-2" :aria-expanded="!!openGroups[group.name]" @click="openGroups[group.name] = !openGroups[group.name]">
                                        {{ openGroups[group.name] ? __('message.show_less') : __('message.show_all_count', { count: group.items.length }) }}
                                        <i :class="openGroups[group.name] ? 'fas fa-angle-up' : 'fas fa-angle-down'" class="ms-1" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </div>
                            <p v-if="featureSearch && !featureGroups.length && !limitsShown.length" class="text-center mb-0 mt-3">{{ __('message.entitlement_no_match') }}</p>
                            <p v-if="!orderFeatures.length" class="mb-0">{{ __('message.order_no_features') }}</p>

                            <!-- What they could add: features not in the plan that are for sale -->
                            <div v-if="notInPlan.length" class="order-not-in-plan mt-4">
                                <h4 class="order-group-name">{{ __('message.order_not_in_plan') }}</h4>
                                <p v-if="!notInPlan[0].can_buy" class="text-2 mb-2">{{ notInPlan[0].reason }}</p>
                                <ul class="order-checklist order-offer-list is-muted list-unstyled mb-0">
                                    <li v-for="item in notInPlan" :key="item.id">
                                        <i class="fas fa-lock" aria-hidden="true"></i>
                                        <span class="min-w-0 text-break">{{ item.label }}<span class="d-block small text-muted">{{ extraPrice(item) }}</span></span>
                                        <button v-if="item.can_buy" type="button" class="btn btn-light btn-sm flex-shrink-0" @click="buyingExtra = item">
                                            <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('message.extra_add') }}<span class="visually-hidden">: {{ item.label }}</span>
                                        </button>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </section>

                    <section v-if="activeTab === 'extras' && order.has_extras" id="panel-extras" class="order-panel" role="tabpanel" aria-labelledby="tab-extras">
                        <header class="order-panel-head"><h3>{{ __('message.addons') }}</h3></header>
                        <div class="order-panel-body"><ExtrasPanel :orderId="orderId" :extras="extras" :loading="extrasLoading" @buy="item => (buyingExtra = item)" @reload="loadExtras" /></div>
                    </section>

                    <section v-if="activeTab === 'installations'" id="panel-installations" class="order-panel" role="tabpanel" aria-labelledby="tab-installations">
                        <header class="order-panel-head">
                            <h3>{{ __('message.order_installations') }}</h3>
                            <!-- Frees every spot at once (reissues the license) -->
                            <button v-if="order.can_reissue && installsUsed" type="button" class="btn btn-light btn-sm" :disabled="reissuing"
                                    :title="__('message.order_install_reset_hint')" @click="showReissueModal = true">
                                <i :class="reissuing ? 'fas fa-circle-notch fa-spin' : 'fas fa-redo-alt'" class="me-1" aria-hidden="true"></i>{{ __('message.order_install_reset_all') }}
                            </button>
                        </header>
                        <div class="order-panel-body">
                            <p class="text-2">{{ installLeft }}.</p>
                            <div v-if="installsUsed" class="extras-table-wrap">
                                <table class="table extras-table mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('message.installation_path') }}</th>
                                            <th scope="col">{{ __('message.installation_ip') }}</th>
                                            <th scope="col">{{ __('message.version') }}</th>
                                            <th scope="col">{{ __('message.last_active') }}</th>
                                            <th v-if="order.can_reissue" scope="col"><span class="visually-hidden">{{ __('message.actions') }}</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="inst in order.installations" :key="inst.id">
                                            <td class="fw-semibold text-break" translate="no">{{ inst.domain || '—' }}</td>
                                            <td class="tabular-nums" translate="no">{{ inst.ip || '—' }}</td>
                                            <td translate="no">{{ inst.version || '—' }}</td>
                                            <td>{{ inst.last_active ? formatDate(inst.last_active) : '—' }}</td>
                                            <td v-if="order.can_reissue" class="text-end">
                                                <!-- Frees just this spot -->
                                                <button type="button" class="btn btn-light btn-sm" @click="removingInstall = inst">
                                                    {{ __('message.order_install_remove') }}<span class="visually-hidden">: {{ inst.domain || inst.ip }}</span>
                                                </button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <p v-else class="order-note mb-0">{{ __('message.order_install_none') }}. {{ __('message.order_install_free_hint') }}</p>
                        </div>
                    </section>

                    <div v-if="activeTab === 'billing'" id="panel-billing" class="d-flex flex-column gap-4" role="tabpanel" aria-labelledby="tab-billing">
                        <section class="order-panel">
                            <header class="order-panel-head"><h3>{{ __('message.invoice_list') }}</h3></header>
                            <div class="order-panel-body">
                                <DataTable :key="orderId" :url="invoicesUrl" :dataColumns="invoiceColumns" :option="invoiceOptions">
                                    <template #number="{ row }">
                                        <div class="d-flex flex-column align-items-start">
                                            <RouterLink :to="'/my-invoice/' + row.id" class="fw-semibold">{{ row.number || '—' }}</RouterLink>

                                        </div>
                                    </template>
                                    <template #type="{ row }"><span v-if="row.type" class="order-type" :class="`order-type-${row.type}`">{{ __(`message.invoice_type_${row.type}`) }}</span></template>
                                    <template #date="{ row }">{{ formatDate(row.date) }}</template>
                                    <template #status="{ row }">
                                        <span class="order-pill" :class="`order-pill-${billTone(row.status)}`"><span class="order-dot"></span>{{ row.status || '—' }}</span>
                                    </template>
                                    <template #action="{ row }">
                                        <!-- Same ⋯ menu as the invoice list -->
                                        <div class="account-actions">
                                            <RowMenu :items="invoiceMenu(row)" :label="`${__('message.actions')}: ${row.number || ''}`" />
                                        </div>
                                    </template>
                                </DataTable>
                            </div>
                        </section>
                        <section class="order-panel">
                            <header class="order-panel-head"><h3>{{ __('message.payment_receipts') }}</h3></header>
                            <div class="order-panel-body">
                                <DataTable :key="orderId" :url="paymentsUrl" :dataColumns="paymentColumns" :option="paymentOptions">
                                    <template #invoice_number="{ row }">
                                        <RouterLink v-if="row.invoice_id" :to="'/my-invoice/' + row.invoice_id" class="fw-semibold">{{ row.invoice_number || '—' }}</RouterLink>
                                        <span v-else>{{ row.invoice_number || '—' }}</span>
                                    </template>
                                    <template #payment_status="{ row }">
                                        <span class="order-pill" :class="`order-pill-${billTone(row.payment_status)}`"><span class="order-dot"></span>{{ row.payment_status || '—' }}</span>
                                    </template>
                                    <template #created_at="{ row }">{{ formatDate(row.created_at) }}</template>
                                </DataTable>
                            </div>
                        </section>
                    </div>

                    <section v-show="activeTab === 'deploy'" id="panel-deploy" class="order-panel" role="tabpanel" aria-labelledby="tab-deploy">
                        <header class="order-panel-head"><h3>{{ __('message.deploy') }}</h3></header>
                        <div class="order-panel-body">
                            <DeployWizard v-if="order.can_deploy && order.has_deployable_uploads" :orderId="order.id" :manualGuideUrl="order.manual_install_guide_url" />
                        </div>
                    </section>

                    <section v-if="activeTab === 'whatsapp'" id="panel-whatsapp" class="order-panel" role="tabpanel" aria-labelledby="tab-whatsapp">
                        <header class="order-panel-head"><h3><i class="fab fa-whatsapp text-success" aria-hidden="true"></i>{{ __('message.whatsapp_signup') }}</h3></header>
                        <div class="order-panel-body"><WhatsappPanel :order="order" :active="true" /></div>
                    </section>
                </div>
            </div>

            <DownloadModal :order="productDownload" @close="productDownload = null" @renew="showRenewModal = true" />
            <BuyExtraModal :orderId="orderId" :item="buyingExtra" @close="buyingExtra = null" />

            <!-- ── Change Cloud Domain modal ────────────────────────── -->
            <Modal :showModal="showDomainModal" :onClose="closeDomainModal" :showCloseBtn="false">
                <template #title>
                    <h2 class="modal-title h5 fw-bold">{{ __('message.change_cloud_domain') }}</h2>
                </template>
                <template #fields>
                    <AppAlert componentName="domain-modal" />
                    <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
                        <span class="fw-semibold text-dark">{{ __('message.current_cloud_domain') }}</span>
                        <span class="text-dark text-break text-end min-w-0" translate="no">{{ cloud?.installation_path || '—' }}</span>
                    </div>
                    <ClientField type="text" inputmode="url" name="newDomain" required
                                 :label="__('message.enter_domain_new_name')"
                                 v-model="domainForm.newDomain" :error="domainError" @update:modelValue="domainError = ''"
                                 placeholder="https://billing.custom.com…" autocomplete="off" :spellcheck="false" />
                </template>
                <template #controls>
                    <action-button action="cancel" @click="closeDomainModal" />
                    <action-button action="confirm"
                                   :label="__('message.chg_domain')"
                                   :loading="domainBusy"
                                   @click="submitDomain" />
                </template>
            </Modal>

            <!-- ── Upgrade / Downgrade Plan modal ───────────────────── -->
            <Modal :showModal="showPlanModal" :onClose="closePlanModal" :showCloseBtn="false">
                <template #title>
                    <h2 class="modal-title h5 fw-bold">{{ __('message.upgrade_downgrade_cloud_plan') }}</h2>
                </template>
                <template #fields>
                    <AppAlert componentName="plan-modal" />
                    <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
                        <span class="fw-semibold text-dark">{{ __('message.current_plan') }}</span>
                        <span class="text-dark">{{ cloud?.current_plan_name || '—' }}</span>
                    </div>

                    <DynamicSelect name="planId" required
                                 :label="__('message.select_new_plan')"
                                 :elements="cloud?.plans || []"
                                 :value="(cloud?.plans || []).find(p => p.id === planForm.planId) ?? null"
                                 :onChange="onPlanChange" />

                    <!-- Reads top to bottom like a real deduction: how much
                         credit you have, what the new plan costs, how much
                         of that credit gets used, then what's left to pay.
                         The second, distinctly-styled box is money going the
                         OTHER way (into your account) — kept apart so it's
                         never confused with the subtraction above it. -->
                    <template v-if="planCost">
                        <div class="cost-breakdown rounded p-3 mt-2 mb-1">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-semibold text-dark">{{ __('message.total_credits_remaining') }}</span>
                                <span class="text-dark">{{ planCost.currency_symbol }}{{ planCost.priceoldplan }}</span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center pb-2 mb-2 border-bottom">
                                <span class="fw-semibold text-dark">{{ __('message.price_for_new_plan') }}</span>
                                <span class="text-dark">{{ planCost.currency_symbol }}{{ planCost.pricenewplan }}</span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center pb-2 mb-2 border-bottom">
                                <span class="fw-semibold text-dark">{{ __('message.credit_deducted_label') }}</span>
                                <span class="text-success">−{{ planCost.currency_symbol }}{{ planCost.credit_applied }}</span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="fw-bold text-dark">{{ __('message.price_due_today') }}</span>
                                <span class="fw-bold text-dark fs-5">{{ planCost.currency_symbol }}{{ planCost.price_to_be_paid }}</span>
                            </div>
                        </div>

                        <!-- Leftover credit (old plan worth more than the new
                             one costs) doesn't just vanish — called out here,
                             clearly apart from the payment math above. -->
                        <div v-if="planFutureCredit > 0" class="future-credit-callout rounded p-3 mb-1 d-flex justify-content-between align-items-center">
                            <span class="fw-semibold text-dark">{{ __('message.future_plan_credit_label') }}</span>
                            <span class="text-success fs-6">+{{ planCost.currency_symbol }}{{ planCost.discount }}</span>
                        </div>
                    </template>
                </template>
                <template #controls>
                    <action-button action="cancel" @click="closePlanModal" />
                    <action-button action="confirm"
                                   :label="__('message.change_plan')"
                                   :loading="planBusy"
                                   @click="submitPlan" />
                </template>
            </Modal>

        <!-- ── Enable Auto Renewal: gateway selection modal ──── -->
        <Modal :showModal="showRenewalModal" :onClose="closeRenewalModal" :showCloseBtn="false">
            <template #title>
                <h2 class="modal-title h5 fw-bold">{{ __('message.auto_renewal') }}</h2>
            </template>
            <template #fields>
                <AppAlert componentName="auto-renew-modal" />
                <DynamicSelect
                    name="gateway"
                    :label="__('message.select_payment')"
                    :elements="gatewayOptions"
                    :value="gatewayOptions.find(g => g.id === selectedGateway) ?? null"
                    :onChange="(v) => selectedGateway = v?.id ?? ''"
                    :clearable="false"
                    :required="true"
                />
                <button v-if="offerRenewWithOptIn" type="button" class="btn btn-sm btn-outline-primary mt-3"
                        @click="closeRenewalModal(); renewWithOptIn = true; showRenewModal = true">
                    {{ __('message.auto_renewal_renew_and_turn_on') }}
                </button>
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeRenewalModal" />
                <action-button action="confirm" icon="fas fa-toggle-on"
                               :label="renewalModalMode === 'change' ? __('message.auto_renewal_continue') : __('message.enable')"
                               :loading="renewalBusy"
                               @click="renewalModalMode === 'change' && selectedGateway ? startV2('payment-method', { gateway: selectedGateway }) : enableAutoRenewal()" />
            </template>
        </Modal>

        <!-- ── Stripe card modal for renewal ──────────────────── -->
        <Modal :showModal="showStripeRenewalModal" :onClose="closeStripeRenewalModal" :showCloseBtn="false" :showControls="false" classname="modal-md">
            <template #title>
                <div class="d-flex align-items-center justify-content-between w-100 me-3">
                    <h2 class="modal-title h5 fw-bold mb-0">{{ __('message.enter_card_details') }}</h2>
                    <div class="d-flex gap-1">
                        <img :src="`${baseUrl}/images/logo/cards/visa.svg`" width="30" alt="Visa" height="20">
                        <img :src="`${baseUrl}/images/logo/cards/mastercard.svg`" width="30" alt="Mastercard" height="20">
                        <img :src="`${baseUrl}/images/logo/cards/amex.svg`" width="30" alt="American Express" height="20">
                    </div>
                </div>
            </template>
            <template #fields>
                <div class="px-2 pb-3">
                    <AppAlert componentName="stripe-renewal-modal" />

                    <div class="mb-4">
                        <label for="renewal-card-number" class="form-label mb-1" @click="renewalCard.focus('number')">{{ __('message.card_number') }}</label>
                        <div id="renewal-card-number" class="form-control h-auto py-3" :class="{ 'is-invalid': renewalCardErrors.number }"></div>
                        <div v-if="renewalCardErrors.number" class="invalid-feedback d-block">{{ renewalCardErrors.number }}</div>
                    </div>

                    <div class="row g-3 mb-4">
                        <div class="col-6">
                            <label for="renewal-card-expiry" class="form-label mb-1" @click="renewalCard.focus('expiry')">{{ __('message.expiry_date') }}</label>
                            <div id="renewal-card-expiry" class="form-control h-auto py-3" :class="{ 'is-invalid': renewalCardErrors.expiry }"></div>
                            <div v-if="renewalCardErrors.expiry" class="invalid-feedback d-block">{{ renewalCardErrors.expiry }}</div>
                        </div>
                        <div class="col-6">
                            <label for="renewal-card-cvc" class="form-label mb-1" @click="renewalCard.focus('cvc')">{{ __('message.cvc') }}</label>
                            <div id="renewal-card-cvc" class="form-control h-auto py-3" :class="{ 'is-invalid': renewalCardErrors.cvc }"></div>
                            <div v-if="renewalCardErrors.cvc" class="invalid-feedback d-block">{{ renewalCardErrors.cvc }}</div>
                        </div>
                    </div>

                    <p class="text-muted text-2 mb-3">{{ __('message.auto_renewal_card_saved_note') }}</p>

                    <button type="button" class="btn btn-primary w-100 py-2 fw-bold text-uppercase"
                            :disabled="stripeRenewalBusy" @click="payRenewalStripe">
                        <span v-if="stripeRenewalBusy" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
                        {{ stripeRenewalBusy ? __('message.please_wait') : __('message.auto_renewal_save_card') }}
                    </button>
                </div>
            </template>
        </Modal>

        <!-- ── Reissue License confirmation ───────────────────────── -->
        <Modal :showModal="showReissueModal" :onClose="() => showReissueModal = false" :showCloseBtn="false">
            <template #title>
                <h2 class="modal-title h5 fw-bold">{{ __('message.are_you_sure') }}</h2>
            </template>
            <template #fields>
                <p class="mb-0">{{ __('message.reissuing_license') }}</p>
            </template>
            <template #controls>
                <action-button action="cancel" @click="showReissueModal = false" />
                <action-button action="confirm" icon="fas fa-id-card-alt"
                               :label="__('message.reissue_license')"
                               :loading="reissuing"
                               @click="reissueLicense" />
            </template>
        </Modal>

        <!-- ── Remove one installation ─────────────────────────── -->
        <Modal :showModal="!!removingInstall" :onClose="() => (removingInstall = null)" :showCloseBtn="false">
            <template #title><h2 class="modal-title h5 fw-bold">{{ __('message.order_install_remove_title') }}</h2></template>
            <template #fields>
                <p class="mb-0">{{ __('message.order_install_remove_body', { host: removingInstall?.domain || removingInstall?.ip || '' }) }}</p>
            </template>
            <template #controls>
                <action-button action="cancel" @click="removingInstall = null" />
                <action-button action="confirm" :label="__('message.order_install_remove')" :loading="removeBusy" @click="removeInstall" />
            </template>
        </Modal>

        <!-- ── Disable Auto-Renewal confirmation ─────────────────── -->
        <Modal :showModal="showDisableRenewalModal" :onClose="closeDisableRenewalModal" :showCloseBtn="false">
            <template #title>
                <h2 class="modal-title h5 fw-bold">{{ __('message.disable_auto_renewal') }}</h2>
            </template>
            <template #fields>
                <p class="mb-0">{{ __('message.disable_auto_renewal_confirm') }}</p>
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeDisableRenewalModal" />
                <action-button action="delete" icon="fas fa-toggle-off"
                               :label="__('message.disable')"
                               :loading="renewalBusy"
                               @click="confirmDisableRenewal" />
            </template>
        </Modal>

        <!-- ── Bind license (domain + machine ID) before first download ── -->
        <Modal :showModal="showBindingModal" :onClose="closeBindingModal" :showCloseBtn="false">
            <template #title>
                <h2 class="modal-title h5 fw-bold">{{ __('message.localized_license') }}</h2>
            </template>
            <template #fields>
                <AppAlert componentName="license-binding-modal" />
                <p class="text-muted mb-3">{{ __('message.activation_code_tooltip') }}</p>
                <ClientField type="textarea" :rows="4" name="bindingActivationCode" required
                             :label="__('message.activation_code')"
                             v-model="bindingForm.activationCode"
                             :placeholder="__('message.enter_activation_code')" autocomplete="off" :spellcheck="false" />
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeBindingModal" />
                <action-button action="confirm"
                               :label="__('message.save_and_download')"
                               :loading="bindingBusy"
                               @click="submitBinding" />
            </template>
        </Modal>

        <!-- ── Pick which license file to download (main product + entitled add-ons) ── -->
        <Modal :showModal="showDownloadModal" :onClose="closeDownloadModal" :showCloseBtn="false" classname="modal-dialog-scrollable download-license-modal">
            <template #title>
                <h2 class="modal-title h5 fw-bold">{{ __('message.localized_license') }}</h2>
            </template>
            <template #fields>
                <div class="download-section-label">{{ __('message.product') }}</div>
                <ul class="list-group mb-3">
                    <li class="list-group-item d-flex align-items-center justify-content-between">
                        <span class="min-w-0 text-break">{{ order?.product_name || __('message.product') }}</span>
                        <button type="button" class="btn btn-light btn-sm table_btn" :aria-label="`${__('message.download')} – ${order?.product_name || __('message.product')}`" @click="selectDownload(null)">
                            <i class="fas fa-download" aria-hidden="true"></i>
                        </button>
                    </li>
                </ul>

                <template v-if="pluginLicenses.length">
                    <div class="download-section-label">{{ __('message.addons') }}</div>
                    <ul class="list-group">
                        <li
                            v-for="plugin in pluginLicenses"
                            :key="plugin.id"
                            class="list-group-item d-flex align-items-center justify-content-between"
                        >
                            <span class="min-w-0 text-break">{{ plugin.name }}</span>
                            <button type="button" class="btn btn-light btn-sm table_btn" :aria-label="`${__('message.download')} – ${plugin.name}`" @click="selectDownload(plugin.id)">
                                <i class="fas fa-download" aria-hidden="true"></i>
                            </button>
                        </li>
                    </ul>
                </template>
            </template>
            <template #controls>
                <action-button action="close" @click="closeDownloadModal" />
            </template>
        </Modal>

        <!-- ── Renew Order modal (shared with the orders list page) ── -->
        <RenewModal v-model:show="showRenewModal" :order="order" :autoRenewOptIn="renewWithOptIn" @update:show="v => { if (!v) renewWithOptIn = false }" />

        </template>
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, reactive, computed, watch, nextTick } from 'vue'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'
import { useAlertStore } from '@/core/stores/alert'
import { useLoaderStore } from '@/core/stores/loader'
import Modal from '@/themes/porto/components/common/Modal.vue'
import AppAlert from '@/components/Reusable/Alert.vue'
import RenewModal from './components/RenewModal.vue'
import WhatsappPanel from './components/WhatsappPanel.vue'
import ExtrasPanel from './components/ExtrasPanel.vue'
import BuyExtraModal from './components/BuyExtraModal.vue'
import { extraPrice } from './components/extraPrice.js'
import DeployWizard from './components/DeployWizard.vue'
import DownloadModal from './components/DownloadModal.vue'
import RowMenu from './components/RowMenu.vue'
import EndDate from './components/EndDate.vue'
import { useDownload } from '@/core/composables/useDownload'
import { useDateTime } from '@/core/composables/useDateTime'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useStripeCard, loadScript } from '@/core/composables/useStripeCard'

const { formatDate } = useDateTime()
const baseUrl = useBaseUrl()
const el      = document.getElementById('app-client')
const userId  = el?.dataset?.userId  ?? ''

const route   = useRoute()
const router  = useRouter()
// Reactive, not a one-time snapshot — the SPA reuses this component instance
// when navigating from one order's page straight to another's (e.g. the
// termination notice's "replaces order #X" link), so a plain `const` here
// would freeze on whichever order loaded first and never update.
const orderId = computed(() => route.params.id)

const loading   = ref(true)
const copied    = ref(false)
const copyFailed = ref(false)
const copyStatus = computed(() => copied.value ? __('message.copied') : copyFailed.value ? __('message.copy_failed') : '')
const activeTab = ref('')
const order     = ref(null)

// What was bought decides what the page shows: self_hosted (license + servers), cloud (we host it)
// or service (no license at all — the random serial_key on such orders is never shown).
const KIND = {
    self_hosted: { icon: 'fas fa-server', label: 'message.order_type_self_hosted', hint: 'message.order_kind_self_hosted_hint' },
    cloud:       { icon: 'fas fa-cloud', label: 'message.order_type_cloud', hint: 'message.order_kind_cloud_hint' },
    service:     { icon: 'fas fa-handshake', label: 'message.order_type_service', hint: 'message.order_kind_service_hint' },
}
const kind   = computed(() => KIND[order.value?.kind] ? order.value.kind : (order.value?.is_cloud ? 'cloud' : 'self_hosted'))
const hasKey = computed(() => !!order.value?.serial_key && order.value?.status !== 'Terminated' && !order.value?.license_missing)
// Servers allowed by the license (0 = unlimited → no bar).
const installLimit = computed(() => Number(order.value?.install_limit) || 0)   // 0 = no limit
// Up to this many allowed spots are drawn as segments; past that the words say it.
const SLOT_SEGMENTS = 10
const installsUsed = computed(() => order.value?.installations?.length ?? 0)
const installLeft = computed(() => {
    if (!installLimit.value) return __('message.order_install_no_limit')
    const left = installLimit.value - installsUsed.value
    return left > 0 ? __('message.order_install_left', { count: left }) : __('message.order_install_none_left')
})
// The cloud domain is stored without a scheme.
const cloudUrl = computed(() => {
    const d = cloud.value?.installation_path ?? ''
    return /^https?:\/\//.test(d) ? d : `https://${d}`
})
const INCLUDED_SHOWN = 8
// The product download popup (versions), opened from the header.
const productDownload = ref(null)
// The header image, until it fails to load (then the kind icon); reset for each order.
const imageFailed = ref(false)
const showImage   = computed(() => !!order.value?.product_image && !imageFailed.value)
watch(() => order.value?.product_image, () => (imageFailed.value = false))

// Add-ons: loaded once per order; they feed the overview (plan rows, upsell), Features and Add-ons.
const extras        = ref([])
const extrasLoading = ref(false)
const buyingExtra   = ref(null)
const UPSELL_SHOWN  = 3
async function loadExtras() {
    if (!order.value?.has_extras) {
        extras.value = []
        return
    }
    const id = orderId.value
    extrasLoading.value = true
    try {
        const list = (await http.get(`/my-order/${id}/extras`)).data?.data?.extras ?? []
        if (id === orderId.value) extras.value = list
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        extrasLoading.value = false
    }
}
const extrasByCode    = computed(() => new Map(extras.value.map(e => [e.code, e])))
const extraFor        = item => extrasByCode.value.get(item.code) ?? null
const extrasAvailable = computed(() => extras.value.filter(e => !e.quantity && e.can_buy))
// Not owned and blocked only for now (renew first…): shown greyed with the server's reason. Never-buyable ones stay hidden.
const extrasLocked    = computed(() => (extrasAvailable.value.length ? [] : extras.value.filter(e => !e.quantity && e.can_buy_later)))
// On/off features they could buy that the plan doesn't have.
const notInPlan       = computed(() => [...extrasAvailable.value, ...extrasLocked.value].filter(e => e.type === 'boolean'))

// The menu's sections, in order (each when it applies). Overview opens first.
const tabs = computed(() => {
    const o = order.value
    if (!o) return []
    const live = o.status !== 'Terminated'
    return [
        { id: 'overview', icon: 'fas fa-th-large', label: __('message.order_overview'), count: null },
        live && { id: 'features', icon: 'fas fa-sliders-h', label: __('message.order_features_plugins'), count: orderFeatures.value.length || null },
        live && o.has_extras && { id: 'extras', icon: 'fas fa-puzzle-piece', label: __('message.addons'), count: addonCount.value || null,
            hint: extrasAvailable.value.length ? __('message.order_addons_available', { count: extrasAvailable.value.length }) : null },
        live && kind.value === 'self_hosted' && hasKey.value && { id: 'installations', icon: 'fas fa-server', label: __('message.order_installations'), count: o.installations_count ?? null },
        { id: 'billing', icon: 'fas fa-receipt', label: __('message.order_invoices_receipts'), count: o.invoices_count || null },
        live && o.can_deploy && o.has_deployable_uploads && { id: 'deploy', icon: 'fas fa-rocket', label: __('message.deploy'), count: null },
        live && o.whatsapp_enabled && { id: 'whatsapp', icon: 'fab fa-whatsapp', label: __('message.order_whatsapp'), count: null },
    ].filter(Boolean)
})

// Old links (?tab=invoice, ?tab=license…) open where that content now lives.
const OLD_TABS = { invoice: 'billing', receipt: 'billing', license: 'overview', 'auto-renew': 'overview', cloud: 'overview', users: '' }
function pickTab(wanted) {
    const id = OLD_TABS[wanted] ?? wanted
    return tabs.value.some(t => t.id === id) ? id : (tabs.value[0]?.id ?? '')
}

function openTab(id) {
    activeTab.value = id
}

const TAB_KEYS = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }
function onTabKey(e) {
    const ids = tabs.value.map(t => t.id)
    const i = ids.indexOf(activeTab.value)
    let next = null
    if (e.key in TAB_KEYS) next = ids[(i + TAB_KEYS[e.key] + ids.length) % ids.length]
    else if (e.key === 'Home') next = ids[0]
    else if (e.key === 'End') next = ids.at(-1)
    if (!next) return
    e.preventDefault()
    openTab(next)
    nextTick(() => document.getElementById(`tab-${next}`)?.focus())
}

// Mirror the open tab in ?tab= so reload/back/share land on it (the first tab = no param).
watch(activeTab, (tab) => {
    if (!tab || (route.query.tab || tabs.value[0]?.id) === tab) return
    const { tab: _omit, ...query } = route.query
    router.replace({ query: tab === tabs.value[0]?.id ? query : { ...query, tab } })
})

// Header pill: active / expired / terminated, decided by the server.
const statusTone = computed(() => ({ active: 'good', expired: 'warn', terminated: 'bad' }[order.value?.state] ?? 'muted'))
const statusText = computed(() => __(`message.order_state_${order.value?.state ?? 'active'}`))

// Why there's no Renew button.
const renewUnavailable = computed(() => {
    const o = order.value
    if (o?.is_cloud_deleted) return __('message.cloud_instance_deleted_no_renew')
    if (o && !o.license_ends_at) return __('message.order_perpetual_no_renewal')
    return __('message.order_renew_unavailable')
})

// Features tab: a filter, and each category folded to its first few until opened.
const featureSearch = ref('')
const openGroups    = reactive({})
const featureGroups = computed(() => groupByCategory(orderFeatures.value.filter(i => i.type === 'boolean' && matchesSearch(i))))
const matchesSearch = i => {
    const q = featureSearch.value.trim().toLowerCase()
    return !q || [i.label, i.category, i.description].some(t => String(t ?? '').toLowerCase().includes(q))
}
const limitsShown = computed(() => featureLimits.value.filter(matchesSearch))
// Every feature the order has (on/off ones and limits), for the Features tab.
const orderFeatures = computed(() => includedEntitlements.value)
const featureSummary = computed(() => {
    const count = source => orderFeatures.value.filter(i => i.source === source).length
    return [
        __('message.order_features_count', { count: orderFeatures.value.length }),
        count('addon') && __('message.order_addons_count', { count: count('addon') }),
        count('trial') && __('message.order_trials_count', { count: count('trial') }),
    ].filter(Boolean).join(', ')
})
const PLUGINS = 'Plugins'
// A limit or choice reads as its value; an empty number is unlimited. On/off features have none.
const featureValue = item => (item.type === 'boolean' ? null
    : item.type === 'number' && item.value === null ? __('message.unlimited')
    : String(item.value))
const sourceChip = item => ({
    addon: { text: __('message.order_feature_addon'), cls: 'bg-info' },
    trial: { text: __('message.order_feature_trial_until', { date: formatDate(item.until) }), cls: 'bg-primary' },
    gift:  { text: __('message.order_feature_given'), cls: 'bg-success' },
}[item.source] ?? { text: __('message.order_feature_in_plan'), cls: 'bg-light text-dark border' })
const groupShown = group => (featureSearch.value || openGroups[group.name] ? group.items : group.items.slice(0, FEATURES_SHOWN))

// Only what the customer has: features that are on, and every limit/choice with a value.
const includedEntitlements = computed(() => (order.value?.entitlements ?? [])
    .filter(e => (e.type === 'boolean' ? e.value : e.type === 'number' || (e.value !== null && e.value !== '')))) // a number's null is unlimited
// Limits (agents, storage…) read as chips on the overview; the Features tab folds each category after a few.
const FEATURES_SHOWN = 12
const featureLimits   = computed(() => includedEntitlements.value.filter(e => e.type !== 'boolean'))
// The on/off features grouped by category (no category = Features), in the order they come.
const groupByCategory = list => [...list.reduce((m, i) => {
    const name = i.category || __('message.features')
    return m.set(name, [...(m.get(name) ?? []), i])
}, new Map())].map(([name, items]) => ({ name, items }))
// How many add-ons the order has (bought features or extra units).
const addonCount = computed(() => (order.value?.entitlements ?? []).filter(e => e.bought).length)
const invoicesUrl      = computed(() => `/get-my-invoices/${orderId.value}/${userId}`)
const paymentsUrl      = computed(() => `/get-my-payment-client/${orderId.value}/${userId}`)



const invoiceColumns = ['number', 'type', 'date', 'grand_total', 'status', 'action']
const invoiceOptions = reactive({
    toolbarPager: true,
    headings: {
        number:      () => __('message.invoice_no'),
        type:        () => __('message.type'),
        date:        () => __('message.date'),
        grand_total: () => __('message.grand_total'),
        status:      () => __('message.status'),
        action:      () => '', // the ⋯ menu names itself, like the invoice list
    },
    // Static widths (client.css "Column widths"); the invoice number takes what's left
    columnsClasses: { type: 'col-type', date: 'col-date', grand_total: 'col-amount', status: 'col-status', action: 'col-menu' },
    sortable:   ['number', 'date'],
    filterable: true,
    liveSearch: true,
    searchPlaceholder: __('message.search_invoices'),
})

const paymentColumns = ['invoice_number', 'amount', 'payment_method', 'payment_status', 'created_at']
const paymentOptions = reactive({
    toolbarPager: true,
    headings: {
        invoice_number: () => __('message.invoice_no'),
        amount:         () => __('message.total'),
        payment_method: () => __('message.method'),
        payment_status: () => __('message.status'),
        created_at:     () => __('message.payment_date'),
    },
    columnsClasses: { amount: 'col-amount', payment_method: 'col-type', payment_status: 'col-status', created_at: 'col-date-lg' },
    sortable:   ['payment_status', 'created_at'],
    filterable: true,
    liveSearch: true,
})

/* ── Cloud settings state ─────────────────────────────────── */
const cloud        = ref(null)
const cloudLoading = ref(false)
const cloudLoaded  = ref(false)

const showDomainModal = ref(false)
const showPlanModal   = ref(false)

const domainForm = reactive({ newDomain: '' })
const planForm   = reactive({ planId: '' })

function onPlanChange(v) {
    planForm.planId = v?.id ?? ''
    fetchPlanCost()
}

const planCost  = ref(null)

// Money fields from the backend are currency-formatted for display (e.g.
// "3,000.00") — strip thousands separators before treating them as numbers.
function toNumber(v) {
    return parseFloat(String(v ?? '').replace(/,/g, '')) || 0
}

// planCost.credit_applied (backend-formatted) is the old plan's remaining
// value actually going toward this purchase; planCost.discount is the
// leftover beyond that, banked as credit for later (see below).
// Set only when the old plan was worth more than the new one costs — the
// difference doesn't just vanish, it's added to the account as credit.
const planFutureCredit = computed(() => planCost.value ? toNumber(planCost.value.discount) : 0)

const domainBusy = ref(false)
const planBusy   = ref(false)

const alertStore = useAlertStore()
const loaderStore = useLoaderStore()

const showCloudTab      = computed(() => !!order.value?.can_manage_cloud)
// While v2 auto-renewal is live the order can't be renewed by hand, but the tab must stay to manage it.
const showAutoRenewTab  = computed(() => !!order.value?.autorenewal_enabled && (!!order.value?.can_renew || !!order.value?.auto_renewal?.state_label))

/* ── Auto Renewal ─────────────────────────────────────────── */
const showRenewalModal = ref(false)
const renewalBusy      = ref(false)
const selectedGateway  = ref('')

// The click is prevented so the native checkbox never flips on its own —
// enabling needs a gateway pick + the gateway's approval, disabling needs
// confirmation, so the switch only visually moves once order.is_subscribed
// itself changes (on modal success), not just because it was clicked.
function onAutoRenewToggleClick() {
    if (order.value?.is_subscribed) {
        showDisableRenewalModal.value = true
    } else {
        renewalModalMode.value = 'enable'
        showRenewalModal.value = true
    }
}

/* ── Auto renewal: one approval, made when it is turned on ─ */
const ar                  = computed(() => order.value?.auto_renewal ?? null)
const AR_CHIP             = { active: 'bg-success', setting_up: 'bg-primary', action_required: 'bg-danger', past_due: 'bg-danger' }
const renewalModalMode    = ref('enable')   // 'enable' | 'change'
const offerRenewWithOptIn = ref(false)
const renewWithOptIn      = ref(false)
let v2Action              = null            // 'enable' | 'payment-method' while an approval is open

function openChangeMethod() {
    renewalModalMode.value = 'change'
    selectedGateway.value  = ar.value?.gateway ?? ''
    showRenewalModal.value = true
}

function applySummary(summary) {
    if (!summary) return
    order.value.auto_renewal  = summary
    order.value.is_subscribed = !['cancelled', 'inactive'].includes(summary.state)
}

async function startV2(action, body) {
    renewalBusy.value = true
    try {
        const { data } = await http.post(`/auto-renewal/${orderId.value}/${action}`, body)
        applySummary(data.data?.auto_renewal)
        closeRenewalModal()
        const approval = data.data?.approval
        v2Action = action
        if (!approval) return
        if (approval.type === 'stripe_setup_intent') {
            await openSetupStripeModal(approval.client_config)
        } else if (approval.type === 'razorpay_subscription') {
            await openRenewalRazorpayPopup({ ...approval.client_config, subscription_id: approval.reference })
        } else if (approval.url) {
            globalThis.location.href = approval.url
        }
    } catch (e) {
        offerRenewWithOptIn.value = e?.response?.status === 422 && action === 'enable'
        alertStore.setAlert({ message: e?.response?.data?.message ?? __('message.something_went_wrong'), type: 'danger', component_name: 'auto-renew-modal' })
        showRenewalModal.value = true
    } finally {
        renewalBusy.value = false
    }
}

async function finalizeV2(body) {
    loaderStore.startLoader('renewal-verify')
    try {
        const url = v2Action === 'payment-method' ? 'payment-method/confirm' : 'confirm'
        const res = await http.post(`/auto-renewal/${orderId.value}/${url}`, body)
        applySummary(res.data?.data?.auto_renewal)
        closeStripeRenewalModal()
        alertStore.setAlert({ message: __(v2Action === 'payment-method' ? 'message.auto_renewal_method_changed' : 'message.auto_renewal_turned_on'), type: 'success', component_name: 'client-page' })
    } catch (e) {
        closeStripeRenewalModal()
        errorHandler(e, 'client-page')
    } finally {
        v2Action = null
        stripeRenewalBusy.value = false
        loaderStore.stopLoader('renewal-verify')
    }
}

async function openSetupStripeModal(config) {
    renewalClientSecret = config.client_secret
    await renewalCard.load(config.publishable_key)
    alertStore.unsetAlert()
    showStripeRenewalModal.value = true

    await new Promise(r => setTimeout(r, 100))
    renewalCard.mount('renewal-card')
}

const gatewayOptions = computed(() => {
    const active = (order.value?.available_gateways ?? []).map(g => g.toLowerCase())
    const all = [
        { id: 'stripe',   name: __('message.stripe') },
        { id: 'razorpay', name: __('message.razorpay') },
    ]
    return active.length ? all.filter(g => active.includes(g.id)) : all
})

// Stripe card renewal state
const showStripeRenewalModal = ref(false)
const stripeRenewalBusy      = ref(false)
const renewalCard            = useStripeCard()
const renewalCardErrors      = renewalCard.errors

function closeRenewalModal() {
    alertStore.unsetAlert()
    showRenewalModal.value    = false
    selectedGateway.value     = ''
    offerRenewWithOptIn.value = false
}

function closeStripeRenewalModal() {
    alertStore.unsetAlert()
    showStripeRenewalModal.value = false
    stripeRenewalBusy.value = false
}

const showDisableRenewalModal = ref(false)

function closeDisableRenewalModal() {
    showDisableRenewalModal.value = false
}

async function confirmDisableRenewal() {
    renewalBusy.value = true
    closeDisableRenewalModal()
    try {
        const res = await http.post(`/auto-renewal/${orderId.value}/disable`)
        order.value.is_subscribed = false
        order.value.auto_renewal  = { ...ar.value, state: 'cancelled', state_label: null, can_change_payment_method: false }
        successHandler(res, 'client-page')
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        renewalBusy.value = false
    }
}

function enableAutoRenewal() {
    if (!selectedGateway.value) return missing(__('message.choose_gateway_first'), 'auto-renew-modal')
    return startV2('enable', { gateway: selectedGateway.value })
}

async function openRenewalRazorpayPopup(config) {
    await loadScript('https://checkout.razorpay.com/v1/checkout.js')
    // Opens against the already-created subscription: the customer authorizes the mandate here.
    const options = { ...config }
    options.handler = (response) => finalizeV2({
        razorpay_subscription_id: response.razorpay_subscription_id,
        razorpay_payment_id:      response.razorpay_payment_id,
        razorpay_signature:       response.razorpay_signature,
    })
    options.modal = { ondismiss: () => { renewalBusy.value = false } }
    new globalThis.Razorpay(options).open()
}

let renewalClientSecret = null

// Save the card on the subscription's SetupIntent (one 3DS prompt at most), no charge now.
async function payRenewalStripe() {
    if (renewalCard.validate()) return

    stripeRenewalBusy.value = true
    alertStore.unsetAlert()
    try {
        const { setupIntent, error } = await renewalCard.confirmSetup(renewalClientSecret, {
            name: order.value?.client_name ?? undefined, email: order.value?.client_email ?? undefined,
        })
        const done = setupIntent?.status === 'succeeded' || error?.setup_intent?.status === 'succeeded'
        if (done) return finalizeV2({ setup_intent: setupIntent?.id ?? error.setup_intent.id })
        closeStripeRenewalModal()
        alertStore.setAlert({ message: error?.message ?? __('message.err_msg'), type: 'danger', component_name: 'client-page' })
    } catch (e) {
        closeStripeRenewalModal()
        errorHandler(e, 'client-page')
    } finally {
        stripeRenewalBusy.value = false
    }
}

const { downloadFile } = useDownload('client-page')
function invoiceMenu(row) {
    return [
        { label: __('message.view'), icon: 'far fa-eye', to: '/my-invoice/' + row.id },
        { label: __('message.download_pdf'), icon: 'fas fa-download',
          action: () => downloadFile(`${baseUrl}/pdf?invoiceid=${row.id}`, `${__('message.invoice')} #${row.number ?? ''}`) },
    ]
}

// Invoice and payment statuses use the same pills as the invoice list
function billTone(status) {
    const s = (status ?? '').toLowerCase()
    if (s === 'paid' || s === 'success') return 'good'
    if (['pending', 'unpaid', 'partially paid'].includes(s)) return 'warn'
    if (['cancelled', 'overdue', 'failed'].includes(s)) return 'bad'
    return 'muted'
}

async function copyLicense() {
    const code = order.value?.serial_key
    if (!code) return
    try {
        await navigator.clipboard.writeText(code)
        copied.value = true
        setTimeout(() => { copied.value = false }, 2000)
    } catch {
        // No clipboard (e.g. plain http): say so, so the user knows to copy it by hand
        copyFailed.value = true
        setTimeout(() => { copyFailed.value = false }, 4000)
    }
}

/* ── Reissue license ──────────────────────────────────────── */
const reissuing  = ref(false)

const showReissueModal = ref(false)

async function reissueLicense() {
    if (reissuing.value) return
    reissuing.value = true
    try {
        const res = await http.patch(`/reissue-license`, { id: orderId.value })
        alertStore.setAlert({
            message: res.data?.message ?? __('message.license_reissued'),
            type: 'success',
            component_name: 'client-page',
        })
        // Reissuing frees every installation.
        order.value = { ...order.value, installations: [], installations_count: 0 }
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        reissuing.value = false
        showReissueModal.value = false
    }
}

/* ── Remove one installation (frees its spot) ─────────────── */
const removingInstall = ref(null)
const removeBusy      = ref(false)
async function removeInstall() {
    const inst = removingInstall.value
    removeBusy.value = true
    try {
        const res = await http.delete(`/my-order/${orderId.value}/installations/${inst.id}`)
        successHandler(res, 'client-page')
        const left = (order.value.installations ?? []).filter(i => i.id !== inst.id)
        order.value = { ...order.value, installations: left, installations_count: left.length }
        removingInstall.value = null
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        removeBusy.value = false
    }
}

/* ── License binding (domain + machine ID) before first download ─── */
const showBindingModal = ref(false)
const bindingBusy      = ref(false)
const bindingForm      = reactive({ activationCode: '' })
const pluginLicenses   = ref([])
// null = main product's license file; otherwise the plugin product_id whose
// download triggered the binding modal, so it resumes the right one after.
const pendingDownloadProductId = ref(null)

// The activation code is "FLC1." + base64url(JSON {domain, machine_id, ...}); decoded only to
// refresh the bound state locally — billing re-validates and decodes it itself.
function decodeActivationCode(code) {
    try { return JSON.parse(atob(code.trim().slice(5).replace(/-/g, '+').replace(/_/g, '/'))) } catch { return {} }
}

function isLicenseBound() {
    // Binding stores either a domain OR an IP (LicenseService::parseIpAndDomain
    // puts an IP address in license_ip, not license_domain) — a domain-only
    // check wrongly says "not bound" for anyone who bound with an IP.
    return !!((order.value?.license_domain || order.value?.license_ip) && order.value?.license_machine_id)
}

function triggerDownload(productId = null) {
    const suffix = productId ? `&productId=${productId}` : ''
    window.location.href = `${baseUrl}/downloadLicenseFile?orderNo=${order.value.number}${suffix}`
}

function requestDownload(productId = null) {
    if (isLicenseBound()) {
        triggerDownload(productId)
        return
    }
    pendingDownloadProductId.value = productId
    bindingForm.activationCode = ''
    alertStore.unsetAlert()
    showBindingModal.value = true
}

/* ── Pick which license file to download (main product + entitled add-ons) ── */
const showDownloadModal = ref(false)

function handleDownloadClick() {
    showDownloadModal.value = true
}

function closeDownloadModal() {
    showDownloadModal.value = false
}

function selectDownload(productId) {
    // Only hide the picker if binding is about to be needed - otherwise its
    // overlay would sit on top of the binding modal. It's restored in
    // submitBinding() once binding's done. If already bound, leave it open
    // so multiple items can be downloaded without reopening it each time.
    if (!isLicenseBound()) {
        showDownloadModal.value = false
    }
    requestDownload(productId)
}

async function loadPluginLicenses() {
    if (!order.value?.number || !order.value?.can_use_license_file) return
    try {
        const res = await http.get(`/LocalizedLicense/${order.value.number}/plugins`)
        pluginLicenses.value = res.data?.data ?? res.data ?? []
    } catch (e) {
        pluginLicenses.value = []
    }
}

function closeBindingModal() {
    showBindingModal.value = false
    alertStore.unsetAlert()
}

async function submitBinding() {
    if (bindingBusy.value) return
    if (!bindingForm.activationCode) return missing(__('message.activation_code_required'), 'license-binding-modal')
    bindingBusy.value = true
    try {
        const res = await http.post('/license-binding', {
            orderNo: order.value.number,
            activation_code: bindingForm.activationCode.trim(),
        })
        const bound = decodeActivationCode(bindingForm.activationCode)
        order.value.license_domain     = bound.domain
        order.value.license_machine_id = bound.machine_id
        closeBindingModal()
        successHandler(res, 'client-page')
        triggerDownload(pendingDownloadProductId.value)
        showDownloadModal.value = true
    } catch (e) {
        errorHandler(e, 'license-binding-modal')
    } finally {
        bindingBusy.value = false
    }
}

/* ── Renew order (shared modal) ───────────────────────────── */
const showRenewModal = ref(false)

/* ── Cloud settings: lazy load on first tab open ──────────── */
async function loadCloud() {
    if (cloudLoaded.value) return
    cloudLoading.value = true
    try {
        const res = await http.get(`/get-cloud-settings/${orderId.value}`)
        cloud.value = res.data?.data ?? null
        cloudLoaded.value = true
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        cloudLoading.value = false
    }
}

/* ── Change domain ────────────────────────────────────────── */
function openDomainModal() {
    domainForm.newDomain = ''
    domainError.value = ''
    showDomainModal.value = true
}
function closeDomainModal() { showDomainModal.value = false; alertStore.unsetAlert() }

// Buttons stay enabled; an empty field gets a message instead of a dead button
const domainError = ref('')
const missing = (message, component) => alertStore.setAlert({ type: 'danger', message, component_name: component })

async function submitDomain() {
    if (!cloud.value || domainBusy.value) return
    if (!domainForm.newDomain) { domainError.value = __('message.domain_required'); return }
    domainBusy.value = true
    try {
        // The server takes the current domain, license and product from the order itself.
        const res = await http.post(`/change/domain`, {
            newDomain: domainForm.newDomain,
            order_id:  cloud.value.order_id,
        })
        cloud.value.installation_path = domainForm.newDomain
        // Close first: closing clears alerts, which would wipe the success message.
        closeDomainModal()
        successHandler(res, 'client-page')
    } catch (e) {
        errorHandler(e, 'domain-modal')
    } finally {
        domainBusy.value = false
    }
}

/* ── Upgrade / downgrade plan ─────────────────────────────── */
function openPlanModal() {
    planForm.planId = ''
    planCost.value  = null
    showPlanModal.value = true
}
function closePlanModal() { showPlanModal.value = false; alertStore.unsetAlert() }

async function fetchPlanCost() {
    if (!cloud.value || !planForm.planId) { planCost.value = null; return }
    try {
        const res = await http.post(`/get-cloud-upgrade-cost`, {
            plan:    planForm.planId,
            orderId: cloud.value.order_id,
        })
        // raw (un-wrapped) array response
        planCost.value = res.data ?? null
    } catch (e) {
        planCost.value = null
        errorHandler(e, 'plan-modal')
    }
}

async function submitPlan() {
    if (!cloud.value || planBusy.value) return
    if (!planForm.planId) return missing(__('message.choose_plan_first'), 'plan-modal')
    planBusy.value = true
    try {
        const res = await http.post(`/upgradeDowngradeCloud`, {
            id:      planForm.planId,
            userId:  userId,
            orderId: cloud.value.order_id,
        })
        const invoiceId = res.data?.data?.invoice_id
        if (invoiceId) router.push({ path: '/checkout', query: { invoice: invoiceId } })
    } catch (e) {
        errorHandler(e, 'plan-modal')
    } finally {
        planBusy.value = false
    }
}

// Re-runs whenever orderId changes — including navigating from one order's
// page straight to another's (e.g. the termination notice's "replaces order
// #X" link) — since Vue Router reuses this component instance rather than
// remounting it for a same-route param change.
// Switching orders quickly: only the newest load may fill the page.
let loadSeq = 0
watch(orderId, async () => {
    // Navigating away (e.g. back to /my-orders) clears the param before this page unmounts.
    if (!orderId.value) return
    const seq = ++loadSeq
    loading.value = true
    pluginLicenses.value = [] // the previous order's
    // Cloud tab data belongs to whichever order was open before — drop it so
    // openCloudTab() re-fetches for the new order instead of reusing it.
    cloud.value = null
    cloudLoaded.value = false
    try {
        const res = await http.get(`/get-my-order/${orderId.value}`)
        if (seq !== loadSeq) return
        order.value = res.data?.data ?? null
        // Open the tab the link asks for (or the first one); the cloud card loads its settings.
        openTab(pickTab(route.query.tab))
        if (showCloudTab.value) loadCloud()
        loadExtras()
        await loadPluginLicenses()
    } catch (e) {
        if (seq === loadSeq) errorHandler(e, 'client-page')
    } finally {
        if (seq === loadSeq) loading.value = false
    }
}, { immediate: true })
</script>
