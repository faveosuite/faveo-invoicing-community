<template>
    <div class="flex flex-col gap-5">

        <!-- Loading: the page's own shape in grey (summary card, section menu, two cards); the back link above stays real -->
        <Skeleton v-if="loading" class="flex flex-col gap-5">
            <div class="client-panel-card">
                <div class="flex items-center gap-4">
                    <span class="skel skel-box size-14 !min-h-0"></span>
                    <div class="flex-1"><span class="skel mb-3" style="width: 140px"></span><span class="skel skel-xl" style="width: 40%"></span></div>
                </div>
                <div class="mt-6 grid grid-cols-2 gap-4 md:grid-cols-4">
                    <div v-for="n in 4" :key="n"><span class="skel mb-2" style="width: 50%"></span><span class="skel" style="width: 70%"></span></div>
                </div>
            </div>
            <div class="grid items-start gap-5 lg:grid-cols-[240px_minmax(0,1fr)]">
                <div class="client-panel-card hidden flex-col gap-5 !p-4 lg:flex"><span v-for="n in 5" :key="n" class="skel" style="width: 75%"></span></div>
                <div class="flex flex-col gap-5"><Skeleton card title :lines="3" /><Skeleton card title :lines="2" /></div>
            </div>
        </Skeleton>

        <p v-else-if="!order" :class="[ui.notice, ui.tone.warn]">{{ __('message.no_records_found') }}</p>

        <template v-else>

            <!-- Instance deleted (expiry cron, or by the client/admin): the order still reads
                 "Executed", so say why Renew is gone and the product no longer loads. -->
            <div v-if="order.is_cloud_deleted && order.status !== 'Terminated'" :class="[ui.notice, ui.tone.bad]">
                <strong>{{ __('message.instance_deleted') }}</strong>
                <p class="m-0 mt-1">{{ __('message.cloud_instance_deleted_no_renew') }}</p>
            </div>

            <!-- Terminated because of a plan/agent change: explain why this order stopped working
                 and point at what replaced it (someone can land here from an old link). -->
            <div v-if="order.status === 'Terminated' && order.replacement_order" :class="[ui.notice, ui.tone.warn]">
                <strong>{{ __('message.order_terminated_notice_title') }}</strong>
                <p class="m-0 mt-1">{{ __('message.order_terminated_notice_body') }}</p>
                <p class="m-0 mt-1">
                    {{ __('message.order_terminated_replacement') }}
                    <RouterLink :to="'/my-order/' + order.replacement_order.id" :class="ui.link">#{{ order.replacement_order.number }}</RouterLink>
                </p>
            </div>

            <!-- The reverse: this order exists because an older one was terminated. -->
            <div v-else-if="order.predecessor_order" :class="[ui.notice, ui.tone.info]">
                {{ __('message.order_created_from_predecessor') }}
                <RouterLink :to="'/my-order/' + order.predecessor_order.id" :class="ui.link">#{{ order.predecessor_order.number }}</RouterLink>
            </div>

            <!-- ── Header: what was bought, its state, and the main actions ── -->
            <section class="client-panel-card" aria-labelledby="order-title">
                <div class="flex flex-wrap items-start gap-4">
                    <!-- The product's own image; its kind icon when there's none or it fails to load -->
                    <div class="order-hero-icon flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-solid border-rule-soft bg-portal-tint text-xl text-portal-header" aria-hidden="true">
                        <img v-if="showImage" :src="order.product_image" alt="" width="56" height="56" class="size-full object-contain" @error="imageFailed = true">
                        <i v-else :class="KIND[kind].icon"></i>
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="mb-1 flex flex-wrap items-center gap-2">
                            <KindLabel :kind="kind" />
                            <span :class="[ui.pill, PILL[statusTone]]">{{ statusText }}</span>
                        </div>
                        <h1 id="order-title" class="m-0 text-[20px] leading-7 font-bold break-words text-ink-1">{{ order.product_name || '—' }}</h1>
                        <p class="m-0 mt-0.5 text-[13px] leading-5 text-ink-4">{{ __(KIND[kind].hint) }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button v-if="order.can_download" type="button" class="client-btn-alt" @click="productDownload = order">
                            <mat-icon icon="fas fa-download" />{{ __('message.download') }}
                        </button>
                        <button v-if="order.can_renew" type="button" class="client-btn" @click="showRenewModal = true">
                            <mat-icon icon="fas fa-sync-alt" />{{ __('message.order_renew_subscription') }}
                        </button>
                    </div>
                </div>
                <dl class="m-0 mt-4 grid grid-cols-2 gap-x-5 gap-y-3 border-0 border-t border-solid border-rule-soft pt-4 md:grid-cols-4">
                    <div>
                        <dt :class="ui.label">{{ __('message.order_number') }}</dt>
                        <dd class="m-0 font-mono text-sm text-ink-1" translate="no">#{{ order.number }}</dd>
                    </div>
                    <div>
                        <dt :class="ui.label">{{ __('message.plan') }}</dt>
                        <dd class="m-0 text-sm text-ink-1">{{ order.current_plan || '—' }}</dd>
                    </div>
                    <div>
                        <dt :class="ui.label">{{ order.is_subscribed && order.license_ends_at ? __('message.order_renews') : __('message.order_ends') }}</dt>
                        <dd class="m-0 text-sm"><EndDate :date="order.license_ends_at" /></dd>
                    </div>
                    <div>
                        <dt :class="ui.label">{{ __('message.order_ordered_on') }}</dt>
                        <dd class="m-0 text-sm text-ink-1 tabular-nums">{{ formatDate(order.order_date) }}</dd>
                    </div>
                </dl>
            </section>

            <div class="grid items-start gap-5 lg:grid-cols-[240px_minmax(0,1fr)]">
                <!-- Left: one menu for every section (a scrolling bar on phones) -->
                <!-- Tabs: one Tab stop (the open one); arrow keys / Home / End move between them -->
                <div class="client-side-nav" role="tablist" aria-orientation="vertical" :aria-label="__('message.order_sections')" @keydown="onTabKey">
                    <button v-for="t in tabs" :id="`tab-${t.id}`" :key="t.id" type="button" role="tab"
                            class="client-side-row" :class="{ 'is-active': activeTab === t.id }"
                            :tabindex="activeTab === t.id ? 0 : -1"
                            :aria-selected="activeTab === t.id" :aria-controls="`panel-${t.id}`" @click="openTab(t.id)">
                        <mat-icon :icon="t.icon" class="client-side-icon" />
                        <span class="flex grow flex-col">{{ t.label }}<span v-if="t.hint" class="text-[12px] font-normal text-ink-4">{{ t.hint }}</span></span>
                        <span v-if="t.count != null" class="client-side-count">{{ t.count }}</span>
                    </button>
                </div>

                <!-- Right: the open section -->
                <div class="min-w-0">
                    <!-- Overview: what matters for this kind of order, at a glance -->
                    <div v-if="activeTab === 'overview'" id="panel-overview" class="flex flex-col gap-5" role="tabpanel" aria-labelledby="tab-overview">
                        <p v-if="order.license_missing" :class="[ui.notice, ui.tone.warn, 'm-0']">
                            <i class="fas fa-key me-2" aria-hidden="true"></i>{{ __('message.order_license_missing_client') }}
                        </p>

                        <!-- Self-hosted: one License card: the key, then how many installations it has; managing them is in Installations -->
                        <section v-if="kind === 'self_hosted' && hasKey" class="client-panel-card" aria-labelledby="license-title">
                            <h2 id="license-title" class="client-card-title"><i class="fas fa-key" aria-hidden="true"></i>{{ __('message.order_license') }}</h2>
                            <div :class="ui.field">
                                <code class="min-w-0 flex-1 break-all font-mono text-[13px] text-ink-1" translate="no">{{ order.serial_key }}</code>
                                <button type="button" class="client-btn-alt client-btn-sm shrink-0" :class="{ 'text-state-ok-ink': copied }" @click="copyLicense">
                                    <i :class="copied ? 'fas fa-check' : 'far fa-copy'" aria-hidden="true"></i>{{ copied ? __('message.copied') : __('message.copy') }}
                                </button>
                            </div>
                            <span class="sr-only" aria-live="polite">{{ copyStatus }}</span>

                            <!-- Label, a bar of the allowed spots, then what's left in plain words -->
                            <div :class="ui.subBlock">
                                <p class="m-0 mb-2 text-[13px] font-semibold text-ink-1">{{ __('message.order_installations') }}</p>
                                <div v-if="installLimit && installLimit <= SLOT_SEGMENTS" class="order-slots mb-2 flex gap-1" aria-hidden="true">
                                    <span v-for="n in installLimit" :key="n" class="h-1.5 flex-1 rounded-full" :class="n <= installsUsed ? 'bg-portal-header' : 'bg-rule-soft'"></span>
                                </div>
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="text-[13px] text-ink-3">{{ installLeft }}</span>
                                    <button type="button" :class="ui.linkBtn" @click="openTab('installations')">{{ __('message.order_install_view') }}</button>
                                </div>
                            </div>

                            <!-- Offline license: activate on the server first, then the files can be downloaded -->
                            <div v-if="order.can_use_license_file" :class="ui.subBlock">
                                <p class="m-0 mb-2 text-[13px] font-semibold text-ink-1">{{ __('message.order_license_file') }}</p>
                                <div class="flex flex-wrap items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="m-0 flex flex-wrap items-center gap-2 text-[13px] text-ink-1">
                                            <span :class="[ui.pill, isLicenseBound() ? PILL.good : PILL.warn]">{{ isLicenseBound() ? __('message.localized_activated') : __('message.localized_not_activated') }}</span>
                                            <span v-if="isLicenseBound()" class="break-all" translate="no">{{ boundHost }}</span>
                                        </p>
                                        <p class="m-0 mt-1 text-[13px] text-ink-3">{{ isLicenseBound() ? __('message.localized_files_hint') : __('message.localized_activate_hint') }}</p>
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        <template v-if="isLicenseBound()">
                                            <button type="button" class="client-btn-alt client-btn-sm" @click="openLicenseModal('activate')">
                                                <i class="fas fa-server" aria-hidden="true"></i>{{ __('message.localized_change_server') }}
                                            </button>
                                            <button type="button" class="client-btn-alt client-btn-sm" @click="openLicenseModal('files')">
                                                <i class="fas fa-file-download" aria-hidden="true"></i>{{ __('message.localized_download_files') }}
                                            </button>
                                        </template>
                                        <button v-else type="button" class="client-btn client-btn-sm" @click="openLicenseModal('activate')">
                                            <i class="fas fa-key" aria-hidden="true"></i>{{ __('message.localized_activate') }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </section>

                        <!-- Cloud: their instance address and plan -->
                        <div v-if="kind === 'cloud' && !order.is_cloud_deleted" class="grid gap-5 md:grid-cols-[7fr_5fr]">
                            <section class="client-panel-card" aria-labelledby="instance-title">
                                <h2 id="instance-title" class="client-card-title"><i class="fas fa-cloud" aria-hidden="true"></i>{{ __('message.order_cloud_instance') }}</h2>
                                <Skeleton v-if="cloudLoading" :lines="3" />
                                <template v-else>
                                    <div v-if="cloud?.installation_path" :class="[ui.field, 'mb-3']">
                                        <span class="min-w-0 flex-1 break-all text-[13px] text-ink-1" translate="no"><i class="fas fa-globe me-2 text-ink-4" aria-hidden="true"></i>{{ cloud.installation_path }}</span>
                                        <a :href="cloudUrl" target="_blank" rel="noopener" class="client-btn-alt client-btn-sm shrink-0 no-underline">
                                            {{ __('message.open') }}<i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                                        </a>
                                    </div>
                                    <p v-else class="m-0 mb-3 text-[13px] text-ink-3">{{ __('message.order_cloud_not_ready') }}</p>
                                    <button v-if="order.can_manage_cloud" type="button" class="client-btn-alt client-btn-sm" @click="openDomainModal">
                                        <i class="fas fa-globe" aria-hidden="true"></i>{{ __('message.chg_domain') }}
                                    </button>
                                </template>
                                <div v-if="hasKey" :class="ui.subBlock">
                                    <span class="mb-2 block text-[13px] text-ink-3">{{ __('message.order_license_key') }}</span>
                                    <div :class="ui.field">
                                        <code class="min-w-0 flex-1 break-all font-mono text-[13px] text-ink-1" translate="no">{{ order.serial_key }}</code>
                                        <button type="button" class="client-btn-alt client-btn-sm shrink-0" :class="{ 'text-state-ok-ink': copied }" @click="copyLicense">
                                            <i :class="copied ? 'fas fa-check' : 'far fa-copy'" aria-hidden="true"></i>{{ copied ? __('message.copied') : __('message.copy') }}
                                        </button>
                                    </div>
                                    <span class="sr-only" aria-live="polite">{{ copyStatus }}</span>
                                </div>
                            </section>
                            <section class="client-panel-card" aria-labelledby="plan-title">
                                <h2 id="plan-title" class="client-card-title"><i class="fas fa-layer-group" aria-hidden="true"></i>{{ __('message.plan') }}</h2>
                                <div class="mb-3 text-[16px] font-semibold text-ink-1">{{ cloud?.current_plan_name || order.current_plan || '—' }}</div>
                                <button v-if="order.can_manage_cloud && cloud && !cloud.is_free_plan" type="button" class="client-btn-alt client-btn-sm" @click="openPlanModal">
                                    <i class="fas fa-exchange-alt fa-rotate-90" aria-hidden="true"></i>{{ __('message.upgrade_downgrade_cloud') }}
                                </button>
                            </section>
                        </div>

                        <div class="grid gap-5" :class="(kind === 'service' || featureLimits.length) ? 'md:grid-cols-[7fr_5fr]' : ''">
                            <!-- Service: what the subscription gives them -->
                            <section v-if="kind === 'service'" class="client-panel-card" aria-labelledby="included-title">
                                <h2 id="included-title" class="client-card-title">
                                    <i class="fas fa-list-check" aria-hidden="true"></i>{{ __('message.order_whats_included') }}
                                    <button v-if="orderFeatures.length > INCLUDED_SHOWN" type="button" :class="[ui.linkBtn, 'title-end font-normal']" @click="openTab('features')">
                                        {{ __('message.order_view_all_features', { count: orderFeatures.length }) }}
                                    </button>
                                </h2>
                                <ul v-if="orderFeatures.length" class="order-included m-0 flex list-none flex-col gap-2 p-0">
                                    <li v-for="item in orderFeatures.slice(0, INCLUDED_SHOWN)" :key="item.code" class="flex items-center gap-2.5 text-[14px] text-ink-2">
                                        <i class="fas fa-check text-state-ok" aria-hidden="true"></i>
                                        <span class="flex-1">{{ item.label }}</span>
                                        <strong v-if="featureValue(item) !== null" class="text-ink-1 tabular-nums">{{ featureValue(item) }}</strong>
                                    </li>
                                </ul>
                                <p v-else class="m-0 text-[13px] text-ink-3">{{ __('message.order_no_features') }}</p>
                            </section>

                            <!-- Every kind: when things end, and auto-renewal -->
                            <section class="client-panel-card" aria-labelledby="renewal-title">
                                <h2 id="renewal-title" class="client-card-title"><i class="far fa-calendar-check" aria-hidden="true"></i>{{ __('message.order_lifecycle') }}</h2>
                                <!-- When the subscription ends, then any plan date (Updates, Support…) that ends on another day -->
                                <dl class="order-dates m-0 flex flex-col gap-2 text-[14px]">
                                    <div class="flex justify-between gap-2">
                                        <dt class="font-normal text-ink-3">{{ __('message.order_subscription_ends') }}</dt>
                                        <dd class="m-0"><EndDate :date="order.license_ends_at" /></dd>
                                    </div>
                                    <div v-for="d in order.dates ?? []" :key="d.code" class="flex justify-between gap-2">
                                        <dt class="font-normal text-ink-3">{{ __('message.order_date_until', { name: d.label }) }}</dt>
                                        <dd class="m-0"><EndDate :date="d.ends_at" /></dd>
                                    </div>
                                </dl>

                                <!-- Auto-renewal: the switch only moves once enabling/disabling succeeds -->
                                <div v-if="showAutoRenewTab" :class="ui.subBlock">
                                    <div class="mb-1 flex items-center justify-between gap-3">
                                        <label class="flex flex-wrap items-center gap-2 text-[14px] font-semibold text-ink-1" for="auto-renew-switch">
                                            {{ __('message.auto_renewal') }}
                                            <span :class="[ui.pill, AR_CHIP[ar?.state] ?? PILL.muted]">{{ ar?.state_label ?? __('message.inactive') }}</span>
                                        </label>
                                        <!-- A switch: the checkbox is the control, the track is drawn from its state -->
                                        <span class="relative inline-flex shrink-0">
                                            <input id="auto-renew-switch" type="checkbox" role="switch" class="peer absolute inset-0 m-0 cursor-pointer opacity-0 disabled:cursor-not-allowed"
                                                   :checked="order.is_subscribed" :disabled="renewalBusy" @click.prevent="onAutoRenewToggleClick">
                                            <span class="pointer-events-none h-5 w-9 rounded-full bg-rule transition-colors peer-checked:bg-portal-header peer-focus-visible:ring-2 peer-focus-visible:ring-portal-header/40 peer-disabled:opacity-50"></span>
                                            <span class="pointer-events-none absolute start-0.5 top-0.5 size-4 rounded-full bg-white shadow transition-transform peer-checked:translate-x-4 rtl:peer-checked:-translate-x-4"></span>
                                        </span>
                                    </div>
                                    <template v-if="ar?.state_label && ar.state !== 'cancelled'">
                                        <p v-if="ar.next_charge_at" class="m-0 text-[13px] text-ink-3">
                                            {{ ar.payment_method_label
                                                ? __('message.auto_renewal_next_charge_line', { amount: ar.next_charge_amount ?? '', date: formatDate(ar.next_charge_at), method: ar.payment_method_label })
                                                : __('message.auto_renewal_next_charge_short', { amount: ar.next_charge_amount ?? '', date: formatDate(ar.next_charge_at) }) }}
                                        </p>
                                        <p v-if="ar.status_reason" class="m-0 text-[13px] text-state-bad-ink">{{ ar.status_reason }}</p>
                                        <div class="mt-2 flex flex-wrap gap-2">
                                            <a v-if="ar.action_url" :href="ar.action_url" target="_blank" rel="noopener" class="client-btn client-btn-sm no-underline">{{ __('message.auto_renewal_approve_payment') }}</a>
                                            <button v-if="ar.state === 'setting_up'" type="button" class="client-btn client-btn-sm" :disabled="renewalBusy" @click="startV2('enable', { gateway: ar.gateway })">{{ __('message.auto_renewal_finish') }}</button>
                                            <button v-if="ar.can_change_payment_method" type="button" class="client-btn-alt client-btn-sm" :disabled="renewalBusy" @click="openChangeMethod">{{ __('message.auto_renewal_change_method') }}</button>
                                        </div>
                                    </template>
                                    <p v-else class="m-0 text-[13px] text-ink-3">{{ __('message.auto_renewal_description') }}</p>
                                </div>
                                <p v-if="!order.can_renew && !order.is_subscribed" class="m-0 mt-3 rounded-md bg-page px-3 py-2 text-[13px] text-ink-3">{{ renewUnavailable }}</p>
                            </section>

                            <!-- Licensed kinds: the plan's limits, each with a way to get more -->
                            <section v-if="kind !== 'service' && featureLimits.length" class="client-panel-card" aria-labelledby="limits-title">
                                <h2 id="limits-title" class="client-card-title"><i class="fas fa-sliders-h" aria-hidden="true"></i>{{ __('message.order_your_plan') }}</h2>
                                <ul class="order-plan-rows m-0 flex list-none flex-col divide-y divide-rule-soft p-0">
                                    <li v-for="item in featureLimits" :key="item.code" class="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0">
                                        <div class="min-w-0 flex-1">
                                            <div class="text-[14px] text-ink-2">{{ item.label }}</div>
                                            <div v-if="extraFor(item)?.quantity" class="order-plan-bought text-xs text-state-ok-ink">{{ __('message.order_plus_bought', { count: extraFor(item).quantity }) }}</div>
                                        </div>
                                        <div class="text-[16px] font-semibold tabular-nums" :class="item.value === null ? 'text-state-ok-ink' : 'text-ink-1'">{{ item.value === null ? __('message.unlimited') : item.value }}</div>
                                        <button v-if="extraFor(item)?.can_buy" type="button" class="order-plan-add client-btn-alt client-btn-sm" @click="buyingExtra = extraFor(item)">
                                            <i class="fas fa-plus" aria-hidden="true"></i>{{ __('message.order_add_more') }}<span class="sr-only">: {{ item.label }}</span>
                                        </button>
                                    </li>
                                </ul>
                                <div v-if="orderFeatures.length" :class="ui.subBlock">
                                    <button type="button" :class="ui.linkBtn" @click="openTab('features')">
                                        {{ __('message.order_view_all_features', { count: orderFeatures.length }) }}
                                    </button>
                                </div>
                            </section>
                        </div>

                        <!-- Upsell: add-ons they don't have yet, right on the overview -->
                        <section v-if="extrasAvailable.length || extrasLocked.length" class="order-upsell client-panel-card client-card-tint" aria-labelledby="upsell-title">
                            <h2 id="upsell-title" class="client-card-title">
                                <i class="fas fa-gift" aria-hidden="true"></i>{{ __('message.order_upsell_title') }}
                                <button v-if="extrasAvailable.length > UPSELL_SHOWN" type="button" :class="[ui.linkBtn, 'title-end font-normal']" @click="openTab('extras')">
                                    {{ __('message.order_see_all_addons', { count: extrasAvailable.length }) }}
                                </button>
                            </h2>
                            <p class="m-0 mb-3 text-[13px] text-ink-3">{{ extrasAvailable.length ? __('message.order_upsell_body') : extrasLocked[0].reason }}</p>
                            <div class="grid gap-3 md:grid-cols-3">
                                <div v-for="item in (extrasAvailable.length ? extrasAvailable : extrasLocked).slice(0, UPSELL_SHOWN)" :key="item.id"
                                     class="flex items-center gap-3 rounded-lg border border-solid border-rule-soft bg-surface p-3" :class="{ 'opacity-60': !item.can_buy }">
                                    <div class="min-w-0 flex-1">
                                        <div class="text-[14px] font-semibold break-words text-ink-1">{{ item.label }}</div>
                                        <div class="text-xs text-ink-4">{{ extraPrice(item) }}</div>
                                    </div>
                                    <button v-if="item.can_buy" type="button" class="client-btn client-btn-sm shrink-0" @click="buyingExtra = item">
                                        <i class="fas fa-plus" aria-hidden="true"></i>{{ __('message.extra_add') }}<span class="sr-only">: {{ item.label }}</span>
                                    </button>
                                </div>
                            </div>
                        </section>
                    </div>

                    <!-- Features & plugins: limits up top, then a checklist per category; a badge only when it isn't from the plan; then what they can add -->
                    <section v-if="activeTab === 'features'" id="panel-features" class="client-panel-card" role="tabpanel" aria-labelledby="tab-features">
                        <h2 class="client-card-title">
                            {{ __('message.order_features_plugins') }}
                            <SearchField v-if="orderFeatures.length" v-model="featureSearch" class="title-end" name="feature_search" :placeholder="__('message.order_filter_features')" />
                        </h2>
                        <p v-if="orderFeatures.length" class="m-0 text-[13px] text-ink-3">{{ featureSummary }}</p>

                        <h3 v-if="limitsShown.length" :class="ui.groupName">{{ __('message.order_limits') }}</h3>
                        <div v-if="limitsShown.length" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div v-for="item in limitsShown" :key="item.code" class="order-limit flex flex-col gap-1 rounded-lg border border-solid border-rule-soft p-3">
                                <span class="text-[13px] text-ink-3">{{ item.label }}</span>
                                <span class="text-lg font-semibold tabular-nums" :class="item.value === null ? 'text-state-ok-ink' : 'text-ink-1'">{{ featureValue(item) }}</span>
                                <span v-if="item.source !== 'plan'" class="self-start" :class="[ui.pill, sourceChip(item).cls]">{{ sourceChip(item).text }}</span>
                            </div>
                        </div>

                        <div v-for="group in featureGroups" :key="group.name">
                            <h3 :class="ui.groupName">{{ group.name }}<span :class="ui.count">{{ group.items.length }}</span></h3>
                            <ul class="order-checklist m-0 grid list-none gap-x-5 gap-y-2 p-0 sm:grid-cols-2">
                                <li v-for="item in groupShown(group)" :key="item.code" class="flex items-center gap-2.5 text-[14px] text-ink-2">
                                    <i :class="item.category === PLUGINS ? 'fas fa-puzzle-piece text-portal-header' : 'fas fa-check text-state-ok'" aria-hidden="true"></i>
                                    <span class="min-w-0 break-words">{{ item.label }}</span>
                                    <button v-if="item.description" type="button" class="shrink-0 cursor-pointer border-0 bg-transparent p-0 text-ink-4 hover:text-ink-2"
                                            v-tooltip="item.description" :aria-label="`${item.label}: ${item.description}`">
                                        <i class="far fa-circle-question" aria-hidden="true"></i>
                                    </button>
                                    <button v-if="item.source === 'addon' && order.has_extras" type="button" :class="[ui.pill, sourceChip(item).cls, 'shrink-0 cursor-pointer border-0']"
                                            :aria-label="`${__('message.order_feature_addon')}: ${item.label}. ${__('message.order_feature_addon_manage')}`"
                                            @click="openTab('extras')">{{ __('message.order_feature_addon') }}</button>
                                    <span v-else-if="item.source !== 'plan'" :class="[ui.pill, sourceChip(item).cls, 'shrink-0']">{{ sourceChip(item).text }}</span>
                                </li>
                            </ul>
                            <div v-if="group.items.length > FEATURES_SHOWN && !featureSearch" class="mt-2">
                                <button type="button" :class="ui.linkBtn" :aria-expanded="!!openGroups[group.name]" @click="openGroups[group.name] = !openGroups[group.name]">
                                    {{ openGroups[group.name] ? __('message.show_less') : __('message.show_all_count', { count: group.items.length }) }}
                                    <i :class="openGroups[group.name] ? 'fas fa-angle-up' : 'fas fa-angle-down'" class="ms-1" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                        <p v-if="featureSearch && !featureGroups.length && !limitsShown.length" class="m-0 mt-3 text-center text-[13px] text-ink-3">{{ __('message.entitlement_no_match') }}</p>
                        <p v-if="!orderFeatures.length" class="m-0 text-[13px] text-ink-3">{{ __('message.order_no_features') }}</p>

                        <!-- What they could add: features not in the plan that are for sale -->
                        <div v-if="notInPlan.length" class="order-not-in-plan" :class="ui.subBlock">
                            <h3 :class="[ui.groupName, 'mt-0']">{{ __('message.order_not_in_plan') }}</h3>
                            <p v-if="!notInPlan[0].can_buy" class="m-0 mb-2 text-[13px] text-ink-3">{{ notInPlan[0].reason }}</p>
                            <ul class="m-0 flex list-none flex-col gap-2 p-0">
                                <li v-for="item in notInPlan" :key="item.id" class="flex items-center gap-2.5 text-[14px] text-ink-3">
                                    <i class="fas fa-lock text-ink-4" aria-hidden="true"></i>
                                    <span class="min-w-0 flex-1 break-words">{{ item.label }}<span class="block text-xs text-ink-4">{{ extraPrice(item) }}</span></span>
                                    <button v-if="item.can_buy" type="button" class="client-btn-alt client-btn-sm shrink-0" @click="buyingExtra = item">
                                        <i class="fas fa-plus" aria-hidden="true"></i>{{ __('message.extra_add') }}<span class="sr-only">: {{ item.label }}</span>
                                    </button>
                                </li>
                            </ul>
                        </div>
                    </section>

                    <section v-if="activeTab === 'extras' && order.has_extras" id="panel-extras" class="client-panel-card" role="tabpanel" aria-labelledby="tab-extras">
                        <h2 class="client-card-title">{{ __('message.addons') }}</h2>
                        <ExtrasPanel :orderId="orderId" :extras="extras" :loading="extrasLoading" @buy="item => (buyingExtra = item)" @reload="loadExtras" />
                    </section>

                    <section v-if="activeTab === 'installations'" id="panel-installations" class="client-panel-card" role="tabpanel" aria-labelledby="tab-installations">
                        <h2 class="client-card-title">
                            {{ __('message.order_installations') }}
                            <!-- Frees every spot at once (reissues the license) -->
                            <button v-if="order.can_reissue && installsUsed" type="button" class="client-btn-alt client-btn-sm title-end font-medium" :disabled="reissuing"
                                    :title="__('message.order_install_reset_hint')" @click="showReissueModal = true">
                                <i :class="reissuing ? 'fas fa-circle-notch fa-spin' : 'fas fa-redo-alt'" aria-hidden="true"></i>{{ __('message.order_install_reset_all') }}
                            </button>
                        </h2>
                        <p class="m-0 mb-3 text-[13px] text-ink-3">{{ installLeft }}.</p>
                        <div v-if="installsUsed" class="overflow-x-auto rounded-lg border border-solid border-rule-soft">
                            <table class="w-full border-collapse text-[13px]">
                                <thead class="bg-page">
                                    <tr>
                                        <th scope="col" :class="ui.th">{{ __('message.installation_path') }}</th>
                                        <th scope="col" :class="ui.th">{{ __('message.installation_ip') }}</th>
                                        <th scope="col" :class="ui.th">{{ __('message.version') }}</th>
                                        <th scope="col" :class="ui.th">{{ __('message.last_active') }}</th>
                                        <th v-if="order.can_reissue" scope="col" :class="ui.th"><span class="sr-only">{{ __('message.actions') }}</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="inst in order.installations" :key="inst.id" class="border-0 border-t border-solid border-rule-soft">
                                        <td :class="[ui.td, 'font-semibold break-all text-ink-1']" translate="no">{{ inst.domain || '—' }}</td>
                                        <td :class="[ui.td, 'tabular-nums']" translate="no">{{ inst.ip || '—' }}</td>
                                        <td :class="ui.td" translate="no">{{ inst.version || '—' }}</td>
                                        <td :class="ui.td">{{ inst.last_active ? formatDate(inst.last_active) : '—' }}</td>
                                        <td v-if="order.can_reissue" :class="[ui.td, 'text-end']">
                                            <!-- Frees just this spot -->
                                            <button type="button" class="client-btn-alt client-btn-sm" @click="removingInstall = inst">
                                                {{ __('message.order_install_remove') }}<span class="sr-only">: {{ inst.domain || inst.ip }}</span>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-else class="m-0 rounded-md bg-page px-3 py-2 text-[13px] text-ink-3">{{ __('message.order_install_none') }}. {{ __('message.order_install_free_hint') }}</p>
                    </section>

                    <div v-if="activeTab === 'billing'" id="panel-billing" class="flex flex-col gap-5" role="tabpanel" aria-labelledby="tab-billing">
                        <section class="client-panel-card">
                            <h2 class="client-card-title">{{ __('message.invoice_list') }}</h2>
                            <div class="dt-sticky-shell dt-tab-shell">
                                <data-table :key="'inv' + orderId" :url="invoicesUrl" :dataColumns="invoiceColumns" :option="invoiceOptions"
                                            scroll_to="order_invoices" alertComponentName="client-page" :top-pager="true" @row-click="openInvoice" />
                            </div>
                        </section>
                        <section class="client-panel-card">
                            <h2 class="client-card-title">{{ __('message.payment_receipts') }}</h2>
                            <div class="dt-sticky-shell dt-tab-shell">
                                <data-table :key="'pay' + orderId" :url="paymentsUrl" :dataColumns="paymentColumns" :option="paymentOptions"
                                            scroll_to="order_payments" alertComponentName="client-page" :top-pager="true" @row-click="openPaymentInvoice" />
                            </div>
                        </section>
                    </div>

                    <section v-show="activeTab === 'deploy'" id="panel-deploy" class="client-panel-card" role="tabpanel" aria-labelledby="tab-deploy">
                        <h2 class="client-card-title">{{ __('message.deploy') }}</h2>
                        <DeployWizard v-if="order.can_deploy && order.has_deployable_uploads" :orderId="order.id" :manualGuideUrl="order.manual_install_guide_url" />
                    </section>

                    <section v-if="activeTab === 'whatsapp'" id="panel-whatsapp" class="client-panel-card" role="tabpanel" aria-labelledby="tab-whatsapp">
                        <h2 class="client-card-title"><i class="fab fa-whatsapp text-state-ok" aria-hidden="true"></i>{{ __('message.whatsapp_signup') }}</h2>
                        <WhatsappPanel :order="order" :active="true" />
                    </section>
                </div>
            </div>

            <DownloadModal :order="productDownload" @close="productDownload = null" @renew="showRenewModal = true" />
            <BuyExtraModal :orderId="orderId" :item="buyingExtra" @close="buyingExtra = null" />

            <!-- ── Change Cloud Domain modal ────────────────────────── -->
            <modal v-if="showDomainModal" :showModal="showDomainModal" :onClose="closeDomainModal" :showCloseBtn="false">
                <template #title><h2 :class="ui.modalTitle">{{ __('message.change_cloud_domain') }}</h2></template>
                <template #fields>
                    <alert componentName="domain-modal" />
                    <div :class="ui.costRow">
                        <span class="font-semibold text-ink-1">{{ __('message.current_cloud_domain') }}</span>
                        <span class="min-w-0 break-all text-end text-ink-1" translate="no">{{ cloud?.installation_path || '—' }}</span>
                    </div>
                    <ClientField type="text" inputmode="url" name="newDomain" required
                                 :label="__('message.enter_domain_new_name')"
                                 v-model="domainForm.newDomain" :error="domainError" @update:modelValue="domainError = ''"
                                 placeholder="https://billing.custom.com…" autocomplete="off" :spellcheck="false" />
                </template>
                <template #controls>
                    <button type="button" class="client-btn-alt" @click="closeDomainModal">{{ __('message.cancel') }}</button>
                    <button type="button" class="client-btn" :disabled="domainBusy" @click="submitDomain">
                        <mat-icon v-if="domainBusy" icon="fas fa-circle-notch fa-spin" />{{ __('message.chg_domain') }}
                    </button>
                </template>
            </modal>

            <!-- ── Upgrade / Downgrade Plan modal ───────────────────── -->
            <modal v-if="showPlanModal" :showModal="showPlanModal" :onClose="closePlanModal" :showCloseBtn="false">
                <template #title><h2 :class="ui.modalTitle">{{ __('message.upgrade_downgrade_cloud_plan') }}</h2></template>
                <template #fields>
                    <alert componentName="plan-modal" />
                    <div :class="ui.costRow">
                        <span class="font-semibold text-ink-1">{{ __('message.current_plan') }}</span>
                        <span class="text-ink-1">{{ cloud?.current_plan_name || '—' }}</span>
                    </div>

                    <dynamic-select name="planId" required panel="client" :clearable="false"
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
                        <div class="mt-2 mb-1 rounded-lg bg-page p-3 text-[14px]">
                            <div class="mb-2 flex items-center justify-between">
                                <span class="font-semibold text-ink-1">{{ __('message.total_credits_remaining') }}</span>
                                <span class="text-ink-1">{{ planCost.currency_symbol }}{{ planCost.priceoldplan }}</span>
                            </div>
                            <div :class="ui.costRow">
                                <span class="font-semibold text-ink-1">{{ __('message.price_for_new_plan') }}</span>
                                <span class="text-ink-1">{{ planCost.currency_symbol }}{{ planCost.pricenewplan }}</span>
                            </div>
                            <div :class="ui.costRow">
                                <span class="font-semibold text-ink-1">{{ __('message.credit_deducted_label') }}</span>
                                <span class="text-state-ok-ink">−{{ planCost.currency_symbol }}{{ planCost.credit_applied }}</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-ink-1">{{ __('message.price_due_today') }}</span>
                                <span class="text-lg font-bold text-ink-1">{{ planCost.currency_symbol }}{{ planCost.price_to_be_paid }}</span>
                            </div>
                        </div>

                        <!-- Leftover credit (old plan worth more than the new
                             one costs) doesn't just vanish — called out here,
                             clearly apart from the payment math above. -->
                        <div v-if="planFutureCredit > 0" class="mb-1 flex items-center justify-between rounded-lg border border-solid border-state-ok-rule bg-state-ok-bg p-3 text-[14px]">
                            <span class="font-semibold text-ink-1">{{ __('message.future_plan_credit_label') }}</span>
                            <span class="text-state-ok-ink">+{{ planCost.currency_symbol }}{{ planCost.discount }}</span>
                        </div>
                    </template>
                </template>
                <template #controls>
                    <button type="button" class="client-btn-alt" @click="closePlanModal">{{ __('message.cancel') }}</button>
                    <button type="button" class="client-btn" :disabled="planBusy" @click="submitPlan">
                        <mat-icon v-if="planBusy" icon="fas fa-circle-notch fa-spin" />{{ __('message.change_plan') }}
                    </button>
                </template>
            </modal>

        <!-- ── Enable Auto Renewal: gateway selection modal ──── -->
        <modal v-if="showRenewalModal" :showModal="showRenewalModal" :onClose="closeRenewalModal" :showCloseBtn="false">
            <template #title><h2 :class="ui.modalTitle">{{ __('message.auto_renewal') }}</h2></template>
            <template #fields>
                <alert componentName="auto-renew-modal" />
                <dynamic-select name="gateway" panel="client" :required="true" :clearable="false"
                                :label="__('message.select_payment')"
                                :elements="gatewayOptions"
                                :value="gatewayOptions.find(g => g.id === selectedGateway) ?? null"
                                :onChange="(v) => selectedGateway = v?.id ?? ''" />
                <button v-if="offerRenewWithOptIn" type="button" class="client-btn-alt client-btn-sm mt-3"
                        @click="closeRenewalModal(); renewWithOptIn = true; showRenewModal = true">
                    {{ __('message.auto_renewal_renew_and_turn_on') }}
                </button>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="closeRenewalModal">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn" :disabled="renewalBusy"
                        @click="renewalModalMode === 'change' && selectedGateway ? startV2('payment-method', { gateway: selectedGateway }) : enableAutoRenewal()">
                    <mat-icon :icon="renewalBusy ? 'fas fa-circle-notch fa-spin' : 'fas fa-toggle-on'" />{{ renewalModalMode === 'change' ? __('message.auto_renewal_continue') : __('message.enable') }}
                </button>
            </template>
        </modal>

        <!-- ── Stripe card modal for renewal ──────────────────── -->
        <modal :showModal="showStripeRenewalModal" :onClose="closeStripeRenewalModal" :showCloseBtn="false" :showControls="false" classname="modal-md">
            <template #title>
                <div class="flex w-full items-center justify-between gap-3">
                    <h2 :class="ui.modalTitle">{{ __('message.enter_card_details') }}</h2>
                    <div class="flex gap-1">
                        <img :src="`${baseUrl}/images/logo/cards/visa.svg`" width="30" alt="Visa" height="20">
                        <img :src="`${baseUrl}/images/logo/cards/mastercard.svg`" width="30" alt="Mastercard" height="20">
                        <img :src="`${baseUrl}/images/logo/cards/amex.svg`" width="30" alt="American Express" height="20">
                    </div>
                </div>
            </template>
            <template #fields>
                <div class="pb-2">
                    <alert componentName="stripe-renewal-modal" />

                    <div class="mb-4">
                        <label for="renewal-card-number" class="client-auth-label" @click="renewalCard.focus('number')">{{ __('message.card_number') }}</label>
                        <div id="renewal-card-number" :class="[ui.cardInput, renewalCardErrors.number ? 'field-danger' : 'border-[#d1d5dc]']"></div>
                        <span v-if="renewalCardErrors.number" :class="ui.error">{{ renewalCardErrors.number }}</span>
                    </div>

                    <div class="mb-4 grid grid-cols-2 gap-3">
                        <div>
                            <label for="renewal-card-expiry" class="client-auth-label" @click="renewalCard.focus('expiry')">{{ __('message.expiry_date') }}</label>
                            <div id="renewal-card-expiry" :class="[ui.cardInput, renewalCardErrors.expiry ? 'field-danger' : 'border-[#d1d5dc]']"></div>
                            <span v-if="renewalCardErrors.expiry" :class="ui.error">{{ renewalCardErrors.expiry }}</span>
                        </div>
                        <div>
                            <label for="renewal-card-cvc" class="client-auth-label" @click="renewalCard.focus('cvc')">{{ __('message.cvc') }}</label>
                            <div id="renewal-card-cvc" :class="[ui.cardInput, renewalCardErrors.cvc ? 'field-danger' : 'border-[#d1d5dc]']"></div>
                            <span v-if="renewalCardErrors.cvc" :class="ui.error">{{ renewalCardErrors.cvc }}</span>
                        </div>
                    </div>

                    <p class="m-0 mb-3 text-[13px] text-ink-3">{{ __('message.auto_renewal_card_saved_note') }}</p>

                    <button type="button" class="client-auth-btn" :disabled="stripeRenewalBusy" @click="payRenewalStripe">
                        <i v-if="stripeRenewalBusy" class="fas fa-circle-notch fa-spin" aria-hidden="true"></i>
                        {{ stripeRenewalBusy ? __('message.please_wait') : __('message.auto_renewal_save_card') }}
                    </button>
                </div>
            </template>
        </modal>

        <!-- ── Reissue License confirmation ───────────────────────── -->
        <modal v-if="showReissueModal" :showModal="showReissueModal" :onClose="() => showReissueModal = false" :showCloseBtn="false">
            <template #title><h2 :class="ui.modalTitle">{{ __('message.are_you_sure') }}</h2></template>
            <template #fields><p class="m-0 text-sm text-ink-2">{{ __('message.reissuing_license') }}</p></template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="showReissueModal = false">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn" :disabled="reissuing" @click="reissueLicense">
                    <mat-icon :icon="reissuing ? 'fas fa-circle-notch fa-spin' : 'fas fa-id-card-alt'" />{{ __('message.reissue_license') }}
                </button>
            </template>
        </modal>

        <!-- ── Remove one installation ─────────────────────────── -->
        <modal v-if="removingInstall" :showModal="!!removingInstall" :onClose="() => (removingInstall = null)" :showCloseBtn="false">
            <template #title><h2 :class="ui.modalTitle">{{ __('message.order_install_remove_title') }}</h2></template>
            <template #fields>
                <p class="m-0 text-sm text-ink-2">{{ __('message.order_install_remove_body', { host: removingInstall?.domain || removingInstall?.ip || '' }) }}</p>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="removingInstall = null">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn" :disabled="removeBusy" @click="removeInstall">
                    <mat-icon v-if="removeBusy" icon="fas fa-circle-notch fa-spin" />{{ __('message.order_install_remove') }}
                </button>
            </template>
        </modal>

        <!-- ── Disable Auto-Renewal confirmation ─────────────────── -->
        <modal v-if="showDisableRenewalModal" :showModal="showDisableRenewalModal" :onClose="closeDisableRenewalModal" :showCloseBtn="false">
            <template #title><h2 :class="ui.modalTitle">{{ __('message.disable_auto_renewal') }}</h2></template>
            <template #fields><p class="m-0 text-sm text-ink-2">{{ __('message.disable_auto_renewal_confirm') }}</p></template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="closeDisableRenewalModal">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn border-state-bad bg-state-bad" :disabled="renewalBusy" @click="confirmDisableRenewal">
                    <mat-icon :icon="renewalBusy ? 'fas fa-circle-notch fa-spin' : 'fas fa-toggle-off'" />{{ __('message.disable') }}
                </button>
            </template>
        </modal>

        <!-- ── Offline license: activate on the server (once), then download the files ── -->
        <modal v-if="licenseModal" :showModal="true" :onClose="closeLicenseModal" :showCloseBtn="false">
            <template #title><h2 :class="ui.modalTitle">{{ __('message.localized_license') }}</h2></template>
            <template #fields>
                <template v-if="licenseModal === 'activate'">
                    <alert componentName="license-binding-modal" />
                    <p class="m-0 mb-3 text-[13px] text-ink-3">{{ __('message.localized_activate_hint') }}</p>
                    <ClientField type="textarea" :rows="4" name="bindingActivationCode" required
                                 :label="__('message.activation_code')"
                                 v-model="bindingForm.activationCode"
                                 :placeholder="__('message.enter_activation_code')" autocomplete="off" :spellcheck="false" />
                </template>
                <template v-else>
                    <p class="m-0 mb-4 text-[13px] text-ink-3">
                        <span class="mb-1 flex flex-wrap items-center gap-2 text-ink-1">
                            <span :class="[ui.pill, PILL.good]">{{ __('message.localized_activated') }}</span>
                            <span class="break-all" translate="no">{{ boundHost }}</span>
                        </span>
                        {{ __('message.localized_files_hint') }}
                    </p>
                    <div :class="ui.sectionLabel">{{ __('message.product') }}</div>
                    <ul :class="[ui.list, 'mb-4']">
                        <li :class="ui.listRow">
                            <span class="min-w-0 break-words">{{ order?.product_name || __('message.product') }}</span>
                            <button type="button" class="table_btn" :aria-label="`${__('message.download')} – ${order?.product_name || __('message.product')}`" @click="triggerDownload(null)">
                                <i class="fas fa-download" aria-hidden="true"></i>
                            </button>
                        </li>
                    </ul>
                    <template v-if="pluginLicenses.length">
                        <div :class="ui.sectionLabel">{{ __('message.addons') }}</div>
                        <ul :class="ui.list">
                            <li v-for="plugin in pluginLicenses" :key="plugin.id" :class="ui.listRow">
                                <span class="min-w-0 break-words">{{ plugin.name }}</span>
                                <button type="button" class="table_btn" :aria-label="`${__('message.download')} – ${plugin.name}`" @click="triggerDownload(plugin.id)">
                                    <i class="fas fa-download" aria-hidden="true"></i>
                                </button>
                            </li>
                        </ul>
                    </template>
                </template>
            </template>
            <template #controls>
                <template v-if="licenseModal === 'activate'">
                    <button type="button" class="client-btn-alt" @click="closeLicenseModal">{{ __('message.cancel') }}</button>
                    <button type="button" class="client-btn" :disabled="bindingBusy" @click="submitBinding">
                        <mat-icon :icon="bindingBusy ? 'fas fa-circle-notch fa-spin' : 'fas fa-key'" />{{ __('message.localized_activate') }}
                    </button>
                </template>
                <button v-else type="button" class="client-btn-alt" @click="closeLicenseModal">{{ __('message.close') }}</button>
            </template>
        </modal>

        <!-- ── Renew Order modal (shared with the orders list page) ── -->
        <RenewModal v-model:show="showRenewModal" :order="order" :autoRenewOptIn="renewWithOptIn" @update:show="v => { if (!v) renewWithOptIn = false }" />

        </template>
    </div>
</template>

<script setup>
import SearchField from '@/themes/client/components/form/SearchField.vue'
import KindLabel from './components/KindLabel.vue'
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { h, ref, reactive, computed, watch, nextTick } from 'vue'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'
import { useAlertStore } from '@/core/stores/alert'
import { useLoaderStore } from '@/core/stores/loader'
import ClientField from '@/themes/client/components/form/ClientField.vue'
import { makeRequestAdapter, paginatedResponse } from '@/helpers/tableUtils'
import RenewModal from './components/RenewModal.vue'
import WhatsappPanel from './components/WhatsappPanel.vue'
import ExtrasPanel from './components/ExtrasPanel.vue'
import BuyExtraModal from './components/BuyExtraModal.vue'
import { extraPrice } from './components/extraPrice.js'
import DeployWizard from './components/DeployWizard.vue'
import DownloadModal from './components/DownloadModal.vue'
import InvoiceTypeLabel from '../invoices/components/InvoiceTypeLabel.vue'
import RowActions from '@/themes/client/components/table/RowActions.vue'
import { openRow, clickableRow } from '@/themes/client/components/table/rowClick'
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
    self_hosted: { icon: 'fas fa-server', hint: 'message.order_kind_self_hosted_hint' },
    cloud:       { icon: 'fas fa-cloud', hint: 'message.order_kind_cloud_hint' },
    service:     { icon: 'fas fa-headset', hint: 'message.order_kind_service_hint' },
}
// Tailwind recipes used more than once on this page
const ui = {
    notice: 'm-0 rounded-lg border border-solid px-4 py-3 text-[14px]',
    tone: {
        bad: 'border-state-bad-rule bg-state-bad-bg text-state-bad-ink',
        warn: 'border-state-warn-rule bg-state-warn-bg text-state-warn-ink',
        info: 'border-rule-soft bg-portal-tint text-ink-2',
    },
    link: 'font-medium text-portal-header no-underline hover:underline',
    linkBtn: 'cursor-pointer border-0 bg-transparent p-0 text-[13px] font-medium text-portal-header hover:underline',
    label: 'mb-0.5 text-[12px] font-normal text-ink-4',
    pill: 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[12px] font-semibold whitespace-nowrap',
    field: 'flex items-center gap-3 rounded-lg border border-solid border-rule-soft bg-page px-3 py-2',
    subBlock: 'mt-4 border-0 border-t border-solid border-rule-soft pt-4',
    groupName: 'm-0 mt-5 mb-2 flex items-center text-[12px] font-semibold tracking-wide text-ink-3 uppercase',
    th: 'px-3 py-2 text-start text-[12px] font-semibold text-ink-4',
    td: 'px-3 py-2.5 text-ink-2',
    modalTitle: 'm-0 text-lg font-semibold text-ink-1',
    costRow: 'mb-3 flex items-center justify-between gap-3 border-0 border-b border-solid border-rule-soft pb-3 text-[14px]',
    cardInput: 'rounded-[4px] border border-solid bg-white px-3 py-3',
    error: 'mt-1 block text-xs text-[#b91c1c]',
    sectionLabel: 'mb-2 text-[12px] font-semibold tracking-wide text-ink-3 uppercase',
    list: 'm-0 list-none divide-y divide-rule-soft rounded-lg border border-solid border-rule-soft p-0',
    listRow: 'flex items-center justify-between gap-3 px-3 py-2 text-[14px] text-ink-1',
}
// Status pills by tone (same colours as the order and invoice lists)
const PILL = {
    good: 'bg-green-700 text-white',
    warn: 'bg-amber-50 text-amber-700',
    bad: 'bg-red-50 text-red-700',
    muted: 'bg-portal-chip text-ink-2',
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
// With only a few features the summary names them ("1 feature: Reports"), not just a count.
const FEATURES_NAMED = 3
const featureSummary = computed(() => {
    const count = source => orderFeatures.value.filter(i => i.source === source).length
    const all = orderFeatures.value
    const total = all.length === 1
        ? __('message.order_feature_one', { name: all[0].label })
        : all.length <= FEATURES_NAMED
            ? __('message.order_features_named', { count: all.length, names: all.map(i => i.label).join(', ') })
            : __('message.order_features_count', { count: all.length })
    return [
        total,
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
    addon: { text: __('message.order_feature_addon'), cls: 'bg-sky-50 text-sky-700' },
    trial: { text: __('message.order_feature_trial_until', { date: formatDate(item.until) }), cls: 'bg-portal-tint text-portal-header' },
    gift:  { text: __('message.order_feature_given'), cls: 'bg-state-ok-bg text-state-ok-ink' },
}[item.source] ?? { text: __('message.order_feature_in_plan'), cls: PILL.muted })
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
const tableLink = 'text-portal-header font-medium no-underline hover:underline'
const billPill = status => h('span', { class: `${ui.pill} ${PILL[billTone(status)]}` }, status || '—')
const invoiceOptions = {
    headings: {
        number:      __('message.invoice_no'),
        type:        __('message.type'),
        date:        __('message.date'),
        grand_total: __('message.grand_total'),
        status:      __('message.status'),
        action:      __('message.actions'),
    },
    templates: {
        number: (_, row) => h(RouterLink, { to: '/my-invoice/' + row.id, class: tableLink, translate: 'no' }, () => row.number || '—'),
        type: (_, row) => (row.type ? h(InvoiceTypeLabel, { type: row.type }) : '—'),
        date: (_, row) => formatDate(row.date),
        status: (_, row) => billPill(row.status),
        action: (_, row) => invoiceActions(row),
    },
    columnsClasses: { action: 'whitespace-nowrap' },
    rowClassCallback: clickableRow,
    sortable:   ['number', 'date'],
    filterable: true,
    texts: { filter: '', limit: '' },
    orderBy: { column: 'date', ascending: false },
    requestAdapter: makeRequestAdapter('created_at'),
    responseAdapter: paginatedResponse,
}

const paymentColumns = ['invoice_number', 'amount', 'payment_method', 'payment_status', 'created_at']
const paymentOptions = {
    headings: {
        invoice_number: __('message.invoice_no'),
        amount:         __('message.total'),
        payment_method: __('message.method'),
        payment_status: __('message.status'),
        created_at:     __('message.payment_date'),
    },
    templates: {
        invoice_number: (_, row) => (row.invoice_id
            ? h(RouterLink, { to: '/my-invoice/' + row.invoice_id, class: tableLink }, () => row.invoice_number || '—')
            : (row.invoice_number || '—')),
        payment_status: (_, row) => billPill(row.payment_status),
        created_at: (_, row) => formatDate(row.created_at),
    },
    rowClassCallback: row => (row.invoice_id ? clickableRow() : ''),
    sortable:   ['payment_status', 'created_at'],
    filterable: true,
    texts: { filter: '', limit: '' },
    orderBy: { column: 'created_at', ascending: false },
    requestAdapter: makeRequestAdapter('created_at'),
    responseAdapter: paginatedResponse,
}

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
const AR_CHIP             = { active: PILL.good, setting_up: 'bg-portal-tint text-portal-header', action_required: PILL.bad, past_due: PILL.bad }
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
// Same row actions as the invoice list
// Row actions: View and the PDF behind "⋯" (the row click and number link open it too)
function invoiceActions(row) {
    return h(RowActions, {
        name: `${__('message.invoice')} #${row.number ?? ''}`,
        items: [{ label: __('message.view'), icon: 'far fa-eye', to: '/my-invoice/' + row.id }, { label: __('message.download_pdf'), icon: 'fas fa-download',
            onClick: () => downloadFile(`${baseUrl}/pdf?invoiceid=${row.id}`, `${__('message.invoice')} #${row.number ?? ''}`) }],
    })
}
const openInvoice = openRow(row => router.push('/my-invoice/' + row.id))
const openPaymentInvoice = openRow(row => row.invoice_id && router.push('/my-invoice/' + row.invoice_id))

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

/* ── Offline license: activate on the server (once), then download the files ── */
const licenseModal   = ref(null) // 'activate' | 'files'
const bindingBusy    = ref(false)
const bindingForm    = reactive({ activationCode: '' })
const pluginLicenses = ref([])

// The activation code is "FLC1." + base64url(JSON {domain, machine_id, ...}); decoded only to
// refresh the bound state locally — billing re-validates and decodes it itself.
function decodeActivationCode(code) {
    try { return JSON.parse(atob(code.trim().slice(5).replace(/-/g, '+').replace(/_/g, '/'))) } catch { return {} }
}

function isLicenseBound() {
    // Binding stores either a domain OR an IP (an IP goes in license_ip, not license_domain).
    return !!((order.value?.license_domain || order.value?.license_ip) && order.value?.license_machine_id)
}
const boundHost = computed(() => order.value?.license_domain || order.value?.license_ip || '')

function triggerDownload(productId = null) {
    const suffix = productId ? `&productId=${productId}` : ''
    window.location.href = `${baseUrl}/downloadLicenseFile?orderNo=${order.value.number}${suffix}`
}

// The files can't be downloaded before activation, so that step comes first.
function openLicenseModal(step) {
    bindingForm.activationCode = ''
    alertStore.unsetAlert()
    licenseModal.value = step === 'files' && isLicenseBound() ? 'files' : 'activate'
}

function closeLicenseModal() {
    if (bindingBusy.value) return
    licenseModal.value = null
    alertStore.unsetAlert()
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

async function submitBinding() {
    if (bindingBusy.value) return
    if (!bindingForm.activationCode) return missing(__('message.activation_code_required'), 'license-binding-modal')
    bindingBusy.value = true
    try {
        const res = await http.post('/license-binding', {
            orderNo: order.value.number,
            activation_code: bindingForm.activationCode.trim(),
        })
        // The server keeps just the host of what was pasted ("https://desk.acme.com/sub" → desk.acme.com)
        const bound = decodeActivationCode(bindingForm.activationCode)
        order.value.license_domain     = String(bound.domain ?? '').replace(/^[a-z]+:\/\//i, '').split(/[/:]/)[0]
        order.value.license_machine_id = bound.machine_id
        successHandler(res, 'license-binding-modal')
        licenseModal.value = 'files' // activated: now the list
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
