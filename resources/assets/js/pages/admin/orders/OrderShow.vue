<template>
    <div>
        <AppAlert :componentName="COMPONENT" />

        <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

        <template v-else>
            <!-- Announces "Copied" for the copy buttons -->
            <span class="visually-hidden" aria-live="polite">{{ copyNotice }}</span>

            <!-- One card for the whole order: its header says which order and holds the whole-order actions -->
            <div class="card card-light">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h4 class="card-title m-0 d-flex align-items-center gap-1" translate="no">
                        {{ __('message.order_number_title', { number: order?.number }) }}
                    </h4>
                    <span class="badge" :class="BADGE[statusTone]">{{ __(`message.order_state_${state}`) }}</span>
                    <span class="badge bg-info"><i :class="KIND[kind].icon" class="me-1" aria-hidden="true"></i>{{ __(KIND[kind].label) }}</span>
                    <span v-if="billing.unpaid_count" class="badge bg-danger" tabindex="0" v-tooltip="__('message.order_unpaid_amount', { amount: billing.unpaid })">{{ __('message.order_unpaid_badge') }}</span>
                </div>
                <div class="card-tools d-flex flex-wrap align-items-center gap-1 ms-auto">
                    <template v-if="canRenew">
                        <action-button v-if="!renewBlockedReason" :to="`/orders/${orderId}/renew`" variant="primary" icon="fas fa-rotate" :label="__('message.renew_order')" />
                        <span v-else tabindex="0" v-tooltip="renewBlockedReason" :aria-label="`${__('message.renew_order')}: ${renewBlockedReason}`">
                            <action-button variant="primary" icon="fas fa-rotate" :label="__('message.renew_order')" :disabled="true" />
                        </span>
                    </template>
                    <!-- Asks first (DeleteModal) -->
                    <action-button action="delete" :label="__('message.order_delete_button')" @click="showDeleteModal = true" />
                </div>
            </div>

            <div class="card-body">
            <!-- License ended / ending soon: said once, at the top -->
            <div v-if="term && term.tone !== 'good'" class="alert d-flex align-items-start gap-2" :class="term.tone === 'bad' ? 'alert-danger' : 'alert-warning'" role="status">
                <i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i>
                <div>
                    <strong>{{ term.tone === 'bad' ? __('message.order_alert_ended', { date: term.endText }) : __('message.order_alert_ending', { date: term.endText }) }}</strong>
                    <div class="small">{{ __('message.order_alert_body') }}</div>
                </div>
            </div>

            <!-- The product issues licenses but this order has none: broken data, say so plainly -->
            <div v-if="licenseMissing" class="alert alert-danger d-flex align-items-start gap-2" role="alert">
                <i class="fas fa-key mt-1" aria-hidden="true"></i>
                <div>
                    <strong>{{ __('message.order_license_missing') }}</strong>
                    <div class="small">{{ __('message.order_license_missing_body') }}</div>
                </div>
            </div>

            <div class="row g-3">
                <!-- ── Left: what was ordered, and how the subscription renews ── -->
                <div :class="showLicensePane ? 'col-xl-4 col-lg-5' : 'col-12'">
                    <div class="row g-3">
                        <div :class="showLicensePane ? 'col-12' : 'col-lg-7'">
                            <div class="card card-light h-100 mb-0">
                                <div class="card-header">
                                    <h4 class="card-title"><i class="far fa-file-lines text-secondary me-2" aria-hidden="true"></i>{{ __('message.order_summary') }}</h4>
                                </div>
                                <div class="card-body p-0">
                                    <p v-if="kind === 'service'" class="text-muted small px-3 py-2 mb-0 border-bottom">{{ __('message.order_service_note') }}</p>
                                    <table class="table table-bordered mb-0">
                                        <tbody>
                                            <tr>
                                                <th class="w-25 text-nowrap">{{ __('message.order_no') }}</th>
                                                <td>
                                                    <span class="d-flex align-items-center justify-content-between gap-2">
                                                        <span class="tabular-nums" translate="no">{{ order?.number }}</span>
                                                        <action-button variant="light" class="table_btn" :iconOnly="true" :icon="copiedFlags.number ? 'fas fa-check text-success' : 'fas fa-copy'"
                                                                       :label="__('message.order_copy_number')" v-tooltip="copiedFlags.number ? __('message.copied') : __('message.order_copy_number')"
                                                                       @click="copyText(order?.number, 'number')" />
                                                    </span>
                                                </td>
                                            </tr>
                                            <tr>
                                                <th class="text-nowrap">{{ __('message.product') }}</th>
                                                <td>
                                                    <router-link v-if="order?.product_relation" :to="`/products/${order.product_relation.id}/edit`">{{ order.product_relation.name }}</router-link>
                                                    <template v-else>—</template>
                                                </td>
                                            </tr>
                                            <tr v-if="planName">
                                                <th class="text-nowrap">{{ __('message.plan') }}</th>
                                                <td>
                                                    <router-link v-if="order.subscription.plan.id" :to="`/products/plans/${order.subscription.plan.id}/edit`">{{ planName }}</router-link>
                                                    <template v-else>{{ planName }}</template>
                                                </td>
                                            </tr>
                                            <tr>
                                                <th class="text-nowrap">{{ __('message.customer') }}</th>
                                                <td>
                                                    <router-link v-if="order?.user?.id" :to="`/users/${order.user.id}`">{{ userName }}</router-link>
                                                    <template v-else>{{ userName }}</template>
                                                </td>
                                            </tr>
                                            <tr v-if="order?.user?.email">
                                                <th class="text-nowrap">{{ __('message.email') }}</th>
                                                <td>
                                                    <span class="d-flex align-items-center justify-content-between gap-2">
                                                        <a :href="`mailto:${order.user.email}`" class="text-break">{{ order.user.email }}</a>
                                                        <action-button variant="light" class="table_btn" :iconOnly="true" :icon="copiedFlags.email ? 'fas fa-check text-success' : 'fas fa-copy'"
                                                                       :label="__('message.copy')" v-tooltip="copiedFlags.email ? __('message.copied') : __('message.copy')"
                                                                       @click="copyText(order.user.email, 'email')" />
                                                    </span>
                                                </td>
                                            </tr>
                                            <tr data-test="order-organization">
                                                <th class="text-nowrap" data-test="order-organization-label">{{ __('organizations.client_organization') }}</th>
                                                <td><ClientOrganizations :clientId="order?.user?.id"><template #label /></ClientOrganizations></td>
                                            </tr>
                                            <tr>
                                                <th class="text-nowrap">{{ __('message.order_date') }}</th>
                                                <td class="tabular-nums">{{ order?.created_at ? formatDate(order.created_at) : '—' }}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div :class="showLicensePane ? 'col-12' : 'col-lg-5'">
                            <div class="card card-light h-100 mb-0">
                                <div class="card-header">
                                    <h4 class="card-title"><i class="fas fa-rotate text-secondary me-2" aria-hidden="true"></i>{{ __('message.order_subscription') }}</h4>
                                </div>
                                <div class="card-body p-0">
                                    <table class="table table-bordered mb-0">
                                        <tbody>
                                            <tr v-if="term">
                                                <th scope="row" class="w-25 text-nowrap">{{ __('message.order_subscription_ends') }}</th>
                                                <td>
                                                    <span class="d-flex align-items-center justify-content-between gap-2">
                                                        <span>
                                                            {{ term.endText }}
                                                            <span v-if="term.hint" class="badge ms-1" :class="BADGE[term.tone]">{{ term.hint }}</span>
                                                        </span>
                                                        <action-button action="edit" :label="__('message.order_change_date')"
                                                                       v-tooltip="__('message.order_change_date')" @click="openDate(term.date)" />
                                                    </span>
                                                </td>
                                            </tr>
                                            <!-- Auto-renewal: the switch, its state, then how it charges -->
                                            <tr v-if="canRenew">
                                                <th id="order-auto-renewal-label" class="text-nowrap">{{ __('message.auto_renewal') }}</th>
                                                <td>
                                                    <span class="d-flex align-items-center justify-content-between gap-2">
                                                        <span v-if="autoRenewal?.auto_paused" class="badge bg-secondary" tabindex="0" v-tooltip="__('message.billing_auto_paused_admin')">{{ __('message.billing_auto_paused') }}</span>
                                                        <span v-else-if="autoRenewal?.collection === 'auto'" class="badge" :class="renewBadge">{{ __('message.billing_status_' + autoRenewal.status) }}</span>
                                                        <span v-else class="text-muted">{{ __('message.order_manual_renewal') }}</span>
                                                        <Switch :key="`renew-${switchKey}`" name="auto_renewal" labelledby="order-auto-renewal-label" :value="autoRenewal?.collection === 'auto'"
                                                                :disabled="autoRenewal?.collection !== 'auto' || saving.renewal" :onChange="askRenewalOff" />
                                                    </span>
                                                </td>
                                            </tr>
                                            <template v-if="autoRenewal">
                                                <tr v-for="[label, value, bad] in autoRenewalFacts" :key="label" :class="{ 'table-danger': bad }">
                                                    <th scope="row" class="text-nowrap">{{ label }}</th>
                                                    <td class="text-break">{{ value || '—' }}</td>
                                                </tr>
                                                <tr>
                                                    <th id="order-dunning-exempt-label" class="text-nowrap">{{ __('message.billing_dunning_exempt') }}</th>
                                                    <td><Switch :key="`exempt-${switchKey}`" name="dunning_exempt" labelledby="order-dunning-exempt-label" :value="!!autoRenewal.dunning_exempt"
                                                                :disabled="saving.renewal" :onChange="toggleExempt" /></td>
                                                </tr>
                                            </template>
                                            <tr v-if="!term && !canRenew"><td colspan="2" class="text-muted">{{ __('message.order_no_renewal') }}</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ── Right: the license (or the cloud instance) and how many installs it has ── -->
                <div :class="showLicensePane ? 'col-xl-8 col-lg-7' : 'col-12'">
                    <div v-if="showLicensePane" class="card card-light mb-3">
                        <div class="card-header">
                            <h4 class="card-title d-flex align-items-center gap-2">
                                <span v-if="kind === 'cloud'"><i class="fas fa-cloud text-secondary me-2" aria-hidden="true"></i>{{ __('message.order_cloud_instance') }}</span>
                                <span v-else><i class="fas fa-key text-secondary me-2" aria-hidden="true"></i>{{ __('message.order_license') }}</span>
                                <span v-if="kind === 'cloud'" class="badge" :class="cloudDomain ? 'bg-success' : 'bg-warning text-dark'">{{ cloudDomain ? __('message.active') : __('message.order_cloud_not_ready') }}</span>
                                <span v-else-if="hasLicense" class="badge" :class="order?.license_mode === 'File' ? 'bg-info' : 'bg-secondary'">
                                    {{ order?.license_mode === 'File' ? __('message.order_module_file_license') : __('message.order_module_online_license') }}
                                </span>
                            </h4>
                        </div>
                        <div class="card-body">
                            <!-- Cloud: the instance we host -->
                            <div v-if="kind === 'cloud'" class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                                <div class="min-w-0">
                                    <span class="text-muted small d-block">{{ __('message.order_cloud_domain') }}</span>
                                    <span v-if="cloudDomain" class="fw-bold text-break" translate="no">{{ cloudDomain }}</span>
                                    <span v-else class="text-muted">{{ __('message.order_cloud_not_ready') }}</span>
                                </div>
                                <action-button v-if="cloudDomain" variant="light" size="sm" icon="fas fa-arrow-up-right-from-square" :label="__('message.open')" @click="openCloud" />
                            </div>

                            <!-- Key -->
                            <template v-if="hasLicense">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                                    <div class="min-w-0">
                                        <span class="text-muted small d-block">{{ __('message.order_license_key') }}</span>
                                        <code class="fs-5 text-body text-break" translate="no" :aria-hidden="keyHidden || undefined">{{ keyText }}</code>
                                        <span v-if="keyHidden" class="visually-hidden">{{ __('message.order_key_hidden', { last: keyChunks.at(-1) }) }}</span>
                                    </div>
                                    <div class="d-flex gap-1">
                                        <action-button variant="light" class="table_btn" :iconOnly="true" :icon="keyHidden ? 'far fa-eye' : 'far fa-eye-slash'" :aria-pressed="!keyHidden"
                                                       :label="keyHidden ? __('message.order_show') : __('message.order_hide')" v-tooltip="keyHidden ? __('message.order_show') : __('message.order_hide')"
                                                       @click="keyHidden = !keyHidden" />
                                        <action-button variant="light" class="table_btn" :iconOnly="true" :icon="copied ? 'fas fa-check text-success' : 'fas fa-copy'"
                                                       :label="copied ? __('message.copied') : __('message.copy')" v-tooltip="copied ? __('message.copied') : __('message.copy')"
                                                       @click="copyLicenseCode" />
                                    </div>
                                </div>
                                <p v-if="kind === 'cloud'" class="text-muted small mt-n2">{{ __('message.order_cloud_key_note') }}</p>
                            </template>

                                <!-- Installations: how many are used; the list is in the Installations tab -->
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2" :class="{ 'pb-3 mb-3 border-bottom': kind === 'self_hosted' }">
                                    <div class="flex-grow-1">
                                        <span class="fw-bold">{{ __('message.installations') }}</span>
                                        <span class="ms-2 text-muted">{{ installUsage }}</span>
                                        <div v-if="installLimit" class="progress mt-1" style="height: 6px; max-width: 240px" role="progressbar"
                                             :aria-valuenow="installs.length" aria-valuemin="0" :aria-valuemax="installLimit" :aria-label="installUsage">
                                            <div class="progress-bar bg-success" :style="{ width: `${Math.min(100, installs.length / installLimit * 100)}%` }"></div>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <action-button v-if="hasLicense" variant="light" size="sm" icon="fas fa-pen" :label="__('message.order_edit_limit')" @click="openLicenseEditModal" />
                                    </div>
                                </div>

                                <!-- Localized license: a file on their server instead of online checks -->
                                <template v-if="kind === 'self_hosted'">
                                    <div class="d-flex justify-content-between align-items-center gap-2">
                                        <span id="order-license-mode-label" class="fw-bold">{{ __('message.localized_license') }}</span>
                                        <Switch :key="`mode-${switchKey}`" name="license_mode" labelledby="order-license-mode-label" :value="order?.license_mode === 'File'"
                                                :disabled="saving.licenseMode" :onChange="askLicenseMode" />
                                    </div>
                                    <p class="text-muted small mb-0 mt-1">{{ __('message.order_localized_hint') }}</p>
                                    <!-- File mode: activate on the server first, then the files can be downloaded -->
                                    <div v-if="order?.license_mode === 'File'" class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2">
                                        <div class="min-w-0">
                                            <span class="badge" :class="isLicenseBound() ? 'bg-success' : 'bg-warning text-dark'">
                                                {{ isLicenseBound() ? __('message.localized_activated') : __('message.localized_not_activated') }}
                                            </span>
                                            <span v-if="isLicenseBound()" class="ms-1 text-break" translate="no">{{ boundHost }}</span>
                                            <div class="small text-muted mt-1">{{ isLicenseBound() ? __('message.localized_files_hint') : __('message.localized_activate_hint') }}</div>
                                        </div>
                                        <div class="d-flex flex-wrap gap-1">
                                            <action-button v-if="isLicenseBound()" variant="light" size="sm" icon="fas fa-server" :label="__('message.localized_change_server')" @click="openLicenseModal('activate')" />
                                            <action-button v-if="isLicenseBound()" variant="light" size="sm" icon="fas fa-download" :label="__('message.localized_download_files')" @click="openLicenseModal('files')" />
                                            <action-button v-else variant="primary" size="sm" icon="fas fa-key" :label="__('message.localized_activate')" @click="openLicenseModal('activate')" />
                                        </div>
                                    </div>
                                </template>
                        </div>
                    </div>
                    <!-- ── The long lists, under the license so the column has no gap ── -->
                    <div id="order-tabs" class="card card-light mb-0">
                        <div class="card-header p-0 border-bottom-0">
                            <ul class="nav nav-tabs px-2 pt-2" role="tablist" @keydown="onTabKeys($event, tabs.map(t => t.key), tab, selectTab, 'order-tab-')">
                                <li v-for="t in tabs" :key="t.key" class="nav-item" role="presentation">
                                    <a href="#" class="nav-link" :class="{ active: tab === t.key }" role="tab"
                                       :id="`order-tab-${t.key}`" :aria-controls="`order-panel-${t.key}`"
                                       :aria-selected="tab === t.key" :tabindex="tab === t.key ? 0 : -1" @click.prevent="selectTab(t.key)">
                                        {{ t.label }}
                                        <span v-if="t.count !== undefined" class="badge bg-secondary ms-1">{{ t.count }}</span>
                                    </a>
                                </li>
                            </ul>
                        </div>
                        <div class="card-body">
                            <!-- Installations: the servers using a spot now, or every server ever seen -->
                            <div v-if="tabs.some(t => t.key === 'installations')" v-show="tab === 'installations'" id="order-panel-installations" role="tabpanel" aria-labelledby="order-tab-installations">
                                <!-- Same tabs as the row above, one size down -->
                                <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3 border-bottom">
                                    <ul class="nav nav-tabs border-bottom-0" role="tablist" :aria-label="__('message.installations')">
                                        <li v-for="t in installTabs" :key="t.key" class="nav-item" role="presentation">
                                            <a href="#" class="nav-link py-1 px-3 small" :class="{ active: installTab === t.key }" role="tab" :aria-selected="installTab === t.key"
                                               @click.prevent="selectInstallTab(t.key)">
                                                {{ t.label }}
                                                <span v-if="t.count !== null" class="badge bg-secondary ms-1">{{ t.count }}</span>
                                            </a>
                                        </li>
                                    </ul>
                                    <div class="d-flex flex-wrap align-items-center gap-2 pb-1">
                                        <span class="text-muted">{{ installUsage }}</span>
                                        <!-- Frees every spot at once -->
                                        <action-button v-if="canReissue && installs.length" variant="light" size="sm" icon="fas fa-redo-alt" :label="__('message.order_install_reset_all')"
                                                       v-tooltip="__('message.reissuing_license')" @click="showReissueModal = true" />
                                    </div>
                                </div>
                                <div v-show="installTab === 'current'" id="installs-panel-current">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-striped table-bordered align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th>{{ __('message.installation_path') }}</th>
                                                    <th>{{ __('message.version') }}</th>
                                                    <th>{{ __('message.status') }} <ToolTip :message="installStatusHint" size="small" /></th>
                                                    <th>{{ __('message.last_active') }}</th>
                                                    <th v-if="kind === 'self_hosted'">{{ __('message.action') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr v-for="i in installs" :key="i.id">
                                                    <td class="text-break" translate="no">
                                                        {{ i.domain || i.ip || '—' }}
                                                        <small v-if="i.domain && i.ip" class="d-block text-muted">{{ i.ip }}</small>
                                                    </td>
                                                    <td class="tabular-nums" translate="no">{{ i.version || '—' }}</td>
                                                    <td><span class="badge" :class="INSTALL_STATUS[i.status].class">{{ __(INSTALL_STATUS[i.status].label) }}</span></td>
                                                    <td class="text-nowrap tabular-nums">{{ i.last_active ? formatDateTime(i.last_active) : __('message.order_install_never_seen') }}</td>
                                                    <!-- A cloud install is our hosted instance: not unbound from here -->
                                                    <td v-if="kind === 'self_hosted'">
                                                        <action-button variant="light" class="table_btn" icon="fas fa-link-slash" :iconOnly="true"
                                                                       :label="`${__('message.order_unbind')} ${i.domain || i.ip}`" v-tooltip="__('message.order_unbind')" @click="unbinding = i" />
                                                    </td>
                                                </tr>
                                                <!-- Empty, like every other table -->
                                                <tr v-if="!installs.length">
                                                    <td :colspan="kind === 'self_hosted' ? 5 : 4" class="text-center text-muted">{{ __('message.order_not_installed_hint') }}</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                                <!-- Every server that ever checked in, newest first; loads on first open -->
                                <div v-if="historySeen" v-show="installTab === 'history'" id="installs-panel-history">
                                    <DataTable ref="historyTable" :url="`${baseUrl}/get-installation-details/${orderId}`" :dataColumns="historyColumns" :option="historyTableOptions" />
                                </div>
                            </div>

                            <!-- Tables mount on first visit -->
                            <div v-if="seen.invoices" v-show="tab === 'invoices'" id="order-panel-invoices" role="tabpanel" aria-labelledby="order-tab-invoices">
                                <DataTable :url="`${baseUrl}/getOrderInvoices/${orderId}`" :dataColumns="invoiceColumns" :option="invoiceTableOptions" />
                            </div>

                            <div v-if="seen.payments" v-show="tab === 'payments'" id="order-panel-payments" role="tabpanel" aria-labelledby="order-tab-payments">
                                <DataTable :url="`${baseUrl}/getOrderPayments/${orderId}`" :dataColumns="paymentColumns" :option="paymentTableOptions" />
                            </div>

                            <!-- Every right the order gives: numbers, on/off, dates (updates, support, …) -->
                            <div v-show="tab === 'features'" id="order-panel-features" role="tabpanel" aria-labelledby="order-tab-features">
                                <OrderEntitlements :orderId="orderId" :items="rights.entitlements" :available="rights.available" :dates="featureDates" :categories="rights.categories"
                                                   @changed="loadRights" @edit-date="openDate" />
                            </div>

                            <!-- Every gateway event on this order, newest first -->
                            <div v-if="autoRenewalEvents.length" v-show="tab === 'renewals'" id="order-panel-renewals" class="table-responsive" role="tabpanel" aria-labelledby="order-tab-renewals">
                                <table class="table table-hover table-striped table-bordered align-middle mb-0">
                                    <thead><tr>
                                        <th>{{ __('message.date') }}</th><th>{{ __('message.event') }}</th><th>{{ __('message.amount') }}</th>
                                        <th>{{ __('message.auto_renewal_reason') }}</th>
                                    </tr></thead>
                                    <tbody>
                                        <tr v-for="(e, i) in autoRenewalEvents" :key="i">
                                            <td class="text-nowrap">{{ formatDateTime(e.date) }}</td><td>{{ e.event }}</td><td>{{ e.amount }}</td><td>{{ e.reason }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            </div>
            </div>
        </template>

        <DeleteModal
            v-if="showDeleteModal"
            :showModal="true"
            :onClose="() => (showDeleteModal = false)"
            :deleteUrl="`${baseUrl}/orders`"
            :deleteData="{ order_ids: [Number(orderId)] }"
            :title="__('message.confirm_delete')"
            :message="__('message.order_delete')"
            componentName="orders-index"
            @deleted="router.push('/orders')"
        />

        <!-- ── Unbind one install: frees its slot ── -->
        <DeleteModal
            v-if="unbinding"
            :showModal="true"
            :onClose="() => (unbinding = null)"
            :deleteUrl="`/order/${orderId}/installations/${unbinding.id}`"
            :componentName="COMPONENT"
            :title="__('message.order_unbind_title', { host: unbinding.domain || unbinding.ip })"
            :message="__('message.order_unbind_body')"
            :btnLabel="__('message.order_unbind')"
            btnIcon="fa-link-slash"
            @deleted="onUnbound"
        />

        <!-- ── Confirm a switch that changes the license or billing right away ── -->
        <AppModal :showModal="!!confirming" :onClose="cancelConfirm" :showCloseBtn="false">
            <template #title><h4>{{ confirming?.title }}</h4></template>
            <template #fields><p class="mb-0">{{ confirming?.body }}</p></template>
            <template #controls>
                <action-button action="cancel" @click="cancelConfirm" />
                <action-button action="confirm" :label="confirming?.label" :loading="saving.renewal || saving.licenseMode" @click="runConfirm" />
            </template>
        </AppModal>

        <!-- ── Date edit: license end or a date feature (updates, support, …) ── -->
        <AppModal :showModal="!!dating" :onClose="closeDate" :showCloseBtn="false" classname="modal-md">
            <template #title><h4>{{ dating?.label }}</h4></template>
            <template #alert><AppAlert :componentName="MODAL_COMPONENT" /></template>
            <template #fields>
                <template v-if="dating">
                    <Checkbox name="never" :label="__('message.order_date_never')" :value="dating.never" :onChange="v => (dating.never = v)" />
                    <DatePicker v-if="!dating.never" name="date" :label="__('message.order_date_ends')" :value="dating.date" :error="dating.error"
                                :onChange="v => { dating.date = v; dating.error = '' }" />
                </template>
            </template>
            <template #controls>
                <action-button action="cancel" @click="closeDate" />
                <action-button action="save" :loading="saving.date" @click="saveDate" />
            </template>
        </AppModal>

        <!-- ── License Details Edit Modal ─────────────────────────────── -->
        <AppModal :showModal="licenseEditModal.show" :onClose="() => licenseEditModal.show = false" :showCloseBtn="false">
            <template #title><h4>{{ __('message.installation_limit') }}</h4></template>
            <template #alert><AppAlert :componentName="MODAL_COMPONENT" /></template>
            <template #fields>
                <TextField name="limit" type="number" :label="__('message.installation_limit')"
                           :value="String(licenseEditModal.limit ?? '')" :error="errors.limit"
                           :onChange="v => (licenseEditModal.limit = v)" />
            </template>
            <template #controls>
                <action-button action="save" :loading="saving.licenseEdit" @click="saveLicenseEdit" />
            </template>
        </AppModal>

        <!-- ── Reissue License confirmation ── -->
        <AppModal :showModal="showReissueModal" :onClose="() => showReissueModal = false" :showCloseBtn="false">
            <template #title><h4>{{ __('message.order_reissue_title') }}</h4></template>
            <template #fields>
                <p class="mb-0">{{ __('message.reissuing_license') }}</p>
            </template>
            <template #controls>
                <action-button action="cancel" @click="showReissueModal = false" />
                <action-button action="confirm" icon="fas fa-id-card-alt"
                               :label="__('message.reissue_license')"
                               :loading="saving.reissue"
                               @click="reissueLicense" />
            </template>
        </AppModal>

        <!-- ── Localized license: activate on the server (once), then download the files ── -->
        <AppModal :showModal="!!licenseModal" :onClose="closeLicenseModal" :showCloseBtn="false" modalBodyClass="download-modal-body">
            <template #title><h4>{{ __('message.localized_license') }}</h4></template>
            <template #alert><AppAlert :componentName="MODAL_COMPONENT" /></template>
            <template #fields>
                <template v-if="licenseModal === 'activate'">
                    <p class="text-muted mb-3">{{ __('message.localized_activate_hint') }}</p>
                    <TextField name="activation_code" type="textarea" rows="4" :label="__('message.activation_code')"
                               :placeholder="__('message.enter_activation_code')" :value="bindingForm.activationCode"
                               :spellcheck="false" autocomplete="off" :error="bindingError"
                               :onChange="v => { bindingForm.activationCode = v; bindingError = '' }" />
                </template>
                <template v-else>
                    <p class="mb-3">
                        <span class="badge bg-success">{{ __('message.localized_activated') }}</span>
                        <span class="ms-1 text-break" translate="no">{{ boundHost }}</span>
                        <span class="d-block small text-muted mt-1">{{ __('message.localized_files_hint') }}</span>
                    </p>
                    <div class="download-section-label">{{ __('message.product') }}</div>
                    <ul class="list-group mb-3">
                        <li class="list-group-item d-flex align-items-center justify-content-between">
                            <span>{{ order?.product_relation?.name || __('message.product') }}</span>
                            <action-button action="download" variant="light" class="table_btn" :iconOnly="true" :label="__('message.download_license_file')"
                                v-tooltip="__('message.download_license_file')" @click="triggerDownload(null)" />
                        </li>
                    </ul>
                    <template v-if="pluginLicenses.length">
                        <div class="download-section-label">{{ __('message.addons') }}</div>
                        <ul class="list-group">
                            <li v-for="plugin in pluginLicenses" :key="plugin.id" class="list-group-item d-flex align-items-center justify-content-between">
                                <span>{{ plugin.name }}</span>
                                <action-button action="download" variant="light" class="table_btn" :iconOnly="true" :label="__('message.download_license_file')"
                                    v-tooltip="__('message.download_license_file')" @click="triggerDownload(plugin.id)" />
                            </li>
                        </ul>
                    </template>
                </template>
            </template>
            <template #controls>
                <template v-if="licenseModal === 'activate'">
                    <action-button action="cancel" @click="closeLicenseModal" />
                    <action-button action="confirm" icon="fas fa-key" :label="__('message.localized_activate')" :loading="bindingBusy" @click="submitBinding" />
                </template>
                <action-button v-else action="close" @click="closeLicenseModal" />
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, h, nextTick } from 'vue'
import { dateHint } from './dateHint.js'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import http from '@/plugins/axios'
import { errorHandler, successHandler } from '@/helpers/responseHandler.js'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import { licenseDetailsSchema } from '@/validations/admin/orderValidations.js'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import OrderEntitlements from './components/OrderEntitlements.vue'
import { useDateTime } from '@/core/composables/useDateTime'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { makeRequestAdapter, invoiceTypeBadge } from '@/helpers/tableUtils'
import ClientOrganizations from '../organizations/components/ClientOrganizations.vue'

const { formatDate, formatDateTime } = useDateTime()

const { errors, setErrors, resetForm } = useForm()

const COMPONENT = 'orders-show'
const MODAL_COMPONENT = 'orders-show-modal'

const baseUrl = useBaseUrl()

const route   = useRoute()
const router  = useRouter()
const orderId = route.params.id

const loading           = ref(true)
const copied            = ref(false)
const copiedFlags       = reactive({ number: false, email: false })
const keyHidden         = ref(false)
const order             = ref(null)
const licenseDetails    = ref(null)
const hasLicense        = ref(true)
const isSubscribed      = ref(0)
const autoRenewal       = ref(null)
const autoRenewalEvents = ref([])
const canRenew          = ref(false)
const canReissue        = ref(false)
// What was bought: self_hosted (licensed install), cloud (we host it) or service (no license).
const kind              = ref('self_hosted')
const licenseMissing    = ref(false)
const cloudDomain       = ref(null)
const billing           = ref({ unpaid: null, unpaid_count: 0 })
const KIND = {
    self_hosted: { icon: 'fas fa-server', label: 'message.order_type_self_hosted' },
    cloud:       { icon: 'fas fa-cloud', label: 'message.order_type_cloud' },
    service:     { icon: 'fas fa-handshake', label: 'message.order_type_service' },
}
// Stored without a scheme, so the link needs one.
const cloudUrl = computed(() => (/^https?:\/\//.test(cloudDomain.value ?? '') ? cloudDomain.value : `https://${cloudDomain.value}`))
const installs          = ref([]) // [{ domain, ip, version, status, last_active }], most recently seen first
const inactiveDays      = ref(7)
const INSTALL_STATUS    = {
    active:   { class: 'bg-success',   label: 'message.active' },
    inactive: { class: 'bg-secondary', label: 'message.inactive' },
    blocked:  { class: 'bg-danger',    label: 'message.order_install_blocked' },
}
const installStatusHint = computed(() => __('message.order_install_status_hint', { days: inactiveDays.value }))
// Opening tab comes from ?tab=, defaulting to Invoices.
const tab               = ref(route.query?.tab ?? 'installations')
const pluginLicenses    = ref([])
const renewBlockedReason = ref('')
const rights            = reactive({ entitlements: [], available: [], dates: [], categories: [] })
const dating            = ref(null)

const saving = reactive({
    reissue:     false,
    renewal:     false,
    licenseMode: false,
    licenseEdit: false,
    date:        false,
})

const licenseEditModal = reactive({
    show:             false,
    limit:            null,
})

// ── Computed ───────────────────────────────────────────────────────────────
const userName = computed(() => {
    const u = order.value?.user
    if (!u) return '—'
    return `${u.first_name ?? ''} ${u.last_name ?? ''}`.trim() || '—'
})

// The license and its install count sit above in plain view; the long lists go in tabs.
const tabs = computed(() => [
    ...(showLicensePane.value ? [{ key: 'installations', label: __('message.installations'), count: installs.value.length }] : []),
    { key: 'invoices', label: __('message.invoices') },
    { key: 'payments', label: __('message.order_tab_payments') },
    { key: 'features', label: __('message.order_tab_features'), count: rights.entitlements.length + featureDates.value.length },
    ...(autoRenewalEvents.value.length ? [{ key: 'renewals', label: __('message.billing_history'), count: autoRenewalEvents.value.length }] : []),
])

// A service has no license, so no license pane.
const showLicensePane = computed(() => kind.value !== 'service' && (hasLicense.value || kind.value === 'cloud'))

// The open tab lives in the URL (?tab=payments) so a reload or a shared link keeps it; the first tab needs none.
const seen = reactive({})
function selectTab(key) {
    tab.value = key
    seen[key] = true
    router.replace({ query: { ...route.query, tab: key === tabs.value[0].key ? undefined : key } })
}

const planName = computed(() => order.value?.subscription?.plan?.name ?? null)

// Tone → Bootstrap badge background.
const BADGE = { good: 'bg-success', warn: 'bg-warning text-dark', bad: 'bg-danger', muted: 'bg-secondary' }

// Active / expired / terminated: the same rule the customer sees.
const state      = ref('active')
const statusTone = computed(() => ({ active: 'good', expired: 'warn', terminated: 'bad' }[state.value] ?? 'muted'))

// Keys are read in groups of four, so show them that way; copying still copies the raw code.
const keyChunks = computed(() => (licenseDetails.value?.licence_code || '—').match(/.{1,4}/g) ?? ['—'])

// One polite announcement for whichever copy button was used
const copyNotice = computed(() => (copied.value || copiedFlags.number || copiedFlags.email ? __('message.copied') : ''))

// Masked keeps the last group, so the key can still be told apart.
const keyText = computed(() => keyHidden.value
    ? [...keyChunks.value.slice(0, -1).map(() => '••••'), keyChunks.value.at(-1)].join(' ')
    : keyChunks.value.join(' '))

const renewBadge = computed(() => ({ active: 'bg-success', past_due: 'bg-warning text-dark', suspended: 'bg-danger' })[autoRenewal.value?.status] ?? 'bg-secondary')
// Raw backend values: dates as sent, amounts already formatted by the server.
const autoRenewalFacts = computed(() => {
    const a = autoRenewal.value ?? {}
    return [
        [__('message.status'), a.status ? __('message.billing_status_' + a.status) : null, ['past_due', 'suspended'].includes(a.status)],
        [__('message.auto_renewal_next_charge'), a.next_charge ? `${formatDate(a.next_charge.date)} · ${a.next_charge.total}` : null],
        [__('message.auto_renewal_method'), a.payment_method?.label],
        ...(a.cancel_at ? [[__('message.billing_ends_on', { date: formatDate(a.cancel_at) }), '', true]] : []),
        ...(a.open_invoice ? [[__('message.billing_open_invoice', { amount: a.open_invoice.total, date: formatDate(a.open_invoice.due_date) }), a.open_invoice.last_attempt?.outcome ?? '', true]] : []),
        ...(a.needs_attention_at ? [[__('message.billing_event_billing_needs_attention'), formatDateTime(a.needs_attention_at), true]] : []),
    ]
})

// 0 = no limit.
const installLimit = computed(() => Number(licenseDetails.value?.installation_limit) || 0)
// "1 of 3 used", or how many when there's no limit
const installUsage = computed(() => (installLimit.value
    ? __('message.order_install_used', { used: installs.value.length, limit: installLimit.value })
    : __('message.order_install_used_no_limit', { used: installs.value.length })))

// ── Helpers ────────────────────────────────────────────────────────────────

// ── Actions ────────────────────────────────────────────────────────────────
async function copyLicenseCode(e) {
    const code = licenseDetails.value?.licence_code
    if (!code) return
    try {
        await navigator.clipboard.writeText(code)
        copied.value = true
        if (e?.target?.blur) e.target.blur()
        setTimeout(() => { copied.value = false }, 2000)
    } catch {
        // clipboard fallback
    }
}

function copyText(text, flag) {
    if (!text) return
    navigator.clipboard?.writeText(String(text)).then(() => {
        copiedFlags[flag] = true
        setTimeout(() => { copiedFlags[flag] = false }, 2000)
    }).catch(() => {})
}

const unbinding    = ref(null) // the install whose Unbind is being confirmed
const historyTable = ref(null)
// In use / History inside the Installations tab; History lives in the URL (?installs=history).
const installTab   = ref(route.query?.installs === 'history' ? 'history' : 'current')
const historySeen  = ref(installTab.value === 'history')
const historyTotal = ref(null) // every server ever seen, counted once the tab exists
const installTabs  = computed(() => [
    { key: 'current', label: __('message.order_installs_in_use'), count: installs.value.length },
    { key: 'history', label: __('message.order_installs_history'), count: historyTotal.value },
])

function selectInstallTab(key) {
    installTab.value = key
    if (key === 'history') historySeen.value = true
    router.replace({ query: { ...route.query, installs: key === 'history' ? key : undefined } })
}

// Arrow keys, Home and End move between tabs, as in any tab list.
function onTabKeys(e, keys, current, select, idPrefix) {
    const i = keys.indexOf(current)
    const next = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: keys.length - 1 }[e.key]
    if (next === undefined) return
    e.preventDefault()
    const key = keys[(next + keys.length) % keys.length]
    select(key)
    nextTick(() => document.getElementById(`${idPrefix}${key}`)?.focus())
}

// ── Switches that change billing or the license at once ask first ─────────
const confirming = ref(null) // the open question: its title, body, button label and what it runs
const switchKey  = ref(0)    // bumped on cancel so the switch flips back

function askRenewalOff(on) {
    if (on) return
    confirming.value = {
        title: __('message.order_renew_off_title'),
        body:  __('message.order_renew_off_body'),
        label: __('message.order_renew_off_confirm'),
        run:   disableRenewal,
    }
}

function askLicenseMode(on) {
    confirming.value = {
        title: __(on ? 'message.order_file_on_title' : 'message.order_file_off_title'),
        body:  __(on ? 'message.order_file_on_body' : 'message.order_file_off_body'),
        label: __(on ? 'message.order_file_on_confirm' : 'message.order_file_off_confirm'),
        run:   () => toggleLicenseMode(on),
    }
}

function cancelConfirm() {
    if (saving.renewal || saving.licenseMode) return
    confirming.value = null
    switchKey.value++
}

async function runConfirm() {
    await confirming.value?.run()
    confirming.value = null
    switchKey.value++
}

async function onUnbound() {
    unbinding.value = null
    await reload()
    historyTable.value?.refresh()
}

const showReissueModal = ref(false)
const showDeleteModal  = ref(false)

async function reissueLicense() {
    saving.reissue = true
    try {
        const res = await http.patch(`/reissue-license`, { id: orderId })
        successHandler(res, COMPONENT)
        await reload()
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.reissue = false
        showReissueModal.value = false
    }
}

async function disableRenewal() {
    saving.renewal = true
    try {
        const res = await http.delete(`/client/orders/${orderId}/auto-renew`)
        successHandler(res, COMPONENT)
        await reload()
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.renewal = false
    }
}

async function toggleExempt(checked) {
    saving.renewal = true
    try {
        successHandler(await http.post(`/order/${orderId}/dunning-exempt`, { exempt: !!checked }), COMPONENT)
        await reload()
    } catch (e) {
        switchKey.value++ // not saved: back to what it was
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.renewal = false
    }
}

async function toggleLicenseMode(checked) {
    saving.licenseMode = true
    try {
        const choose = checked ? 1 : 0
        const res = await http.post(`/switch-license-mode`, { choose, orderNo: order.value?.number })
        successHandler(res, COMPONENT)
        await reload()
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.licenseMode = false
    }
}

// ── Localized license: activate on the server (once), then download the files ──
const licenseModal = ref(null) // 'activate' | 'files'
const bindingBusy  = ref(false)
const bindingForm  = reactive({ activationCode: '' })
const bindingError = ref('')

// Bound = activated on one server: a domain or an IP, and its machine ID.
function isLicenseBound() {
    return !!((licenseDetails.value?.license_domain || licenseDetails.value?.license_ip) && licenseDetails.value?.license_machine_id)
}
const boundHost = computed(() => licenseDetails.value?.license_domain || licenseDetails.value?.license_ip || '')

function triggerDownload(productId = null) {
    const suffix = productId ? `/${productId}` : ''
    window.location.href = `${baseUrl}/LocalizedLicense/downloadLicense/${order.value.number}${suffix}`
}

// The files can't be downloaded before activation, so that step comes first.
function openLicenseModal(step) {
    bindingForm.activationCode = ''
    bindingError.value = ''
    licenseModal.value = step === 'files' && isLicenseBound() ? 'files' : 'activate'
}

function closeLicenseModal() {
    if (!bindingBusy.value) licenseModal.value = null
}

async function submitBinding() {
    if (!bindingForm.activationCode.trim()) {
        bindingError.value = __('message.order_activation_code_required')
        return
    }
    bindingBusy.value = true
    try {
        const res = await http.post('/license-binding', {
            orderNo: order.value.number,
            activation_code: bindingForm.activationCode.trim(),
        })
        successHandler(res, MODAL_COMPONENT)
        await reload() // the server keeps just the host of what was pasted
        licenseModal.value = 'files' // activated: now the list
    } catch (e) {
        errorHandler(e, MODAL_COMPONENT, { setErrors })
    } finally {
        bindingBusy.value = false
    }
}

// ── License details edit modal ─────────────────────────────────────────────
function openLicenseEditModal() {
    licenseEditModal.limit            = licenseDetails.value?.installation_limit ?? null
    licenseEditModal.show             = true
    resetForm()
}

async function saveLicenseEdit() {
    if (!await validateForm(licenseDetailsSchema, licenseEditModal, setErrors)) return
    saving.licenseEdit = true
    try {
        const res = await http.post(`/update-license-details`, {
            orderid:          orderId,
            limit:            licenseEditModal.limit,
        })
        licenseEditModal.show = false
        successHandler(res, COMPONENT)
        await reload()
    } catch (e) {
        errorHandler(e, MODAL_COMPONENT, { setErrors })
    } finally {
        saving.licenseEdit = false
    }
}

// ── Data loading ───────────────────────────────────────────────────────────
async function reload() {
    const res = await http.get(`/order/${orderId}`)
    const d   = res.data?.data ?? res.data
    order.value          = d.order
    licenseDetails.value = d.license_details
    hasLicense.value     = d.has_license !== false
    isSubscribed.value   = d.is_subscribed
    canRenew.value       = !!d.can_renew
    renewBlockedReason.value = d.renew_blocked_reason || ''
    canReissue.value     = !!d.can_reissue
    kind.value           = d.kind ?? (d.is_cloud ? 'cloud' : 'self_hosted')
    state.value          = d.state ?? 'active'
    licenseMissing.value = !!d.license_missing
    cloudDomain.value    = d.cloud_domain ?? null
    billing.value        = d.billing ?? { unpaid: null, unpaid_count: 0 }
    autoRenewal.value    = d.renewal ?? null
    if (d.renewal) http.get(`/order/${orderId}/billing-events`).then(r => { autoRenewalEvents.value = r.data?.data ?? [] }).catch(() => {})
    installs.value       = d.installations ?? []
    inactiveDays.value   = d.installation_inactive_days ?? 7
    await Promise.all([loadPluginLicenses(), loadRights()])
    if (tabs.value.some(t => t.key === 'installations')) {
        http.get(`/get-installation-details/${orderId}`, { params: { limit: 1 } })
            .then(r => { historyTotal.value = r.data?.data?.total ?? null }).catch(() => {})
    }
}

async function loadRights() {
    try {
        const res = await http.get(`/order/${orderId}/entitlements`)
        const d = res.data?.data ?? {}
        rights.entitlements = d.entitlements ?? []
        rights.available    = d.available ?? []
        rights.dates        = d.dates ?? []
        rights.categories   = d.categories ?? []
    } catch (e) {
        if (e?.response?.status !== 404) errorHandler(e, COMPONENT)
        rights.entitlements = []
        rights.available    = []
        rights.dates        = []
    }
}

// ── Dates (license end, updates, support, …) ──────────────────────────────

// Each end date with its hint and tone: ended is bad, within 30 days warn.
const toneOf = hint => {
    if (hint?.class.includes('danger')) return 'bad'
    return hint?.class.includes('warning') ? 'warn' : 'good'
}
const toned = d => {
    const hint = dateHint(d)
    return { ...d, hint: hint?.text ?? null, tone: toneOf(hint) }
}

// Updates, support, …: date features, listed and changed with the other features.
const featureDates = computed(() => rights.dates.filter(d => d.code !== 'license').map(toned))

// The license end, shown with the order: its date, and "in N days" / "Ended" when that matters.
const term = computed(() => {
    const date = rights.dates.find(d => d.code === 'license')
    if (!date) return null
    const t = toned(date)
    return { date, tone: t.tone, hint: t.hint, endText: date.ends_at ? formatDate(date.ends_at) : __('message.order_date_never') }
})

// Our hosted instance, in a new tab
function openCloud() {
    window.open(cloudUrl.value, '_blank', 'noopener')
}

function openDate(d) {
    dating.value = { ...d, never: !d.ends_at, date: d.ends_at }
}

function closeDate() {
    if (!saving.date) dating.value = null
}

async function saveDate() {
    // No date is not "never": that has its own box
    if (!dating.value.never && !dating.value.date) {
        dating.value.error = __('message.please_select_date')
        return
    }
    saving.date = true
    try {
        const res = await http.put(`/order/${orderId}/dates/${dating.value.code}`, {
            date: dating.value.never ? null : dating.value.date,
        })
        successHandler(res, COMPONENT)
        dating.value = null
        await reload() // the state, renewal and dates all follow the new date
    } catch (e) {
        errorHandler(e, dating.value ? MODAL_COMPONENT : COMPONENT)
    } finally {
        saving.date = false
    }
}

async function loadPluginLicenses() {
    if (!order.value?.number) return
    try {
        const res = await http.get(`/LocalizedLicense/${order.value.number}/plugins`)
        pluginLicenses.value = res.data?.data ?? res.data ?? []
    } catch (e) {
        pluginLicenses.value = []
    }
}

onMounted(async () => {
    try {
        await reload()
        // A tab this order doesn't have (no installs on a service) falls back to the first one
        if (!tabs.value.some(t => t.key === tab.value)) tab.value = tabs.value[0].key
        seen[tab.value] = true
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        loading.value = false
    }
})

// ── Installation history table: every server that ever checked in ──────────
const historyColumns = ['domain', 'version', 'active', 'last_active']
const historyTableOptions = reactive({
    headings: {
        domain:      __('message.installation_path'),
        version:     __('message.version'),
        active:      __('message.status'),
        last_active: __('message.last_active'),
    },
    templates: {
        domain:      (f, row) => h('span', { translate: 'no' }, [row.domain || row.ip || '—', row.domain && row.ip ? h('small', { class: 'd-block text-muted' }, row.ip) : null]),
        version:     (f, row) => row.version || '—',
        active:      (f, row) => h('span', { class: row.active ? 'badge bg-success' : 'badge bg-secondary' }, row.active ? __('message.active') : __('message.inactive')),
        last_active: (f, row) => row.last_active ? formatDate(row.last_active) : '—',
    },
    sortable:   [],
    filterable: false,
    requestAdapter: data => ({ page: data.page, limit: data.limit }),
})

// ── Invoice table ──────────────────────────────────────────────────────────
const invoiceColumns = ['number', 'products', 'date', 'amount', 'status', 'type']
const invoiceTableOptions = reactive({
    headings: {
        number:   __('message.invoice_no'),
        products: __('message.products'),
        date:     __('message.date'),
        amount:   __('message.total'),
        status:   __('message.status'),
        type:     __('message.type'),
    },
    columnsClasses: {
        number:   'dt-number',
        products: 'dt-name',
        date:     'dt-date',
        amount:   'dt-amount',
        status:   'dt-status',
        type:     'dt-status',
    },
    templates: {
        number:   (f, row) => row.number && row.id ? h(RouterLink, { to: '/invoices/' + row.id }, () => row.number) : (row.number || '—'),
        products: (f, row) => (row.products ?? []).join(', ') || '—',
        date:     (f, row) => formatDate(row.date),
        status:   (f, row) => h('span', {
            class: row.status?.toLowerCase() === 'success' ? 'badge bg-success' : 'badge bg-secondary',
        }, row.status),
        type:     (f, row) => invoiceTypeBadge(row.type),
    },
    sortable:   ['date', 'number', 'amount', 'status'],
    filterable: false,
    requestAdapter(data) {
        const columnMap = { amount: 'grand_total' }
        return {
            'sort-field':   (columnMap[data.orderBy] ?? data.orderBy) || 'date',
            'sort-order':   data.orderBy && data.ascending ? 'asc' : 'desc',
            'search-query': '',
            page:           data.page,
            limit:          data.limit,
        }
    },
    orderBy: { column: 'date', ascending: false },
})

// ── Payment table ──────────────────────────────────────────────────────────
const paymentColumns = ['invoice_number', 'amount', 'payment_method', 'payment_status', 'created_at']
const paymentTableOptions = reactive({
    headings: {
        invoice_number: __('message.invoice_no'),
        amount:         __('message.total'),
        payment_method: __('message.method'),
        payment_status: __('message.status'),
        created_at:     __('message.payment_date'),
    },
    columnsClasses: {
        invoice_number: 'dt-number',
        amount:         'dt-amount',
        payment_method: 'dt-name',
        payment_status: 'dt-status',
        created_at:     'dt-date',
    },
    templates: {
        invoice_number: (f, row) => (row.invoices ?? []).length
            ? h('span', (row.invoices ?? []).flatMap((inv, i) => [
                ...(i ? [', '] : []),
                h(RouterLink, { to: '/invoices/' + inv.id }, () => inv.number),
            ]))
            : (row.invoice_number || '—'),
        payment_status: (f, row) => h('span', {
            class: row.payment_status?.toLowerCase() === 'success' ? 'badge bg-success' : 'badge bg-secondary',
        }, row.payment_status),
        created_at: (f, row) => row.created_at ? formatDate(row.created_at) : '—',
    },
    sortable:   ['created_at', 'amount', 'payment_method', 'payment_status'],
    filterable: false,
    requestAdapter: makeRequestAdapter('created_at'),
    orderBy: { column: 'created_at', ascending: false },
})
</script>

<style scoped>
/* Digits line up in dates, versions and amounts */
.tabular-nums { font-variant-numeric: tabular-nums; }
:deep(.download-modal-body) {
    max-height: 60vh;
    overflow-y: auto;
}
.download-section-label {
    font-weight: 600;
    font-size: 0.85rem;
    color: #6c757d;
    margin-bottom: 0.5rem;
}
</style>
