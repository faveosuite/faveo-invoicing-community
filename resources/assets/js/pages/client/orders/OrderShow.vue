<template>
    <div class="client-ui">

        <div v-if="loading" class="row justify-content-center py-3" role="status" aria-busy="true">
            <loader /><span class="visually-hidden">{{ __('message.order_loading') }}</span>
        </div>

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

            <!-- Header: what the order is, and the one Renew button -->
            <section class="ui-panel order-head mb-4 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3" aria-labelledby="order-title">
                <div class="min-w-0">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <h2 id="order-title" class="order-name mb-0 text-break">{{ order.product_name || '—' }}</h2>
                        <span v-if="order.current_plan" class="ui-chip ui-chip-brand">{{ order.current_plan }}</span>
                        <span class="ui-chip" :class="statusBadge"><span class="order-dot" aria-hidden="true"></span>{{ statusText }}</span>
                        <span v-if="order.is_cloud" class="ui-chip ui-chip-indigo"><i class="fas fa-cloud" aria-hidden="true"></i>{{ __('message.order_cloud') }}</span>
                    </div>
                    <div class="order-meta d-flex flex-wrap column-gap-3 row-gap-1 mt-1">
                        <span>{{ __('message.order_number') }} <strong class="font-monospace" translate="no">#{{ order.number }}</strong></span>
                        <span>{{ __('message.order_ordered_on') }} <strong>{{ formatDate(order.order_date) }}</strong></span>
                        <span v-if="cloud?.installation_path" class="font-monospace" translate="no">{{ cloud.installation_path }}</span>
                    </div>
                </div>
                <button v-if="order.can_renew" type="button" class="ui-btn ui-btn-primary flex-shrink-0" @click="showRenewModal = true">
                    <i class="fas fa-sync-alt" aria-hidden="true"></i>{{ __('message.order_renew_subscription') }}
                </button>
            </section>

            <div class="row g-4 align-items-start">
                <!-- Left: one menu for every section (a scrolling bar on phones) -->
                <aside class="col-lg-3 order-nav-col">
                    <div class="ui-panel ui-sidenav" role="tablist" aria-orientation="vertical" :aria-label="__('message.order_sections')">
                        <button v-for="t in tabs" :id="`tab-${t.id}`" :key="t.id" type="button" class="ui-sidenav-item" :class="{ active: activeTab === t.id }" role="tab"
                                :aria-selected="activeTab === t.id" :aria-controls="`panel-${t.id}`" @click="openTab(t.id)">
                            <span class="d-flex align-items-center gap-2"><i :class="t.icon" class="fa-fw" aria-hidden="true"></i>{{ t.label }}</span>
                            <span v-if="t.count != null" class="ui-count">{{ t.count }}</span>
                        </button>
                    </div>
                </aside>

                <!-- Right: the open section -->
                <div class="col-lg-9 min-w-0">
                    <!-- Overview: the license key, when things end, the limits, and shortcuts -->
                    <div v-if="activeTab === 'overview'" id="panel-overview" class="d-flex flex-column gap-4" role="tabpanel" aria-labelledby="tab-overview">
                        <div class="row g-4">
                            <div v-if="order.status !== 'Terminated' && order.serial_key" class="col-md">
                                <section class="ui-panel ui-panel-body h-100 d-flex flex-column justify-content-between gap-3" aria-labelledby="license-title">
                                    <div>
                                        <h3 id="license-title" class="ui-title"><i class="fas fa-key" aria-hidden="true"></i>{{ __('message.order_license_key') }}</h3>
                                        <code class="order-license-code font-monospace d-block text-break" translate="no">{{ order.serial_key }}</code>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <button type="button" class="ui-btn" :class="{ 'order-copied': copied }" @click="copyLicense">
                                            <i :class="copied ? 'fas fa-check' : 'far fa-copy'" aria-hidden="true"></i>{{ copied ? __('message.copied') : __('message.copy') }}
                                        </button>
                                        <span class="visually-hidden" aria-live="polite">{{ copied ? __('message.copied') : '' }}</span>
                                        <button v-if="order.can_reissue" type="button" class="ui-btn" :disabled="reissuing" @click="showReissueModal = true">
                                            <i :class="reissuing ? 'fas fa-circle-notch fa-spin' : 'fas fa-redo-alt'" aria-hidden="true"></i>{{ __('message.order_reissue') }}
                                        </button>
                                        <button v-if="order.can_use_license_file" type="button" class="ui-btn ui-btn-brand" :aria-label="__('message.download_license_file')" @click="handleDownloadClick">
                                            <i class="fas fa-file-download" aria-hidden="true"></i>{{ __('message.order_license_file') }}
                                        </button>
                                    </div>
                                </section>
                            </div>
                            <div class="col-md">
                                <section class="ui-panel ui-panel-body h-100" aria-labelledby="renewal-title">
                                    <h3 id="renewal-title" class="ui-title"><i class="far fa-calendar-check" aria-hidden="true"></i>{{ __('message.order_lifecycle') }}</h3>
                                    <!-- When the subscription ends, then any plan date (Updates, Support…) that ends on another day -->
                                    <dl class="order-dates mb-0">
                                        <div class="d-flex justify-content-between gap-2">
                                            <dt>{{ __('message.order_subscription_ends') }}</dt>
                                            <dd :class="{ 'order-yes': !order.license_ends_at }">{{ order.license_ends_at ? formatDate(order.license_ends_at) : __('message.order_date_never') }}</dd>
                                        </div>
                                        <div v-for="d in order.dates ?? []" :key="d.code" class="d-flex justify-content-between gap-2">
                                            <dt>{{ __('message.order_date_until', { name: d.label }) }}</dt>
                                            <dd :class="{ 'order-yes': !d.ends_at }">{{ d.ends_at ? formatDate(d.ends_at) : __('message.order_date_never') }}</dd>
                                        </div>
                                    </dl>

                                    <!-- Auto-renewal: the switch only moves once enabling/disabling succeeds -->
                                    <div v-if="showAutoRenewTab" class="order-autorenew">
                                        <div class="form-check form-switch d-flex justify-content-between align-items-center ps-0 mb-1">
                                            <label class="form-check-label fw-semibold d-flex flex-wrap align-items-center gap-2" for="auto-renew-switch">
                                                {{ __('message.auto_renewal') }}
                                                <span class="ui-chip" :class="AR_CHIP[ar?.state] ?? 'ui-chip-muted'">{{ ar?.state_label ?? __('message.inactive') }}</span>
                                            </label>
                                            <input id="auto-renew-switch" class="form-check-input ms-2" type="checkbox" role="switch"
                                                   :checked="order.is_subscribed" :disabled="renewalBusy" @click.prevent="onAutoRenewToggleClick">
                                        </div>
                                        <template v-if="ar?.state_label && ar.state !== 'cancelled'">
                                            <p v-if="ar.next_charge_at" class="order-rail-note mb-0">
                                                {{ __('message.auto_renewal_next_charge_line', { amount: ar.next_charge_amount ?? '', date: formatDate(ar.next_charge_at), method: ar.payment_method_label ?? '—' }) }}
                                            </p>
                                            <p v-if="ar.status_reason" class="order-rail-note text-danger mb-0">{{ ar.status_reason }}</p>
                                            <div class="d-flex gap-2 mt-2 flex-wrap">
                                                <a v-if="ar.action_url" :href="ar.action_url" target="_blank" rel="noopener" class="btn btn-sm btn-warning">{{ __('message.auto_renewal_approve_payment') }}</a>
                                                <button v-if="ar.state === 'setting_up'" type="button" class="btn btn-sm btn-primary" :disabled="renewalBusy" @click="startV2('enable', { gateway: ar.gateway })">{{ __('message.auto_renewal_finish') }}</button>
                                                <button v-if="ar.can_change_payment_method" type="button" class="btn btn-sm btn-outline-primary" :disabled="renewalBusy" @click="openChangeMethod">{{ __('message.auto_renewal_change_method') }}</button>
                                            </div>
                                        </template>
                                        <p v-else class="order-rail-note mb-0">{{ __('message.auto_renewal_description') }}</p>
                                    </div>
                                    <p v-if="!order.can_renew" class="ui-note mt-3 mb-0">{{ renewUnavailable }}</p>
                                </section>
                            </div>
                        </div>

                        <section v-if="featureLimits.length" class="ui-panel ui-panel-body" aria-labelledby="limits-title">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h3 id="limits-title" class="ui-title mb-0">{{ __('message.order_plan_limits') }}</h3>
                                <button v-if="orderFeatures.length" type="button" class="ui-link" @click="openTab('features')">
                                    {{ __('message.order_view_all_features', { count: orderFeatures.length }) }}<i class="fas fa-arrow-right" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div class="order-limits">
                                <div v-for="item in featureLimits" :key="item.code" class="order-limit">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-1">
                                        <span class="order-limit-label">{{ item.label }}</span>
                                        <span v-if="item.bought" class="ui-chip ui-chip-brand ui-chip-sm flex-shrink-0">{{ __('message.order_feature_bought_more') }}</span>
                                    </div>
                                    <div class="order-limit-value tabular-nums" :class="{ 'order-yes': item.value === null }">{{ item.value === null ? __('message.unlimited') : item.value }}</div>
                                </div>
                            </div>
                        </section>

                        <!-- Shortcuts to the other sections -->
                        <div v-if="shortcuts.length" class="row g-3">
                            <div v-for="s in shortcuts" :key="s.id" class="col-sm-6 col-md">
                                <button type="button" class="ui-panel order-shortcut w-100" @click="openTab(s.id)">
                                    <span class="min-w-0 text-start">
                                        <span class="d-block order-rail-note">{{ s.label }}</span>
                                        <span class="d-block order-shortcut-value text-truncate" :class="{ 'font-monospace': s.mono }">{{ s.value }}</span>
                                    </span>
                                    <i class="fas fa-chevron-right order-shortcut-arrow" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Features & plugins: everything the order has, by category, each with what it is and where it comes from -->
                    <section v-if="activeTab === 'features'" id="panel-features" class="ui-panel ui-panel-body" role="tabpanel" aria-labelledby="tab-features">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-1">
                            <h3 class="order-section-title mb-0">{{ __('message.order_features_plugins') }}</h3>
                            <div v-if="orderFeatures.length" class="ui-search order-feature-search">
                                <i class="fas fa-search" aria-hidden="true"></i>
                                <input v-model="featureSearch" type="search" class="form-control" name="feature_search"
                                       :placeholder="__('message.order_filter_features')" :aria-label="__('message.order_filter_features')" autocomplete="off" spellcheck="false" />
                            </div>
                        </div>
                        <p v-if="orderFeatures.length" class="ui-note mb-3">{{ featureSummary }}</p>
                        <div v-for="group in featureGroups" :key="group.name" class="order-feature-group mb-3">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <h4 class="order-group-name mb-0">{{ group.name }}</h4>
                                <span class="ui-count">{{ group.items.length }}</span>
                            </div>
                            <ul class="row g-2 list-unstyled mb-0">
                                <li v-for="item in groupShown(group)" :key="item.code" class="col-sm-6 col-xl-4">
                                    <div class="order-feature-card h-100">
                                        <div class="d-flex align-items-start justify-content-between gap-2">
                                            <span class="order-feature-name min-w-0">
                                                <i :class="featureIcon(item)" class="order-feature-icon me-2" aria-hidden="true"></i>{{ item.label }}
                                            </span>
                                            <button v-if="item.source === 'addon' && order.has_extras" type="button" class="ui-chip ui-chip-indigo ui-chip-sm btn-reset flex-shrink-0"
                                                    :aria-label="`${__('message.order_feature_addon')}: ${item.label}. ${__('message.order_feature_addon_manage')}`"
                                                    @click="openTab('extras')">{{ __('message.order_feature_addon') }}</button>
                                            <span v-else class="ui-chip ui-chip-sm flex-shrink-0" :class="sourceChip(item).cls">{{ sourceChip(item).text }}</span>
                                        </div>
                                        <div v-if="featureValue(item) !== null" class="order-feature-value">{{ featureValue(item) }}</div>
                                        <p v-if="item.description" class="order-feature-desc mb-0">{{ item.description }}</p>
                                    </div>
                                </li>
                            </ul>
                            <div v-if="group.items.length > FEATURES_SHOWN && !featureSearch" class="order-group-more">
                                <button type="button" class="ui-link" :aria-expanded="!!openGroups[group.name]" @click="openGroups[group.name] = !openGroups[group.name]">
                                    {{ openGroups[group.name] ? __('message.show_less') : __('message.show_all_count', { count: group.items.length }) }}
                                    <i :class="openGroups[group.name] ? 'fas fa-chevron-up' : 'fas fa-chevron-down'" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                        <p v-if="featureSearch && !featureGroups.length" class="ui-note text-center mb-0">{{ __('message.entitlement_no_match') }}</p>
                        <p v-if="!orderFeatures.length" class="text-muted mb-0">{{ __('message.order_no_features') }}</p>
                    </section>

                    <section v-if="activeTab === 'extras' && order.has_extras" id="panel-extras" class="ui-panel ui-panel-body" role="tabpanel" aria-labelledby="tab-extras">
                        <h3 class="order-section-title">{{ __('message.addons') }}</h3>
                        <ExtrasPanel :orderId="orderId" />
                    </section>

                    <section v-if="activeTab === 'installations'" id="panel-installations" class="ui-panel ui-panel-body" role="tabpanel" aria-labelledby="tab-installations">
                        <h3 class="order-section-title">{{ __('message.order_installations') }}</h3>
                        <DataTable :key="`${orderId}-${installKey}`" :url="installationsUrl" :dataColumns="installColumns" :option="installOptions">
                            <template #last_active="{ row }">{{ formatDate(row.last_active) }}</template>
                            <template #version="{ row }">{{ row.version || '—' }}</template>
                        </DataTable>
                    </section>

                    <div v-if="activeTab === 'billing'" id="panel-billing" class="d-flex flex-column gap-4" role="tabpanel" aria-labelledby="tab-billing">
                        <section class="ui-panel ui-panel-body">
                            <h3 class="order-section-title">{{ __('message.invoice_list') }}</h3>
                            <DataTable :key="orderId" :url="invoicesUrl" :dataColumns="invoiceColumns" :option="invoiceOptions">
                                <template #number="{ row }">
                                    <div class="d-flex flex-column align-items-start">
                                        <RouterLink :to="'/my-invoice/' + row.id" class="fw-semibold">{{ row.number || '—' }}</RouterLink>
                                        <span v-if="row.is_renewed" class="badge bg-primary mt-1 w-auto">
                                            {{ __('message.renewed') }}
                                        </span>
                                    </div>
                                </template>
                                <template #date="{ row }">{{ formatDate(row.date) }}</template>
                                <template #status="{ row }">
                                    <span class="badge" :class="invoiceBadge(row.status)">{{ row.status || '—' }}</span>
                                </template>
                                <template #action="{ row }">
                                    <RouterLink :to="'/my-invoice/' + row.id" class="btn btn-sm btn-light"
                                                :aria-label="__('message.view')"
                                                v-tooltip="__('message.view')">
                                        <i class="fas fa-eye" aria-hidden="true"></i>
                                    </RouterLink>
                                </template>
                            </DataTable>
                        </section>
                        <section class="ui-panel ui-panel-body">
                            <h3 class="order-section-title">{{ __('message.payment_receipts') }}</h3>
                            <DataTable :key="orderId" :url="paymentsUrl" :dataColumns="paymentColumns" :option="paymentOptions">
                                <template #invoice_number="{ row }">
                                    <RouterLink v-if="row.invoice_id" :to="'/my-invoice/' + row.invoice_id" class="fw-semibold">{{ row.invoice_number || '—' }}</RouterLink>
                                    <span v-else>{{ row.invoice_number || '—' }}</span>
                                </template>
                                <template #payment_status="{ row }">
                                    <span :class="paymentBadge(row.payment_status)">{{ row.payment_status || '—' }}</span>
                                </template>
                                <template #created_at="{ row }">{{ formatDate(row.created_at) }}</template>
                            </DataTable>
                        </section>
                    </div>

                    <!-- Cloud hosting: the domain, and changing the plan -->
                    <section v-if="activeTab === 'cloud'" id="panel-cloud" class="ui-panel ui-panel-body" role="tabpanel" aria-labelledby="tab-cloud">
                        <h3 class="order-section-title">{{ __('message.order_cloud_hosting') }}</h3>
                        <div v-if="cloudLoading" class="text-center py-2" role="status"><loader /></div>
                        <div v-else-if="cloud" class="row g-3">
                            <div class="col-md-6">
                                <div class="order-box h-100">
                                    <div class="ui-title mb-1">{{ __('message.order_cloud_domain') }}</div>
                                    <div class="order-box-value font-monospace text-break" translate="no">{{ cloud.installation_path || '—' }}</div>
                                    <button type="button" class="ui-btn mt-3" @click="openDomainModal">
                                        <i class="fas fa-globe order-brand-icon" aria-hidden="true"></i>{{ __('message.chg_domain') }}
                                    </button>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="order-box h-100">
                                    <div class="ui-title mb-1">{{ __('message.plan') }}</div>
                                    <div class="order-box-value">{{ cloud.current_plan_name || order.current_plan || '—' }}</div>
                                    <button v-if="!cloud.is_free_plan" type="button" class="ui-btn ui-btn-primary order-box-btn mt-3" @click="openPlanModal">
                                        <i class="fas fa-exchange-alt fa-rotate-90" aria-hidden="true"></i>{{ __('message.upgrade_downgrade_cloud') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </section>

                    <section v-show="activeTab === 'deploy'" id="panel-deploy" class="ui-panel ui-panel-body" role="tabpanel" aria-labelledby="tab-deploy">
                        <DeployWizard v-if="order.can_deploy && order.has_deployable_uploads" :orderId="order.id" :manualGuideUrl="order.manual_install_guide_url" />
                    </section>

                    <section v-if="activeTab === 'whatsapp'" id="panel-whatsapp" class="ui-panel ui-panel-body" role="tabpanel" aria-labelledby="tab-whatsapp">
                        <h3 class="order-section-title"><i class="fab fa-whatsapp order-whatsapp-icon me-2" aria-hidden="true"></i>{{ __('message.whatsapp_signup') }}</h3>
                        <WhatsappPanel :order="order" :active="true" />
                    </section>
                </div>
            </div>

            <!-- ── Change Cloud Domain modal ────────────────────────── -->
            <Modal :showModal="showDomainModal" :onClose="closeDomainModal" :showCloseBtn="false">
                <template #title>
                    <h5 class="modal-title fw-bold">{{ __('message.change_cloud_domain') }}</h5>
                </template>
                <template #fields>
                    <AppAlert componentName="domain-modal" />
                    <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
                        <span class="fw-semibold text-dark">{{ __('message.current_cloud_domain') }}</span>
                        <span class="text-dark">{{ cloud?.installation_path || '—' }}</span>
                    </div>
                    <ClientField type="text" name="newDomain" required
                                 :label="__('message.enter_domain_new_name')"
                                 v-model="domainForm.newDomain"
                                 placeholder="https://billing.custom.com…" autocomplete="off" :spellcheck="false" />
                </template>
                <template #controls>
                    <action-button action="cancel" @click="closeDomainModal" />
                    <action-button action="confirm"
                                   :label="__('message.chg_domain')"
                                   :loading="domainBusy"
                                   :disabled="!domainForm.newDomain"
                                   @click="submitDomain" />
                </template>
            </Modal>

            <!-- ── Upgrade / Downgrade Plan modal ───────────────────── -->
            <Modal :showModal="showPlanModal" :onClose="closePlanModal" :showCloseBtn="false">
                <template #title>
                    <h5 class="modal-title fw-bold">{{ __('message.upgrade_downgrade_cloud_plan') }}</h5>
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
                                   :disabled="!planForm.planId"
                                   @click="submitPlan" />
                </template>
            </Modal>

        <!-- ── Enable Auto Renewal: gateway selection modal ──── -->
        <Modal :showModal="showRenewalModal" :onClose="closeRenewalModal" :showCloseBtn="false">
            <template #title>
                <h5 class="modal-title fw-bold">{{ __('message.auto_renewal') }}</h5>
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
                               :disabled="!selectedGateway"
                               @click="renewalModalMode === 'change' ? startV2('payment-method', { gateway: selectedGateway }) : enableAutoRenewal()" />
            </template>
        </Modal>

        <!-- ── Stripe card modal for renewal ──────────────────── -->
        <Modal :showModal="showStripeRenewalModal" :onClose="closeStripeRenewalModal" :showCloseBtn="false" :showControls="false" classname="modal-md">
            <template #title>
                <div class="d-flex align-items-center justify-content-between w-100 me-3">
                    <h5 class="modal-title fw-bold mb-0">{{ __('message.enter_card_details') }}</h5>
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
                <h5 class="modal-title fw-bold">{{ __('message.are_you_sure') }}</h5>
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

        <!-- ── Disable Auto-Renewal confirmation ─────────────────── -->
        <Modal :showModal="showDisableRenewalModal" :onClose="closeDisableRenewalModal" :showCloseBtn="false">
            <template #title>
                <h5 class="modal-title fw-bold">{{ __('message.disable_auto_renewal') }}</h5>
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
                <h5 class="modal-title fw-bold">{{ __('message.localized_license') }}</h5>
            </template>
            <template #fields>
                <AppAlert componentName="license-binding-modal" />
                <p class="text-muted mb-3">{{ __('message.activation_code_tooltip') }}</p>
                <ClientField type="textarea" :rows="4" name="bindingActivationCode" required
                             :label="__('message.activation_code')"
                             v-model="bindingForm.activationCode"
                             :placeholder="__('message.enter_activation_code')" autocomplete="off" />
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeBindingModal" />
                <action-button action="confirm"
                               :label="__('message.save_and_download')"
                               :loading="bindingBusy"
                               :disabled="!bindingForm.activationCode"
                               @click="submitBinding" />
            </template>
        </Modal>

        <!-- ── Pick which license file to download (main product + entitled add-ons) ── -->
        <Modal :showModal="showDownloadModal" :onClose="closeDownloadModal" :showCloseBtn="false" classname="modal-dialog-scrollable download-license-modal">
            <template #title>
                <h5 class="modal-title fw-bold">{{ __('message.localized_license') }}</h5>
            </template>
            <template #fields>
                <div class="download-section-label">{{ __('message.product') }}</div>
                <ul class="list-group mb-3">
                    <li class="list-group-item d-flex align-items-center justify-content-between">
                        <span>{{ order?.product_name || __('message.product') }}</span>
                        <button type="button" class="btn btn-light btn-sm table_btn" :aria-label="__('message.download')" @click="selectDownload(null)">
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
                            <span>{{ plugin.name }}</span>
                            <button type="button" class="btn btn-light btn-sm table_btn" :aria-label="__('message.download')" @click="selectDownload(plugin.id)">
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
import { ref, reactive, computed, watch } from 'vue'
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
import DeployWizard from './components/DeployWizard.vue'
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
const activeTab = ref('')
const order     = ref(null)

// The menu's sections, in order (each when it applies). Overview opens first.
const tabs = computed(() => {
    const o = order.value
    if (!o) return []
    const live = o.status !== 'Terminated'
    return [
        { id: 'overview', icon: 'fas fa-th-large', label: __('message.order_overview'), count: null },
        live && { id: 'features', icon: 'fas fa-sliders-h', label: __('message.order_features_plugins'), count: orderFeatures.value.length || null },
        live && o.has_extras && { id: 'extras', icon: 'fas fa-puzzle-piece', label: __('message.addons'), count: addonCount.value || null },
        live && { id: 'installations', icon: 'fas fa-server', label: __('message.order_installations'), count: o.installations_count ?? null },
        { id: 'billing', icon: 'fas fa-receipt', label: __('message.order_invoices_receipts'), count: o.invoices_count || null },
        live && showCloudTab.value && { id: 'cloud', icon: 'fas fa-cloud', label: __('message.order_cloud_hosting'), count: null },
        live && o.can_deploy && o.has_deployable_uploads && { id: 'deploy', icon: 'fas fa-rocket', label: __('message.deploy'), count: null },
        live && o.whatsapp_enabled && { id: 'whatsapp', icon: 'fab fa-whatsapp', label: __('message.order_whatsapp'), count: null },
    ].filter(Boolean)
})

// Overview shortcuts: a one-line summary of each other section that has one.
const shortcuts = computed(() => {
    const o = order.value
    const has = id => tabs.value.some(t => t.id === id)
    return [
        has('extras') && { id: 'extras', label: __('message.addons'), value: addonCount.value },
        has('installations') && { id: 'installations', label: __('message.order_installations'), value: o.installations_count ?? 0 },
        { id: 'billing', label: __('message.invoices'), value: o.invoices_count ?? 0 },
        has('cloud') && cloud.value?.installation_path && { id: 'cloud', label: __('message.order_cloud_domain'), value: cloud.value.installation_path, mono: true },
    ].filter(Boolean)
})

// Old links (?tab=invoice, ?tab=license…) open where that content now lives.
const OLD_TABS = { invoice: 'billing', receipt: 'billing', license: 'overview', 'auto-renew': 'overview', users: '' }
function pickTab(wanted) {
    const id = OLD_TABS[wanted] ?? wanted
    return tabs.value.some(t => t.id === id) ? id : (tabs.value[0]?.id ?? '')
}

function openTab(id) {
    activeTab.value = id
}

// Mirror the open tab in ?tab= so reload/back/share land on it (the first tab = no param).
watch(activeTab, (tab) => {
    if (!tab || (route.query.tab || tabs.value[0]?.id) === tab) return
    const { tab: _omit, ...query } = route.query
    router.replace({ query: tab === tabs.value[0]?.id ? query : { ...query, tab } })
})

// The order's state as a coloured badge; "Executed" reads as Active to a customer.
const statusBadge = computed(() => ({
    Terminated: 'ui-chip-danger',
    Executed: 'ui-chip-success',
}[order.value?.status] ?? 'ui-chip-muted'))
const statusText = computed(() => (order.value?.status === 'Executed' ? __('message.active') : (order.value?.status || '—')))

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
const featureGroups = computed(() => {
    const q = featureSearch.value.trim().toLowerCase()
    return groupByCategory(orderFeatures.value.filter(i => !q || [i.label, i.category, i.description].some(t => String(t ?? '').toLowerCase().includes(q))))
})
// Every feature the order has (on/off ones and limits), for the Features tab.
const orderFeatures = computed(() => includedEntitlements.value)
const featureSummary = computed(() => {
    const count = source => orderFeatures.value.filter(i => i.source === source).length
    return [
        __('message.order_features_count', { count: orderFeatures.value.length }),
        count('addon') && __('message.order_addons_count', { count: count('addon') }),
        count('trial') && __('message.order_trials_count', { count: count('trial') }),
    ].filter(Boolean).join(' · ')
})
const PLUGINS = 'Plugins'
const featureIcon = item => (item.category === PLUGINS ? 'fas fa-puzzle-piece' : item.type === 'boolean' ? 'fas fa-check order-yes' : 'fas fa-sliders-h')
// A limit or choice reads as its value; an empty number is unlimited. On/off features have none.
const featureValue = item => (item.type === 'boolean' ? null
    : item.type === 'number' && item.value === null ? __('message.unlimited')
    : String(item.value))
const sourceChip = item => ({
    addon: { text: __('message.order_feature_addon'), cls: 'ui-chip-indigo' },
    trial: { text: __('message.order_feature_trial_until', { date: formatDate(item.until) }), cls: 'ui-chip-brand' },
    gift:  { text: __('message.order_feature_given'), cls: 'ui-chip-success' },
}[item.source] ?? { text: __('message.order_feature_in_plan'), cls: 'ui-chip-muted' })
const groupShown = group => (featureSearch.value || openGroups[group.name] ? group.items : group.items.slice(0, FEATURES_SHOWN))

// Only what the customer has: features that are on, and every limit/choice with a value.
const includedEntitlements = computed(() => (order.value?.entitlements ?? [])
    .filter(e => (e.type === 'boolean' ? e.value : e.type === 'number' || (e.value !== null && e.value !== '')))) // a number's null is unlimited
// Limits (agents, storage…) read as chips on the overview; the Features tab folds each category after a few.
const FEATURES_SHOWN = 8
const featureLimits   = computed(() => includedEntitlements.value.filter(e => e.type !== 'boolean'))
// The on/off features grouped by category (no category = Features), in the order they come.
const groupByCategory = list => [...list.reduce((m, i) => {
    const name = i.category || __('message.features')
    return m.set(name, [...(m.get(name) ?? []), i])
}, new Map())].map(([name, items]) => ({ name, items }))
// How many add-ons the order has (bought features or extra units).
const addonCount = computed(() => (order.value?.entitlements ?? []).filter(e => e.bought).length)
const installationsUrl = computed(() => `/get-my-installations/${orderId.value}`)
const invoicesUrl      = computed(() => `/get-my-invoices/${orderId.value}/${userId}`)
const paymentsUrl      = computed(() => `/get-my-payment-client/${orderId.value}/${userId}`)


const installColumns = ['installation_path', 'installation_ip', 'version', 'last_active']
const installOptions = reactive({
    headings: {
        installation_path: () => __('message.installation_path'),
        installation_ip:   () => __('message.installation_ip'),
        version:           () => __('message.version'),
        last_active:       () => __('message.last_active'),
    },
    columnsClasses: {
        installation_path: 'dt-text',
        installation_ip:   'dt-code',
        version:            'dt-code',
        last_active:        'dt-date',
    },
    sortable:   ['installation_path', 'installation_ip', 'last_active'],
    filterable: true,
})

const invoiceColumns = ['number', 'date', 'grand_total', 'status', 'action']
const invoiceOptions = reactive({
    headings: {
        number:      () => __('message.invoice_no'),
        date:        () => __('message.date'),
        grand_total: () => __('message.grand_total'),
        status:      () => __('message.status'),
        action:      () => __('message.actions'),
    },
    columnsClasses: {
        number:      'dt-number',
        date:        'dt-date',
        grand_total: 'dt-amount',
        status:      'dt-status',
        action:      'dt-action',
    },
    sortable:   ['number', 'date'],
    filterable: true,
})

const paymentColumns = ['invoice_number', 'amount', 'payment_method', 'payment_status', 'created_at']
const paymentOptions = reactive({
    headings: {
        invoice_number: () => __('message.invoice_no'),
        amount:         () => __('message.total'),
        payment_method: () => __('message.method'),
        payment_status: () => __('message.status'),
        created_at:     () => __('message.payment_date'),
    },
    columnsClasses: {
        invoice_number: 'dt-number',
        amount:         'dt-amount',
        payment_method: 'dt-code',
        payment_status: 'dt-status',
        created_at:     'dt-date',
    },
    sortable:   ['payment_status', 'created_at'],
    filterable: true,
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
const AR_CHIP             = { active: 'ui-chip-success', setting_up: 'ui-chip-brand', action_required: 'ui-chip-danger', past_due: 'ui-chip-danger' }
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
    if (selectedGateway.value) return startV2('enable', { gateway: selectedGateway.value })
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

function invoiceBadge(status) {
    const s = (status ?? '').toLowerCase()
    if (s === 'paid' || s === 'success')   return 'bg-success'
    if (s === 'pending' || s === 'unpaid') return 'bg-warning text-dark'
    if (s === 'partially paid')            return 'bg-info text-dark'
    if (s === 'cancelled')                 return 'bg-danger'
    if (s === 'overdue')                   return 'bg-danger'
    return 'bg-secondary'
}

function paymentBadge(status) {
    const s = (status ?? '').toLowerCase()
    if (s === 'success') return 'badge bg-success'
    if (s === 'pending') return 'badge bg-warning text-dark'
    if (s === 'failed')  return 'badge bg-danger'
    return 'badge bg-secondary'
}

async function copyLicense() {
    const code = order.value?.serial_key
    if (!code) return
    try {
        await navigator.clipboard.writeText(code)
        copied.value = true
        setTimeout(() => { copied.value = false }, 2000)
    } catch { /* ignore */ }
}

/* ── Reissue license ──────────────────────────────────────── */
const reissuing  = ref(false)
const installKey = ref(0)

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
        installKey.value++   // refresh installations table
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        reissuing.value = false
        showReissueModal.value = false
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
    if (!bindingForm.activationCode) return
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
    showDomainModal.value = true
}
function closeDomainModal() { showDomainModal.value = false; alertStore.unsetAlert() }

async function submitDomain() {
    if (!cloud.value) return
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
    if (!cloud.value || !planForm.planId) return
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
        await loadPluginLicenses()
    } catch (e) {
        if (seq === loadSeq) errorHandler(e, 'client-page')
    } finally {
        if (seq === loadSeq) loading.value = false
    }
}, { immediate: true })
</script>
