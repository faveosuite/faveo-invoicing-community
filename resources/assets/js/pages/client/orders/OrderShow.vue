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
                                                <span class="ui-chip" :class="['active', 'pending', 'enabled'].includes(order.auto_renew_state) ? 'ui-chip-success' : 'ui-chip-muted'">
                                                    <template v-if="order.auto_renew_state === 'active'">{{ __('message.active') }}</template>
                                                    <template v-else-if="order.auto_renew_state === 'pending'">{{ __('message.pending_authorization') }}</template>
                                                    <template v-else-if="order.auto_renew_state === 'enabled'">{{ __('message.enabled') }}</template>
                                                    <template v-else>{{ __('message.inactive') }}</template>
                                                </span>
                                            </label>
                                            <input id="auto-renew-switch" class="form-check-input ms-2" type="checkbox" role="switch"
                                                   :checked="order.is_subscribed" :disabled="renewalBusy" @click.prevent="onAutoRenewToggleClick">
                                        </div>
                                        <p v-if="order.is_subscribed && order.autorenew_log" class="order-rail-note text-capitalize mb-0">
                                            {{ order.autorenew_log.payment_method }} · {{ __('message.subscription_enabled_date') }} {{ formatDate(order.autorenew_log.date) }}
                                        </p>
                                        <p v-else class="order-rail-note mb-0">{{ __('message.auto_renewal_description') }}</p>
                                    </div>
                                    <p v-if="!order.can_renew" class="ui-note mt-3 mb-0">{{ renewUnavailable }}</p>
                                </section>
                            </div>
                        </div>

                        <section v-if="featureLimits.length" class="ui-panel ui-panel-body" aria-labelledby="limits-title">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h3 id="limits-title" class="ui-title mb-0">{{ __('message.order_plan_limits') }}</h3>
                                <button v-if="featureSwitches.length" type="button" class="ui-link" @click="openTab('features')">
                                    {{ __('message.order_view_all_features', { count: featureSwitches.length }) }}<i class="fas fa-arrow-right" aria-hidden="true"></i>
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

                    <!-- Features & plugins: a filter, and each category folded to its first few -->
                    <section v-if="activeTab === 'features'" id="panel-features" class="ui-panel ui-panel-body" role="tabpanel" aria-labelledby="tab-features">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3">
                            <h3 class="order-section-title mb-0">{{ __('message.order_features_plugins') }}</h3>
                            <div v-if="featureSwitches.length" class="ui-search order-feature-search">
                                <i class="fas fa-search" aria-hidden="true"></i>
                                <input v-model="featureSearch" type="search" class="form-control" name="feature_search"
                                       :placeholder="__('message.order_filter_features')" :aria-label="__('message.order_filter_features')" autocomplete="off" spellcheck="false" />
                            </div>
                        </div>
                        <div v-for="group in featureGroups" :key="group.name" class="order-feature-group mb-3">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <h4 class="order-group-name mb-0">{{ group.name }}</h4>
                                <span class="ui-count">{{ group.items.length }}</span>
                            </div>
                            <ul class="row g-2 list-unstyled mb-0">
                                <li v-for="item in groupShown(group)" :key="item.code" class="col-sm-6 col-xl-4">
                                    <span class="order-feature d-flex align-items-center justify-content-between gap-2">
                                        <span class="min-w-0 text-truncate"><i class="fas fa-check order-yes me-2" aria-hidden="true"></i>{{ item.label }}</span>
                                        <button v-if="item.bought && order.has_extras" type="button" class="ui-chip ui-chip-indigo ui-chip-sm btn-reset"
                                                :aria-label="`${__('message.order_feature_addon')}: ${item.label}. ${__('message.order_feature_addon_manage')}`"
                                                @click="openTab('extras')">{{ __('message.order_feature_addon') }}</button>
                                        <span v-else-if="item.bought" class="ui-chip ui-chip-indigo ui-chip-sm">{{ __('message.order_feature_addon') }}</span>
                                    </span>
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
                        <p v-if="!featureSwitches.length" class="text-muted mb-0">{{ __('message.order_no_features') }}</p>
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
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeRenewalModal" />
                <action-button action="confirm" icon="fas fa-toggle-on"
                               :label="__('message.enable')"
                               :loading="renewalBusy"
                               :disabled="!selectedGateway"
                               @click="enableAutoRenewal" />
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
                        <label for="renewal-card-number" class="form-label mb-1" @click="renewalCardNumber?.focus()">{{ __('message.card_number') }}</label>
                        <div id="renewal-card-number" class="form-control h-auto py-3" :class="{ 'is-invalid': renewalCardErrors.number }"></div>
                        <div v-if="renewalCardErrors.number" class="invalid-feedback d-block">{{ renewalCardErrors.number }}</div>
                    </div>

                    <div class="row g-3 mb-4">
                        <div class="col-6">
                            <label for="renewal-card-expiry" class="form-label mb-1" @click="renewalCardExpiry?.focus()">{{ __('message.expiry_date') }}</label>
                            <div id="renewal-card-expiry" class="form-control h-auto py-3" :class="{ 'is-invalid': renewalCardErrors.expiry }"></div>
                            <div v-if="renewalCardErrors.expiry" class="invalid-feedback d-block">{{ renewalCardErrors.expiry }}</div>
                        </div>
                        <div class="col-6">
                            <label for="renewal-card-cvc" class="form-label mb-1" @click="renewalCardCvc?.focus()">{{ __('message.cvc') }}</label>
                            <div id="renewal-card-cvc" class="form-control h-auto py-3" :class="{ 'is-invalid': renewalCardErrors.cvc }"></div>
                            <div v-if="renewalCardErrors.cvc" class="invalid-feedback d-block">{{ renewalCardErrors.cvc }}</div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center border rounded px-2 py-2 mb-3">
                        <span class="fw-bold text-color-dark">{{ __('message.total') }}</span>
                        <span class="fw-bold text-color-dark">{{ renewalSymbol }}{{ renewalAmount }}</span>
                    </div>

                    <button type="button" class="btn btn-primary w-100 py-2 fw-bold text-uppercase"
                            :disabled="stripeRenewalBusy" @click="payRenewalStripe">
                        <span v-if="stripeRenewalBusy" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
                        {{ stripeRenewalBusy ? __('message.please_wait') : __('message.pay_now') }}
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
        <RenewModal v-model:show="showRenewModal" :order="order" />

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
        live && { id: 'features', icon: 'fas fa-sliders-h', label: __('message.order_features_plugins'), count: featureSwitches.value.length || null },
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
    return groupByCategory(featureSwitches.value.filter(i => !q || i.label.toLowerCase().includes(q) || String(i.category ?? '').toLowerCase().includes(q)))
})
const groupShown = group => (featureSearch.value || openGroups[group.name] ? group.items : group.items.slice(0, FEATURES_SHOWN))

