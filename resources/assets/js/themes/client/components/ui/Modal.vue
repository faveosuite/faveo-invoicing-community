<template>

	<!--
		🔴 TELEPORTED TO BODY (user call, 2026-09-16). `.modal-mask` is `position: fixed`, which
		normally resolves against the VIEWPORT — but a fixed element is trapped by any ancestor
		that establishes a containing block, and `.dt-sticky-shell .table-responsive` carries a
		`mask-image` (the scroll-driven edge fades) which does exactly that. So every modal opened
		from inside a shelled datatable — `DataTableActions`' delete confirm on every list in the
		product — had its scrim clipped to the table's scroll box: the page above the rows stayed
		undimmed and the overlay started at the header row.

		`components.css`'s `.dt-sticky-shell > *:not(…):not(.modal-mask)` exclusion was the older,
		partial answer to the same problem (it stops the mask dissolving into `display: contents`);
		it stays, and Teleport is what makes the guarantee hold. `Admin/Plugins/pluginDetailModal`
		and `Admin/Settings/CacheDrivers/DriverActivateModal` already do this — this brings the
		shared modal in line with them.

		⚠️ Scoped styles still reach teleported content (Vue stamps the scope id on the elements,
		not on their DOM position), and nothing in the tree parent-scopes `.modal-mask` /
		`.modal-wrapper` / `.modal-content`, so the compat hooks below keep working.
	-->
	<Teleport to="body">


		<!-- drawer variant: wide modals (>840px / calc widths / showFromSidebar) render
		     as a right-side flyout — prototype #panel-edit-ticket recipe from
		     ticket-timeline.html (transparent backdrop, 610px drawer w/ rounded
		     top-start corner, header round X, actions in a bordered footer) -->
		<!-- The dialog role: the key handlers here ARE the dialog's own keyboard behaviour (Enter
		     to submit, Tab to trap focus). The rule treats `dialog` as non-interactive, so it reads
		     a correct dialog as a static element with handlers. -->
		<!-- eslint-disable-next-line vuejs-accessibility/no-static-element-interactions -->
		<div v-if="showInSidebar && currentStatus" ref="modalMask" class="fixed inset-0 z-[1029] flex justify-end"
			:dir="isRtl ? 'rtl' : null" role="dialog" aria-modal="true" :aria-labelledby="titleId" tabindex="-1"
			@keyup.enter="handleEnterPress" @keydown.tab="trapFocus">

			<!-- inert, dimmed and blurred backdrop: it blocks the page behind but does NOT close the drawer -- a stray click outside must not
			     discard a half-filled form (close with the header button), the way the focus stays inside an edit page in Freshdesk -->
			<div class="flex-1 bg-black/20 backdrop-blur-[2px]" aria-hidden="true"></div>

			<!-- user call 07-23: full-height 610px drawer matching the EditTicket
			     "Edit ticket details" drawer (supersedes the 07-17 floating variant) -->
			<aside class="relative flex h-full w-full max-w-[610px] flex-col overflow-hidden rounded-ss-[20px] bg-white shadow-[-4px_0_16px_rgba(0,0,0,0.15)] rtl:shadow-[4px_0_16px_rgba(0,0,0,0.15)]">

				<header class="flex shrink-0 items-center gap-3 px-6 py-4 [&_h4]:my-0 [&_h4]:text-[16px] [&_h4]:font-semibold [&_h4]:text-[#1e293b] [&_h5]:my-0 [&_h5]:text-[16px] [&_h5]:font-semibold [&_h5]:text-[#1e293b]">

					<div class="min-w-0 flex-1" :id="titleId">

						<slot name="title"></slot>
					</div>

					<button v-if="showCloseBtn || showIconCloseBtn" type="button" @click="onClose()" :aria-label="lang('close')"
						class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-none bg-transparent text-[#6a7282] cursor-pointer hover:bg-[#f1f5f9] transition-colors">

						<mat-icon icon="fa-solid fa-xmark text-[16px]" />
					</button>
				</header>

				<div class="relative flex flex-1 flex-col overflow-y-auto px-6 py-4"
				     :class="[modalBodyClass, bodyBusyClass]"
				     :aria-busy="busy" :inert="busy">

					<slot name="alert"></slot>

					<slot name="fields"></slot>

					<slot name="busy"><ModalBusyOverlay v-if="busy" /></slot>
				</div>

				<!-- EditTicket-drawer footer: action buttons only, closing is the header X -->
				<!-- no rules in the drawer (user, 2026-08-18): title, body and actions
				     read as one white surface. The CENTRED modal below keeps its bands. -->
				<!-- .modal-actions is the ONE place a modal's action row gets its type weight
				     (components.css, UNLAYERED so it also outranks the client panel's
				     Bootstrap `.btn { font-weight: 400 }`). Callers still write their own
				     `font-medium`; this beats it on specificity, so all 279 footer-rendering
				     components behave identically without being edited — and it covers <a>
				     actions too, so a footer can't end up mixing weights. -->
				<div v-if="showControls" class="modal-actions flex shrink-0 items-center justify-end gap-3 px-6 py-3">

					<slot name="controls"></slot>
				</div>
			</aside>
		</div>

		<transition name="modal">

			<!-- modal recipe (user call 2026-07-17, supersedes the prototype's
			     top-aligned transparent version): vertically centered card over a
			     soft dark scrim; my-auto degrades to scrolling for tall modals.
			     .modal-mask/.modal-body etc. kept as COMPAT HOOKS for caller CSS -->
			<!-- The dialog role: the key handlers here ARE the dialog's own keyboard behaviour (Enter
			     to submit, Tab to trap focus). The rule treats `dialog` as non-interactive, so it reads
			     a correct dialog as a static element with handlers. -->
			<!-- eslint-disable-next-line vuejs-accessibility/no-static-element-interactions -->
			<div v-if="currentStatus && !showInSidebar" class="modal-mask fixed inset-0 z-[1030] flex items-start justify-center overflow-y-auto py-6 text-sm font-normal"
				:dir="isRtl ? 'rtl' : null" role="dialog" aria-modal="true" :aria-labelledby="titleId" tabindex="-1"
				@keyup.enter="handleEnterPress" @keydown.tab="trapFocus" ref="modalMask">

				<!-- soft scrim — focuses the dialog, page stays readable behind it -->
				<div class="fixed inset-0 bg-black/35 backdrop-blur-[2px]"></div>

				<!-- wrapperStyle: callers set the card's width inline (containerStyle);
				     the centering wrapper must match it, or the card spills past the
				     wrapper's edge and sits off-center -->
				<div class="modal-wrapper relative z-10 mx-4 my-auto w-full" :class="sizeClass" :style="wrapperStyle">

					<div class="modal-content common-modal modal-slide-down relative mx-auto w-full rounded-[10px] bg-white p-5 text-[#444] shadow-[0px_4px_24px_rgba(0,0,0,0.18)]" :style="containerStyle">

						<!-- header band: spans the card edge-to-edge with a divider below,
						     mirroring the footer strip — title / body / footer read as
						     three clear zones. NOTE: the -mx-*/-mb-* offsets are coupled
						     to the card's p-* — change them together -->
						<div class="modal-header -mx-5 flex items-center justify-between border-b border-[#e5e7eb] px-5 pb-3 [&_h4]:my-0 [&_h4]:text-[18px] [&_h4]:font-semibold [&_h4]:text-[#1e293b]">

							<div class="min-w-0 flex-1" :id="titleId">

								<slot name="title"></slot>
							</div>

							<button v-if="showCloseBtn || showIconCloseBtn" type="button" @click="onClose()" :aria-label="lang('close')"
								class="flex h-7 w-7 items-center justify-center rounded-full border-none bg-transparent text-[#6a7282] cursor-pointer hover:bg-[#f1f5f9] transition-colors">

								<mat-icon icon="fa-solid fa-xmark text-[16px]" />
							</button>
						</div>

						<div class="relative modal-body py-3 text-[14px] text-[#4a5565]"
						     :class="[modalBodyClass, bodyBusyClass]"
						     :aria-busy="busy" :inert="busy">

							<slot name="alert"></slot>

							<slot name="fields"></slot>

							<slot name="busy"><ModalBusyOverlay v-if="busy" /></slot>
						</div>

						<!-- see the drawer footer above: .modal-actions is where every modal
						     action row gets its type weight -->
						<div v-if="showControls" class="modal-actions modal-footer -mx-5 -mb-5 flex items-center gap-2 rounded-b-[10px] border-t border-[#e5e7eb] bg-[#f8fafc] px-4 py-2.5"
							:class="[showCloseBtn ? 'justify-between' : 'justify-end', footerClass]">

							<button v-if="showCloseBtn" type="button" id="clos"
								class="inline-flex items-center gap-1.5 rounded-[6px] border border-[#d1d5dc] bg-white px-6 py-2.5 text-[14px] leading-5 font-medium text-[#374151] cursor-pointer hover:bg-[#f1f5f9] transition-colors"
								@click="onClose()">

								<mat-icon icon="fas fa-times" />

								<span v-if="showbuttonName">{{ showbuttonName }}</span>

								<span v-else>{{ lang('close') }}</span>
							</button>

							<slot name="controls"></slot>
						</div>
					</div>
				</div>
			</div>
		</transition>

	</Teleport>