// Only what the customer has: features that are on, and every limit/choice with a value.
const includedEntitlements = computed(() => (order.value?.entitlements ?? [])
    .filter(e => (e.type === 'boolean' ? e.value : e.type === 'number' || (e.value !== null && e.value !== '')))) // a number's null is unlimited
// Limits (agents, storage…) read as chips; on/off features as a checklist, folded after a few.
const FEATURES_SHOWN = 8
const featureLimits   = computed(() => includedEntitlements.value.filter(e => e.type !== 'boolean'))
const featureSwitches = computed(() => includedEntitlements.value.filter(e => e.type === 'boolean'))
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
const showAutoRenewTab  = computed(() => !!order.value?.autorenewal_enabled && !!order.value?.can_renew)

/* ── Auto Renewal ─────────────────────────────────────────── */
const showRenewalModal = ref(false)
const renewalBusy      = ref(false)
const selectedGateway  = ref('')

// The click is prevented so the native checkbox never flips on its own —
// enabling needs a gateway pick + card verification, disabling needs
// confirmation, so the switch only visually moves once order.is_subscribed
// itself changes (on modal success), not just because it was clicked.
function onAutoRenewToggleClick() {
    if (order.value?.is_subscribed) {
        showDisableRenewalModal.value = true
    } else {
        showRenewalModal.value = true
    }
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
const renewalCardErrors      = reactive({ number: '', expiry: '', cvc: '' })
const renewalCardComplete    = reactive({ number: false, expiry: false, cvc: false })
let stripeRenewal    = null
let renewalCardNumber = null
let renewalCardExpiry = null
let renewalCardCvc    = null

function loadScript(src) {
    return new Promise((resolve, reject) => {
        if (document.querySelector(`script[src="${src}"]`)) return resolve()
        const s = document.createElement('script')
        s.src = src
        s.onload = resolve
        s.onerror = () => reject(new Error('Failed to load ' + src))
        document.head.appendChild(s)
    })
}

function closeRenewalModal() {
    alertStore.unsetAlert()
    showRenewalModal.value = false
    selectedGateway.value  = ''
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
        order.value.is_subscribed    = false
        order.value.autorenew_status = false
        order.value.auto_renew_state = 'inactive'
        successHandler(res, 'client-page')
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        renewalBusy.value = false
    }
}