</template>

<script>

import {lang} from "../../helpers/common";
import {isRtlLanguage} from "../../helpers/rtl";
import ModalBusyOverlay from "./ModalBusyOverlay.vue";

/** Bootstrap modal size names → width utilities: callers all over the app
 *  still pass classname="modal-lg" etc. — translated here so none of them
 *  need touching until their own conversion */
const MODAL_SIZE_CLASSES = {
	'modal-sm': 'max-w-[300px]',
	'modal-md': 'max-w-[530px]', // prototype's default card width (#modal-delete-card)
	'modal-lg': 'max-w-[800px]',
	'modal-xl': 'max-w-[1140px]',
};

/* Height the body reserves while `busy`, so the 60px spinner ModalBusyOverlay draws has room.
   Worked from the geometry rather than picked: the overlay covers the body edge to edge, so a
   60px ring inside 120px sits with 30px of clear white above and below it -- off the header rule
   and off the footer rule, at every body size these dialogs use.

   Reserving the height is what lets the spinner stay at its stock 60px. The alternative --
   shrinking the ring until it fits a one-line confirmation -- made this app's one busy spinner a
   different size from every other loader in it. Only applied WHILE busy, so a short dialog keeps
   its natural height the rest of the time. */
const BUSY_MIN_HEIGHT = 'min-h-[120px]';
// NOTE: surfaced through the bodyBusyClass computed, not as a custom component option --
// Vue 3 does not expose custom options to the template, so that would render nothing at all.