async function enableAutoRenewal() {
    if (!selectedGateway.value) return
    renewalBusy.value = true
    try {
        if (selectedGateway.value === 'razorpay') {
            const { data } = await http.post(`/auto-renewal/${orderId.value}/razorpay/order`)
            closeRenewalModal()
            await openRenewalRazorpayPopup(data.data)
        } else {
            closeRenewalModal()
            await openRenewalStripeModal()
        }
    } catch (e) {
        alertStore.setAlert({
            message: e?.response?.data?.message ?? __('message.something_went_wrong'),
            type: 'danger',
            component_name: 'auto-renew-modal',
        })
        showRenewalModal.value = true
    } finally {
        renewalBusy.value = false
    }
}

async function openRenewalRazorpayPopup(config) {
    await loadScript('https://checkout.razorpay.com/v1/checkout.js')
    // Opens directly against the already-created subscription (config.subscription_id)
    // instead of a one-time order — the customer authorizes the recurring mandate
    // right here, in one payment, instead of a separate verification charge now
    // plus a second authorization step later via an emailed link.
    const options = { ...config }
    options.handler = async (response) => {
        renewalBusy.value = true
        loaderStore.startLoader('renewal-verify')
        try {
            const res = await http.post(`/auto-renewal/${orderId.value}/razorpay/confirm`, {
                razorpay_subscription_id: response.razorpay_subscription_id,
                razorpay_payment_id:      response.razorpay_payment_id,
                razorpay_signature:       response.razorpay_signature,
            })
            order.value.is_subscribed    = true
            // This popup *is* the authorization — no further step needed.
            order.value.auto_renew_state = 'active'
            successHandler(res, 'client-page')
        } catch (e) {
            errorHandler(e, 'client-page')
        } finally {
            renewalBusy.value = false
            loaderStore.stopLoader('renewal-verify')
        }
    }
    options.modal = { ondismiss: () => { renewalBusy.value = false } }
    new globalThis.Razorpay(options).open()
}

let renewalClientSecret    = null
let renewalPaymentIntentId = null
const renewalAmount        = ref('')
const renewalSymbol        = ref('')

async function openRenewalStripeModal() {
    const { data } = await http.post(`/auto-renewal/${orderId.value}/stripe/session`)
    renewalClientSecret    = data.data.client_secret
    renewalPaymentIntentId = data.data.payment_intent_id
    renewalAmount.value    = data.data.display_amount ?? ''
    renewalSymbol.value    = data.data.currency_symbol ?? ''

    // Intent already succeeded on a prior idempotent attempt — skip card entry.
    if (data.data.status === 'succeeded') {
        await finalizeRenewalStripe()
        return
    }

    await loadScript('https://js.stripe.com/v3/')
    stripeRenewal = globalThis.Stripe(data.data.publishable_key)
    const elements = stripeRenewal.elements()

    Object.assign(renewalCardErrors,   { number: '', expiry: '', cvc: '' })
    Object.assign(renewalCardComplete, { number: false, expiry: false, cvc: false })
    alertStore.unsetAlert()
    showStripeRenewalModal.value = true

    await new Promise(r => setTimeout(r, 100))

    const style = {
        base: { fontSize: '15px', color: '#32325d', fontFamily: 'inherit', '::placeholder': { color: '#aab7c4' } },
        invalid: { color: '#dc3545' },
    }
    renewalCardNumber = elements.create('cardNumber', { showIcon: true, style })
    const cardExpiry  = renewalCardExpiry = elements.create('cardExpiry', { style })
    const cardCvc     = renewalCardCvc    = elements.create('cardCvc', { style })

    renewalCardNumber.mount('#renewal-card-number')
    cardExpiry.mount('#renewal-card-expiry')
    cardCvc.mount('#renewal-card-cvc')

    const bind = (el, key) => el.on('change', e => {
        renewalCardErrors[key]   = e.error ? e.error.message : ''
        renewalCardComplete[key] = e.complete
    })
    bind(renewalCardNumber, 'number')
    bind(cardExpiry, 'expiry')
    bind(cardCvc, 'cvc')
}

async function payRenewalStripe() {
    if (!renewalCardComplete.number) renewalCardErrors.number = renewalCardErrors.number || __('message.card_number_required')
    if (!renewalCardComplete.expiry) renewalCardErrors.expiry = renewalCardErrors.expiry || __('message.expiry_required')
    if (!renewalCardComplete.cvc)    renewalCardErrors.cvc    = renewalCardErrors.cvc    || __('message.cvc_required')
    if (!renewalCardComplete.number || !renewalCardComplete.expiry || !renewalCardComplete.cvc) return

    stripeRenewalBusy.value = true
    alertStore.unsetAlert()
    try {
        const { paymentIntent, error: confirmError } = await stripeRenewal.confirmCardPayment(
            renewalClientSecret,
            { payment_method: { card: renewalCardNumber } },
        )

        if (confirmError) {
            if (
                confirmError.code === 'payment_intent_unexpected_state' ||
                confirmError.payment_intent?.status === 'succeeded'
            ) {
                await finalizeRenewalStripe()
                return
            }
            closeStripeRenewalModal()
            alertStore.setAlert({ message: confirmError.message, type: 'danger', component_name: 'client-page' })
            stripeRenewalBusy.value = false
            return
        }

        if (paymentIntent?.status === 'succeeded') {
            await finalizeRenewalStripe()
        } else {
            closeStripeRenewalModal()
            alertStore.setAlert({ message: __('message.err_msg'), type: 'danger', component_name: 'client-page' })
            stripeRenewalBusy.value = false
        }
    } catch (e) {
        closeStripeRenewalModal()
        alertStore.setAlert({
            message: e?.response?.data?.message ?? __('message.something_went_wrong'),
            type: 'danger',
            component_name: 'client-page',
        })
        stripeRenewalBusy.value = false
    }
}