/* instance counter for the aria-labelledby id (see data.titleId) */
let modalInstanceCount = 0;

export default {

	name: "modal",

	components: { ModalBusyOverlay },

	description: "Modal popup Component",

	props: {
		/**
		 * state of modal popup
		 * @type {Object}
		 */
		showModal: { type: Boolean, default: false },

		/**
		 * method which will call on click on close button
		 * @type {Function}
		 */
		onClose: { type: Function, default: () => {} },

		/**
		 * contains css styles fro the container
		 * @type {Object}
		 */
		containerStyle: { type: Object, default: () => ({}) },

		/**
		 *Class name helps to matain the size of the modal as per the reuirement
		 * for eg if modal-lg is set if large modal size is required
		 */
		classname: { type: String, default: "modal-md" },

		language : { type : String, default : ''},

		/* 🔴 Busy state for the WHOLE dialog. Pass `:busy="loading"` and the body keeps its content
		   mounted with a spinner drawn over it, instead of each caller swapping the body out for a
		   loader of its own.

		   Why it lives here: the plugin dialogs each did `v-if="!loading"` on the body against a
		   sibling `v-if="loading"` spinner, so pressing the action button unmounted everything and
		   left a title, a spinner and two buttons -- read as "full dialogue box is not showing"
		   (sheet "UI Feedback After Beta 1" #11). Fixing that per modal meant repeating the same
		   overlay, and the spinner sizing that keeps it clear of the header and footer rules, in
		   every one of them.

		   aria-busy + inert go on the body with it, so the content stays readable but cannot be
		   edited or tabbed into mid-request. Override the visual with the `busy` slot if a dialog
		   needs something other than a spinner. */
		busy : { type : Boolean, default : false },

		modalBodyClass : { type : String, default : '' },

		showbuttonName : { type : String, default : '' },

		showCloseBtn : { type : Boolean, default : true },

		showIconCloseBtn: { type: Boolean, default : true },

		footerClass: { type : String, default : '' },

		showControls : { type : Boolean, default : true },

		handleEnter: { type : Function, default : () => {} },

		showFromSidebar: { type: Boolean, default: false }
	},
	data() {

		return {

			currentStatus: this.showModal,

			lang_locale: "",

			/* aria-labelledby needs the title element's id, and a modal can be on screen
			   alongside others (a drawer over a page that already has one), so the id has
			   to be unique per instance rather than a constant. */
			titleId: `modal-title-${++modalInstanceCount}`,

			/* the element that had focus when the modal opened, so it can be given focus
			   back on close — a keyboard user who opens a dialog from a row action must
			   not be dropped at the top of the document when it closes. */
			lastFocused: null
		};
	},

	// Fields inside any modal render the store's validation errors. The page underneath often has a field of the same name
	// (a planning "Description" over the edit panel's own), so the modal's error showed on both. While open, the modal parks the
	// page's errors and the fields outside it hide theirs (FormFieldTemplate reads insideValidationScope); closing hands them back.
	provide() {
		return { insideValidationScope: true };
	},

	watch: {

		showModal(newVal) {

			this.currentStatus = newVal;

			newVal ? this.isolateValidation() : this.restoreValidation();

			if (newVal) {

				this.lastFocused = document.activeElement;

				document.body.style.overflow = "hidden"

				this.$nextTick(() => {

					this.focusFirst();
				});
			} else {
				document.body.style.overflow = "auto"

				this.restoreFocus();
			}
		},
	},

	computed: {

		/** Height reserved on the body only while `busy`, so ModalBusyOverlay's 60px spinner has
		 *  room to clear the header and footer rules. See BUSY_MIN_HEIGHT above. */
		bodyBusyClass() {

			return this.busy ? BUSY_MIN_HEIGHT : '';
		},

		/** an explicit `language` prop wins; otherwise the page's own direction (any right-to-left language, not just Arabic) */
		isRtl() {

			return this.language ? isRtlLanguage(this.language) : this.isRtlLayout;
		},

		showInSidebar() {

			if(this.showFromSidebar) return true;

			if (!this.containerStyle || !this.containerStyle.width) return false;

			const widthStr = this.containerStyle.width.toString();

			if (widthStr.includes("calc")) {

				return true;
			}

			const match = widthStr.match(/(\d{1,9})px/);

			if (match) {

				const pxValue = Number.parseInt(match[1], 10);

				return pxValue > 840;
			}

			return false;
		},

		/** classname prop resolved to a width utility (legacy Bootstrap names
		 *  mapped, anything else passed through unchanged) */
		sizeClass() {

			return MODAL_SIZE_CLASSES[this.classname] || this.classname;
		},

		/** callers size the card via containerStyle ({width: '800px'} or '80vw') —
		    mirror that width onto the centering wrapper as max-width so justify-center
		    centers the real card width instead of the card overflowing the default
		    sizeClass wrapper (calc widths render as the drawer variant, not here) */
		wrapperStyle() {

			const width = this.containerStyle && this.containerStyle.width;

			return width ? { maxWidth: width } : null;
		}
	},

	mounted() {

		this.lang_locale = this.appLanguage;

		document.addEventListener('keydown', this.onEscKeydown);

		if (this.currentStatus) {

			this.isolateValidation();

			this.lastFocused = document.activeElement;

			document.body.style.overflow = "hidden"

			this.$nextTick(() => {
				this.focusFirst();
			});
		}
	},

	beforeUnmount() {

		this.restoreValidation();

		document.removeEventListener('keydown', this.onEscKeydown);

		document.body.style.overflow = "auto";

		this.restoreFocus();
	},

	methods: {
		lang,

		/* No-op when a caller (or an outer modal) already owns validation, or when the mounting app has no validation store. */
		isolateValidation() {

			const getters = this.$store?.getters;

			if (this.parkedErrors || !getters || getters.isValidationIsolated === undefined || getters.isValidationIsolated) return;

			this.parkedErrors = { ...getters.getValidationErrors };

			this.$store.commit('validationIsolated', true);

			this.$store.dispatch('unsetValidationError');
		},

		restoreValidation() {

			if (!this.parkedErrors) return;

			this.$store.commit('validationIsolated', false);

			this.$store.dispatch('setValidationError', this.parkedErrors);

			this.parkedErrors = null;
		},

		/* `event` used to be read off the global here, which only works in Chrome —
		   the handler is bound with @keyup.enter, so Vue hands us the event. */
		handleEnterPress(e) {

			if (e.target === this.$refs.modalMask) {
				this.handleEnter(); // Call the prop function if needed
			}
		},

		/** Every element inside the dialog that a keyboard can reach, in DOM order. */
		focusable() {

			const root = this.$refs.modalMask;

			if (!root) return [];

			const SELECTOR = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]),'
				+ ' select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

			/* offsetParent is null for anything display:none — a modal body routinely
			   holds v-show'd fields, and Tab must skip those. */
			return Array.from(root.querySelectorAll(SELECTOR))
				.filter(el => el.offsetParent !== null || el === document.activeElement);
		},

		/** Focus the first real control, falling back to the dialog itself (tabindex="-1"). */
		focusFirst() {

			const [first] = this.focusable();

			(first || this.$refs.modalMask)?.focus();
		},

		/** Hand focus back to whatever opened the dialog. */
		restoreFocus() {

			const el = this.lastFocused;

			this.lastFocused = null;

			/* only if it is still in the document — the row that opened the modal may
			   have been re-rendered away by the save the modal just performed. */
			if (el && typeof el.focus === 'function' && document.contains(el)) {
				el.focus();
			}
		},

		/**
		 * Keep Tab inside the dialog (WAI-ARIA dialog pattern). Without this, Tab walks
		 * out of the modal and into the page behind it, which is still fully rendered.
		 */
		trapFocus(e) {

			const items = this.focusable();

			if (!items.length) {

				e.preventDefault();

				this.$refs.modalMask?.focus();

				return;
			}

			const first = items[0];
			const last = items[items.length - 1];
			const active = document.activeElement;

			if (e.shiftKey && (active === first || active === this.$refs.modalMask)) {

				e.preventDefault();

				last.focus();

			} else if (!e.shiftKey && active === last) {

				e.preventDefault();

				first.focus();
			}
		},

		/**
		 * Escape closes BOTH variants. It used to close only the drawer; a centred
		 * dialog that traps focus and cannot be dismissed from the keyboard is exactly
		 * what the dialog pattern forbids, so the two now behave the same.
		 */
		onEscKeydown(e) {

			if (e.key === 'Escape' && this.currentStatus) {
				this.onClose();
			}
		}
	}
};
</script>