async function finalizeRenewalStripe() {
    loaderStore.startLoader('renewal-verify')
    try {
        const res = await http.post(`/auto-renewal/${orderId.value}/stripe/confirm`, {
            payment_intent: renewalPaymentIntentId,
        })
        order.value.is_subscribed    = true
        // From the server: 'pending' until renewal:cron creates the Stripe
        // subscription near expiry, 'active' if one is already live.
        order.value.auto_renew_state = res.data?.data?.auto_renew_state ?? 'pending'
        closeStripeRenewalModal()
        successHandler(res, 'client-page')
    } catch (e) {
        closeStripeRenewalModal()
        alertStore.setAlert({
            message: e?.response?.data?.message ?? __('message.something_went_wrong'),
            type: 'danger',
            component_name: 'client-page',
        })
    } finally {
        stripeRenewalBusy.value = false
        loaderStore.stopLoader('renewal-verify')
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
watch(orderId, async () => {
    // Navigating away (e.g. back to /my-orders) clears the param before this page unmounts.
    if (!orderId.value) return
    loading.value = true
    // Cloud tab data belongs to whichever order was open before — drop it so
    // openCloudTab() re-fetches for the new order instead of reusing it.
    cloud.value = null
    cloudLoaded.value = false
    try {
        const res = await http.get(`/get-my-order/${orderId.value}`)
        order.value = res.data?.data ?? null
        // Open the tab the link asks for (or the first one); the cloud card loads its settings.
        openTab(pickTab(route.query.tab))
        if (showCloudTab.value) loadCloud()
        await loadPluginLicenses()
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        loading.value = false
    }
}, { immediate: true })
</script>

<style scoped>
/* Page-only styles. The shared look (panels, chips, menu, buttons) is in client.css under .client-ui. */
.order-head { padding: 1rem 1.25rem; }
.order-name { font-size: 1.25rem; font-weight: 700; letter-spacing: -.01em; color: var(--ui-text); }
.order-meta { font-size: .75rem; color: var(--ui-muted); }
.order-meta strong { color: #334155; }
.order-dot { width: .4rem; height: .4rem; border-radius: 50%; background: currentColor; }
.order-yes { color: #047857; }
.order-brand-icon { color: var(--ui-brand); }
.order-whatsapp-icon { color: #059669; }
.order-section-title { margin-bottom: 1rem; font-size: 1rem; font-weight: 700; line-height: 1.5; letter-spacing: normal; text-transform: none; color: var(--ui-text); }
/* The menu stays in view while the section scrolls (desktop) */
@media (min-width: 992px) { .order-nav-col { position: sticky; top: 1rem; } }
/* License key */
.order-license-code { padding: .6rem .9rem; background: var(--ui-subtle); border: 1px solid var(--ui-border); border-radius: 12px; color: var(--ui-text); font-size: .875rem; font-weight: 600; letter-spacing: .03em; user-select: all; }
.ui-btn.order-copied { background: #ecfdf5; border-color: #6ee7b7; color: #047857; }
/* End dates and auto-renewal */
.order-dates > div { padding: .4rem 0; border-bottom: 1px solid var(--ui-divider); font-size: .75rem; }
.order-dates > div:last-child { border-bottom: 0; }
.order-dates dt { font-weight: 400; color: var(--ui-muted); }
.order-dates dd { margin: 0; font-weight: 600; color: var(--ui-text); }
.order-dates dd.order-yes { color: #047857; }
.order-autorenew { margin-top: .75rem; padding-top: .75rem; border-top: 1px solid var(--ui-divider); }
.order-autorenew .form-check-label { font-size: .8rem; color: var(--ui-text); }
.order-rail-note { font-size: .75rem; color: var(--ui-muted); }
/* Plan limits: a card per limit */
.order-limits { display: grid; grid-template-columns: repeat(auto-fit, minmax(145px, 1fr)); gap: .65rem; }
.order-limit { display: flex; flex-direction: column; justify-content: space-between; gap: .35rem; padding: .85rem; border: 1px solid var(--ui-border); border-radius: 12px; background: rgba(248, 250, 252, .8); }
.order-limit-label { font-size: .75rem; font-weight: 500; color: var(--ui-muted); }
.order-limit-value { font-size: 1.125rem; font-weight: 700; color: var(--ui-text); }
.order-limit-value.order-yes { color: #047857; }
/* Overview shortcuts */
.order-shortcut { display: flex; align-items: center; justify-content: space-between; gap: .75rem; padding: 1rem; transition: border-color .15s, background-color .15s; }
.order-shortcut:hover { border-color: var(--primary-rgba-40, rgba(0, 136, 204, .4)); background: var(--ui-subtle); }
.order-shortcut-value { margin-top: .15rem; font-size: 1rem; font-weight: 700; color: var(--ui-text); }
.order-shortcut-value.font-monospace { font-size: .8rem; }
.order-shortcut-arrow { color: #94a3b8; font-size: .75rem; }
/* Features by category */
.order-feature-search { width: 100%; max-width: 16rem; }
.order-feature-group { padding: 1rem; border: 1px solid var(--ui-border); border-radius: 12px; }
.order-group-name { font-size: .875rem; font-weight: 600; color: var(--ui-text); }
.order-feature { padding: .45rem .75rem; border-radius: var(--ui-radius-sm); background: rgba(248, 250, 252, .8); color: #1e293b; font-size: .875rem; }
.order-group-more { margin-top: .75rem; padding-top: .6rem; border-top: 1px solid var(--ui-divider); text-align: center; }
/* Cloud: two boxes, domain and plan */
.order-box { display: flex; flex-direction: column; align-items: flex-start; padding: 1rem; border: 1px solid var(--ui-border); border-radius: 12px; background: var(--ui-subtle); }
.order-box-value { font-size: .875rem; font-weight: 700; color: var(--ui-text); }
.ui-btn-primary.order-box-btn { padding: .45rem .9rem; font-size: .75rem; }
.min-w-0 { min-width: 0; }
.form-switch .form-check-input {
    width: 2.5em;
    height: 1.4em;
    cursor: pointer;
}
.download-section-label {
    font-weight: 600;
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #6c757d;
    margin-bottom: 0.5rem;
}
.cost-breakdown { background-color: #e7f4fb; }
.future-credit-callout { background-color: #e6f9ef; border: 1px dashed #1a9d5c; }
.btn-reset { cursor: pointer; }
.tabular-nums { font-variant-numeric: tabular-nums; }
</style>

<!-- Modal.vue teleports to <body>, so scoped styles can't reach its internals -
     this rule targets the unique classname passed to that one modal instance,
     rather than being scoped (which teleport would silently defeat anyway). -->
<style>
.download-license-modal .modal-content {
    max-height: 60vh;
}
</style>
