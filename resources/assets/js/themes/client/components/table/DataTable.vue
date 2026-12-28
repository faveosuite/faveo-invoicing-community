<!--
	🔴 THIS COMMENT LIVES ABOVE <template>, NOT INSIDE IT (moved 2026-09-16).

	A comment inside the template is a ROOT NODE, so this component was
	fragment-rooted and `this.$el` was the COMMENT, not the .datatable div.
	Two consequences, both silent:
	  - `this.$el.querySelector is not a function` the moment anything reached for
	    the DOM through it -- which is what `scrollToTable()` does after a page
	    change, so turning a page threw inside the promise and the table snapped
	    back to page 1.
	  - a fragment root DROPS fallthrough attrs, so a `class` any caller put on
	    <data-table> never reached the DOM.
	See feedback_fragment_root_drops_class.
-->
<!--
	`datatable-empty` marks a table the server returned NOTHING for. The library still
	renders its pager in that state -- a row of << < > >> arrows under "No matching
	records" (user, 2026-09-15) -- and there is nothing to page through, so the class
	hides it in components.css.

	`datatable-single-page` is the same problem one step along (user, 2026-09-16: "why
	pagination section shows as it has only few records"): with 5 rows and a page size of
	10 the library still draws << < > >>, four controls that cannot do anything. It is NOT
	a new opinion -- the `show_pagination` branch further down has always guarded its own
	pager with `total > serverPerPage`; the LIBRARY's pager simply never got the same test,
	so the two modes disagreed.

	⚠️ `datatable-limit-hidden` is bound here but styles NOTHING -- no rule for it exists in
	any stylesheet. Left in place: it is inert, and whether a short list should also lose
	its per-page select is a separate call.
-->
<template>
	<div ref="dtRoot" class="datatable" :class="{'hide-checkbox-column': hideCheckboxColumn, 'datatable-limit-hidden': hideLimit || (dataTotal !== null && dataTotal < 10), 'datatable-empty': dataTotal === 0, 'datatable-single-page': isSinglePage, 'datatable-compact': isCompact, 'datatable-busy': isLoading && !loading && !disableLoader }">

    <slot />
		
		<!--
			`dt-search-strip` is the hook .dt-sticky-shell pins to grid-row 1. Without it the
			shell flattens this div's ancestors with display:contents, the strip becomes an
			unplaced grid item, and auto-placement drops it in the first FREE cell -- row 1
			holds the library's limit, row 2 the table, row 3 the pager, so it landed in an
			implicit row 4 UNDER the table, search box and Columns button together.

			components.css was targeting `.datatable > .row.float-end` for this, which is the
			LIBRARY's own limit/search wrapper (v-tables-3 themes it with Bootstrap names) --
			never this element. A layout class alone can't be the hook: these are utilities
			that legitimately change per variant.
		-->
		<div v-if="showTable" class="dt-search-strip me-0 mb-3 flex items-center justify-start gap-2">

			<!-- leading controls, BEFORE the search box (the Elea conversations toolbar pager
			     sits here). Additive: a named slot no existing caller fills renders nothing. -->
			<slot name="beforeSearch" />

			<template v-if="option.filterable && !option.searchByCode">

				<input :aria-label="lang('type_and_enter_to_search')" type="text" class="globe-search" v-model="search_str"
				       @keyup.enter="checkFile()" :style="inputStyle" :placeholder="lang('type_and_enter_to_search')" />
			</template>

      <!-- Prototype Search By segment + input (same recipe as the TicketsIndex
           toolbar) — this branch renders in the agent panel only: the client
           table passes search-by-code=false -->
      <template v-if="option.searchByCode && !option.filterable">

        <div class="flex w-[320px] max-w-full min-w-0 shrink items-stretch">

          <div class="relative shrink-0" ref="searchByEl">

            <button type="button" aria-haspopup="menu" :aria-expanded="searchByOpen ? 'true' : 'false'"
              class="flex h-full cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-s-[6px] rounded-e-none border border-e-0 border-[#d1d5dc] bg-[#F3F5F6] px-2.5 text-[13px] leading-4 font-medium text-[#525252] transition-colors hover:bg-[#f1f5f9]"
              @click.stop="searchByOpen = !searchByOpen">
              {{lang('search_by')}}
              <mat-icon icon="fa-solid fa-chevron-down text-[10px]" />
            </button>

            <div v-if="searchByOpen" role="menu" class="absolute start-0 top-[calc(100%+2px)] z-50 min-w-[200px] rounded-[8px] border border-[#d1d5dc] bg-white p-2 shadow-[0_5px_24px_rgba(18,52,77,0.14)]">

              <button v-for="(value, key) in searchShortCode" :key="key" type="button" role="menuitem"
                class="flex w-full cursor-pointer items-center gap-2.5 rounded-[6px] px-3 py-2 text-start text-[13px] leading-4 font-normal text-[#333] no-underline transition-colors hover:bg-[#f5f7f9]"
                @click="toggleSearchFilter($event, key)">

                <mat-icon icon="fas fa-check w-4 shrink-0 text-center" v-if="searchFilter.includes(key)" />
                <i v-else class="w-4 shrink-0" aria-hidden="true"></i>

                <span>{{value}}</span>
              </button>
            </div>
          </div>

          <input type="text" :placeholder="lang('type_and_enter_to_search')" :aria-label="lang('type_and_enter_to_search')" v-model="search"
                 class="h-[30px] w-full min-w-0 rounded-e-[6px] rounded-s-none border border-[#d1d5dc] bg-white px-3 text-[13px] leading-4 text-[#333] outline-none focus:border-sky-400"
                 :class="{ 'text-[#949494]': isHighlighted }"
                 @keyup.enter="doSearch($event ,search)" @keydown="handleKeyDown($event)"/>
        </div>
      </template>

      <!-- Sort By beside the search box: find / order / filter sit together on the left of the toolbar.
           sortDirectionsOnly: no usable sort FIELD, so the dropdown offers just Ascending/Descending. -->
      <SortByDropdown v-if="!hideSortControl && (sortableColumns.length || sortDirectionsOnly)" v-model="sortBy"
                      :columns="sortDirectionsOnly ? [] : sortableColumns" />

      <!-- trailing controls after Sort By (the list pages' Filter button) -->
      <slot name="afterSearch" />

		</div>

		<!-- a box under the toolbar, above the rows (the list pages' filter panel) -->
		<div v-if="showTable && $slots.belowToolbar" class="dt-below-toolbar"><slot name="belowToolbar" /></div>

		<v-server-table v-if="showTable" ref="table" :url="endPoint" :columns="columnArray" :options="optionsObject" @error="onError" :name="scroll_to" @loaded="onLoaded" @row-click="e => $emit('row-click', e)" :style="styleObj" :key="counter">

            <template #id="{row}">

                <!-- the checkbox column has no header text, so without a name a screen
                     reader announces one bare "checkbox" per row. `select` + the row's own
                     id is the closest thing to a per-row name the table has here. -->
                <input type="checkbox" :aria-label="trans('select')" @change="unmarkAll()" :value="scroll_to === 'plugins-list' ? row.path : row.id"
                       :disabled="(scroll_to === 'plugins-list' ? (row.is_update === null || row.license_status === 0 || row.is_update === 2) : false)
                       || (hideCheckboxForLoggedIn && (row.id === auth?.user_data.id))
                       || (disableCheckbox && (row?.available_seats < 1 || row?.assigned_to_user))
                       || disableBox" v-model="markedRows">

            </template>

            <!-- leading controls INSIDE the library's limit row, ahead of the per-page
                 select (VtServerTable renders beforeLimit, then the selector, then
                 afterLimit). The bulk-action control on the client ticket list rides
                 here. Additive: a caller that fills nothing renders nothing. -->
            <template #beforeLimit>
                <slot name="beforeLimit" />
            </template>

            <template #afterLimit>
                <!-- the pager sits with the per-page select: "how much, and where" on the right of the toolbar -->
                <!-- own top pager (`topPager`): from-to of total + prev/next, the list pages' toolbar recipe -->
                <div v-if="topPager && topPagerMeta.total > 0" class="flex items-center gap-1.5">

                  <span class="hidden whitespace-nowrap px-1 text-xs text-[#4a5565] sm:inline">
                    {{ topPagerMeta.from }} - {{ topPagerMeta.to }}{{ trans('of') }}{{ topPagerMeta.total }}
                  </span>

                  <button type="button" :disabled="!topPagerMeta.hasPrev" :aria-label="trans('previous')" v-tooltip="trans('previous')" @click="onExternalPaginate({ name: scroll_to, direction: 'prev' })"
                    class="flex h-8 w-8 shrink-0 cursor-pointer items-center justify-center rounded-[4px] border border-[#d1d5dc] bg-white text-[#4a5565] transition-colors hover:bg-[#f5f7f9] disabled:cursor-not-allowed disabled:opacity-40">
                    <mat-icon icon="fas fa-chevron-left text-xs" />
                  </button>

                  <button type="button" :disabled="!topPagerMeta.hasNext" :aria-label="trans('next')" v-tooltip="trans('next')" @click="onExternalPaginate({ name: scroll_to, direction: 'next' })"
                    class="flex h-8 w-8 shrink-0 cursor-pointer items-center justify-center rounded-[4px] border border-[#d1d5dc] bg-white text-[#4a5565] transition-colors hover:bg-[#f5f7f9] disabled:cursor-not-allowed disabled:opacity-40">
                    <mat-icon icon="fas fa-chevron-right text-xs" />
                  </button>
                </div>
                <slot name="afterLimit" />
            </template>

		</v-server-table>

		<!-- dual-class: Bootstrap callout stays live in Bootstrap panels; the
		     Tailwind classes render the agent-panel error box -->
		<div v-if="!showTable && error_message" class="rounded-[6px] border border-red-200 bg-red-50 p-4 text-[13px] leading-4 text-red-700">

			<p class="m-0"><mat-icon icon="fa fa-exclamation-triangle" /> {{lang(error_message)}}</p>
		</div>

		<!-- one loader for every fetch: `loading` = first load, `isLoading` =
		     paginate / sort / limit / filter (set from the vue-tables loading
		     event, cleared on loaded|error). This div lives in DataTable's OWN
		     template, so it re-renders whenever either flag flips — the old
		     paginate spinner sat in vue-tables' #afterTable slot behind a
		     `<template v-if>`, i.e. a slot that only exists while loading, and
		     the library renders slots from a `this.$parent.$slots` lookup taken
		     during ITS render, so a slot that appears mid-flight was missed. -->
		<!-- first load: five grey placeholder rows; later fetches keep the rows (faded, see
		     .datatable-busy) under a thin moving bar -->
		<div v-if="(loading || isLoading) && !disableLoader" class="datatable-loader" :class="loading ? 'skeleton' : 'is-refresh'" role="status" aria-busy="true">
			<span class="sr-only">{{ lang('loading') }}</span>
			<template v-if="loading">
				<span v-for="r in 5" :key="r" class="datatable-skel-row" aria-hidden="true">
					<span class="skel" style="width: 28%"></span><span class="skel" style="width: 14%"></span>
					<span class="skel" style="width: 12%"></span><span class="skel" style="width: 16%"></span>
				</span>
			</template>
        </div>


        <!-- bottomPagination=false hides this block too — the page renders its
             own toolbar pager off the datatable-page-meta broadcast -->
        <!--
            Inside `.dt-sticky-shell` this band is placed in the shell's pager row and pinned at
            the foot while the rows scroll (components.css). Outside one it is an ordinary block
            at the end of the table, as before.
        -->
        <!--
            🔴 The GUARD is on the wrapper, not just on its children (2026-09-29). Both
            children are gated on `show_pagination && bottomPagination`, so on every table
            that does NOT run in show_pagination mode this div still rendered — EMPTY — and
            `components.css` places it at `grid-row: 3; grid-column: 1` with `background:
            #fff`: the same cell as the library's own `.VuePagination` band, and later in
            DOM order. Its white background therefore painted OVER the library pager.

            The symptom is specific and very misleading: only the DISABLED page buttons
            survive, because `opacity: .45` promotes them into their own stacking context,
            which paints after the covering background. Everything else — boxes, colours,
            `visibility` — measures correct while nothing is drawn, so it reads as "the page
            numbers are missing" rather than "something is painted on top of them".

            Two pages had already worked around it locally with
            `#id.dt-sticky-shell .pagination-container { display: none }`
            (MyTicketsIndex, SD AssetPage); both are now redundant but harmless.
        -->
        <div v-if="showTable && !loading && show_pagination && showBottomPager" class="pagination-container">

            <div>

	            <template v-if="total == 1">{{trans('one_record')}}</template>

	            <template v-if="total > 1 && total <= 10">{{ total }} {{trans('records')}}</template>

              <template v-if="total > 10">{{trans('showing')}} {{ from }} {{trans('page_to')}} {{ to }} {{trans('of')}} {{ total }} {{trans('records')}}</template>
            </div>

            <!--
                🔴 2026-09-15 -- a NUMBERED pager here, not prev/next (user: "make pagination
                like other associates tabs"). `show_pagination` mode paginates by rewriting
                `?page` on the endpoint, and the API is Laravel-paginated, so a page NUMBER is
                as reachable as a direction -- the old <simple-pagination> only ever offered
                one step at a time because that is all `next_page_url` / `prev_page_url` give.
                Every table that does NOT run in show_pagination mode already has the numbered
                pager from the library, so these two modes disagreed for no reason.

                No wrapper class: this sits inside `.datatable`, and the house pager recipe in
                components.css is scoped to exactly that.
            -->
            <div v-if="showTable && !loading && show_pagination && showBottomPager && total > serverPerPage">

                <uib-pagination :records="total" v-model="serverPage" :per-page="serverPerPage"
                                @paginate="goToPage" :options="pagerOptions">

                </uib-pagination>
            </div>
        </div>
    </div>
</template>

<script>

	import {ServerTable} from 'v-tables-3';
	globalThis.app.use(ServerTable);

	import { errorHandler } from '../../helpers/responseHandler';

	import { CLIENT_PAGER_OPTIONS } from '../../helpers/clientPager';

    import {EventBus} from 'v-tables-3';

    import SortByDropdown from './SortByDropdown.vue';

    import axios from "axios";
	// STATIC, not defineAsyncComponent: this spinner is only on screen for the
	// length of a request. In a production build an async component resolves
	// through __vitePreload (modulepreload + dep promises), which landed after
	// the request had already finished, so it never painted. `yarn watch` hid
	// that because a dev dynamic import resolves in one microtask. Costs
	// nothing statically — bootstrap/sharedComponents.js (panel.js) already imports this file.
	import {lang} from "../../helpers/common";
	export default {
    name:'datatable',

		description:'Datatable that handles formatting queries in a way that it makes it easy to integrate with external APIs',

		props:{

			hideCheckboxForLoggedIn : { type : Boolean, default : false },

			/** a short fixed list (the three search engines) has no use for a per-page select, whatever its size */
			hideLimit : { type : Boolean, default : false },

			auth: { type : Object, default : () => ({}) },
			/**
			 * Columns in the datatable.
			 * Columns should atleast have title and field as
			 * @return {Array}  columns in the datatable.(array of objects)
			 */
			dataColumns: {type: Array, required: true},

			option:{type:Object},

			url:{type:String},

			tickets : {type:Function,default : ()=>[]},

			scroll_to : { type: String, default : ''},

			componentTitle : { type : String, default : ''},

			color : { type : String, default : '#3c8dbc'},

			/**
			 * Alert component name to dispatch alert box
			 */
			alertComponentName: { type: String, default: 'dataTableModal' },

			inputStyle: {type:Object, default :  () => ({}) },

		      show_pagination : { type : Boolean, default : false },

		      // false = suppress the library's bottom pager (page renders its own,
		      // e.g. the contacts toolbar from-to/prev/next via datatable-page-meta)
		      bottomPagination : { type : Boolean, default : true },

		      /**
		       * true = this table draws its own compact pager (from-to of total + prev/next) at the end of its
		       * top search strip, and the bottom pager is hidden — the same layout the list pages use. For tables
		       * whose host page has no toolbar of its own (record-view tabs); a host that already renders its own
		       * toolbar pager passes `bottomPagination=false` instead.
		       */
		      topPager : { type : Boolean, default : false },

		      /**
		       * Show the sort dropdown with ONLY the Ascending/Descending rows — no field
		       * picker. For tables whose sortable list does not map to anything the
		       * endpoint accepts.
		       * @type {Boolean}
		       */
		      sortDirectionsOnly : { type : Boolean, default : false },

		      /** a list with one fixed order: no Sort By control at all (the default order still goes to the endpoint) */
		      hideSortControl : { type : Boolean, default : false },

		      disableLoader : {type: Boolean, default: false},

		      btnStyle : {type : Object, default : () => ({})},

		      panel : { type : String, default : 'agent' },

		      disableCheckbox : { type : [String, Boolean], default : false },
		},

		data(){
			
			return{

				columnArray : this.dataColumns,

				optionsObj : this.option,

				endPoint : this.url,

				showTable : true,

				error_message : '',

				loading : true,

				markedRows : [],

				allMarked : false,

                styleObj : { display : 'none'},


                isLoading: false,

                counter : 0,
				
				search_str : '',

		        next_page : '',

		        prev_page : '',

		        /* the numbered pager's state in show_pagination mode; both are derived from the
		           API response in onLoaded, never assumed */
		        serverPage : 1,

		        serverPerPage : 10,

		        /*
		            The shared pager config. `hideCount` is the point: the library builds its own
		            count line from an untranslated ENGLISH template, and the block just above
		            already renders that sentence from lang keys -- so without this the table
		            showed "Showing 1 to 10 of 35 records" TWICE, once translated and once not.
		            It also supplies the real glyphs in place of the library's ASCII brackets.
		            Named for the client panel because that is where it was written; nothing in
		            it is panel-specific.
		        */
		        pagerOptions : CLIENT_PAGER_OPTIONS,

		        total: '',

		        to: '',

		        from: '',

        searchShortCode: '',

        searchFilter: ['id'],

        /** Vue-managed search-by dropdown (replaces the dead Bootstrap toggle) */
        searchByOpen: false,

        /** sort dropdown + density (upstream v9.4.3.9) */
        sortBy: { field: '', label: '', direction: 'asc' },

        // the order the table opened in (its declared orderBy), for "Default order" in Sort By
        initialOrderBy: null,

        dataTotal: null,

        /** from / to / total / hasNext / hasPrev of the page on screen, for the `topPager` strip */
        topPagerMeta: { from: 0, to: 0, total: 0, hasNext: false, hasPrev: false },

        /* page size as the SERVER reported it, so changing the per-page select is followed
           (the library refetches with the new limit); falls back to the option below */
        dataPerPage: null,

        currentPage: 1,

        isCompact: localStorage.getItem('tableDensity') === 'compact',

        search: '',

        filterArray: [],

        disableBox: false,

        hideCheckboxColumn: false,

        baseRequestAdapter: null
			}
		},

		watch: {

			sortBy(val) {
				if (this._syncingFromTable) return;
				if (!val) return;
				// no field chosen (direction-only mode, or a direction picked before a
				// field): keep whatever column orderBy already sorts on rather than
				// silently switching the table to 'id'
				//
				// 🔴 the dotted key is kept WHOLE when the table actually has a column by
				// that name. The report tables identify their columns by the full key --
				// TabularReportLayout builds `visibleColumns[column.key]`, so `department.name`
				// IS the column -- and their adapter forwards `data.orderBy` as `sort-field`,
				// which RelationSortable resolves as a relation + field. Splitting it first
				// sent a bare `department`, and the backend, finding no such column on
				// `tickets`, emitted `ORDER BY tickets.department` and 500'd (user,
				// 2026-09-15). Clicking the column HEADER never had the bug: the library sets
				// orderBy from its own column list, which already holds the full key.
				//
				// The split stays for everything else: tables whose sortable list names a
				// relation the column list does not carry still need the first segment.
				const column = val.field
					? (this.columnArray.includes(val.field) ? val.field : val.field.split('.')[0])
					: (this.optionsObj?.orderBy?.column || 'id');
				this.optionsObj.orderBy = { column, ascending: this.flagFor(val.direction) };
				this.onUpdate();
			},

			url(newValue){
				
				this.endPoint = newValue
			},
			
			option(newValue){
			
				this.optionsObj = newValue
			},
			
			/*
				🔴 Compare by CONTENT, not identity. Resetting to page 1 is right when the column
				SET changes -- a different shape of list has no page 3 to stay on -- but a caller
				whose `columns` is a COMPUTED hands over a brand-new array on every evaluation,
				and this watcher fires on reference. `TicketsTable.columns` derives from
				`tableData`, which its own responseAdapter reassigns on every response, so the
				sequence was: click page 2 -> fetch -> adapter sets tableData -> columns
				re-evaluates to an equal-but-new array -> this watcher resets endPoint to `url`
				-> refetch page 1. The table came straight back (user, 2026-09-16: "when i clcik
				on 2nd page it comes to first page"), and only in `show_pagination` mode, which
				is the only mode this reset runs in.
			*/
			dataColumns(newValue, oldValue){

				this.columnArray = newValue

		        if(this.show_pagination){

		            const sameColumns = Array.isArray(newValue) && Array.isArray(oldValue)
		                && newValue.length === oldValue.length
		                && newValue.every((column, index) => column === oldValue[index]);

		            if(!sameColumns) this.endPoint = this.url;
		        }
			},
			
			markedRows(newValue){
				
				this.tickets(this.markedRows)
				
				return newValue
			},

      search(){

        // Iterate over filterArray and check if each term is still in search
        for (let i = 0; i < this.filterArray.length; i++) {

          const searchTerm = this.filterArray[i];
          // Check if searchTerm is not present in search
          if (!this.search.includes(searchTerm)) {

            let removeFilter = searchTerm.replace('is:', "").trim();

            const index = this.searchFilter.indexOf(removeFilter);

            if (index !== -1) {
              this.searchFilter.splice(index, 1);
            }
            // Remove the element from filterArray
            this.filterArray.splice(i, 1);
            this.search = this.filterArray.filter(term => this.filterArray.includes(term)).join('');
          }
        }
      },
        },

		computed : {

			/** the table's own bottom pager: off when the host draws a toolbar pager (`bottomPagination=false`) or the table draws its top one (`topPager`) */
			showBottomPager(){

				return this.bottomPagination && !this.topPager;
			},

			/*
				One page of results -- nothing the pager can reach. Deliberately `<=`: a total
				that exactly fills one page has no second page either.

				`dataTotal === null` means no response has been read yet, so it stays false and
				the pager renders as it always did until the first load answers.
			*/
			isSinglePage(){

				if(this.dataTotal === null) return false;

				const perPage = this.dataPerPage || this.optionsObj?.perPage || 10;

				return this.dataTotal <= perPage;
			},


			/** true when the table's opening order is a column it can show (so Sort By names that column); false when it is just the server's order */
			hasNamedDefaultSort() {
				const column = this.initialOrderBy?.column;

				return Boolean(column) && column !== 'id';
			},

			sortableColumns() {
				const sortable = this.optionsObj?.sortable || [];
				const headings = this.optionsObj?.headings || {};
				const keys = sortable.filter(key => key !== 'actions' && key !== 'id');

				// The column the table opens sorted by is a choice the menu has to offer and tick, even when it is not one of the columns
				// shown (the recurring list opens by Updated at, which has no column): otherwise the button names a sort the menu does not list.
				const opening = this.hasNamedDefaultSort ? this.initialOrderBy.column : null;
				if (opening && !keys.includes(opening) && !keys.some(key => key.split('.')[0] === opening) && !this.sortDirectionsOnly) keys.push(opening);

				return keys.map(key => ({
					key,
					label: typeof headings[key] === 'string' ? headings[key] : (this.optionsObj?.sortLabels?.[key] || this.readableFieldName(key))
				}));
			},

			optionsObject() {

                const self = this;

                const result = Object.assign({}, self.optionsObj);

                result.texts = {
                  // A table may name its own empty row (the Live chat traffic
                  // list says "No visitors"); everything else keeps the shared copy.
                  noResults: self.optionsObj?.texts?.noResults || self.trans('no_matching_records'),
                  // blank: the spinner above is the only loading affordance, and
                  // the library's in-table row otherwise renders "Loading" text
                  // underneath it. Blanking loadingError too keeps its "Error
                  // loading results" copy from flashing when a fast-typed request
                  // is superseded/aborted before the next one resolves — real
                  // failures surface through the error callout, not this row.
                  loading: '',
                  loadingError: '',
                  count: `${self.lang('showing')} {from} ${self.lang('page_to')} {to} ${self.lang('of')} {count} ${self.lang('records')} |{count} ${self.lang('records')}|${self.lang('one_record')}`,
                };

                if(result.headings && Object.prototype.hasOwnProperty.call(result.headings, 'id')){

                    result.headings = Object.assign({}, result.headings);

                    result.headings.id = function(){

                        return self.h('input',{

                            type : 'checkbox',

                            modelValue : self.allMarked,

                            disabled: self.disableBox,

                            onChange(event) {

                                self.allMarked = event.target.checked;

                                self.toggleAll()
                            }
                        })
                    }
                }

				result.debounce = 700;

				result.alwaysShowPerPageSelect = true;

				// v-tables-3 writes INLINE th styles from these two options — its
				// stickyHeaderBackground DEFAULTS to 'white' even with stickyHeader
				// off, silently overriding any stylesheet header skin. Configure
				// them instead of fighting inline styles: library-native sticky
				// (position:sticky;top:0 per th) + the house-skin grey.
				result.stickyHeader = true;

				result.stickyHeaderBackground = '#f5f7f9';

                /* THE SPINNER IS CLEARED FROM HERE, not from the library's
                 * `loaded` event. v-tables only dispatches `loaded` at the very
                 * END of set-data, and every one of these skips it: a cancelled
                 * request (get-data returns early when response is undefined), a
                 * useDrawCounter mismatch, an adapter that throws, and a
                 * non-numeric `count` (set-data does `throw new Error()` AFTER
                 * assigning the rows — which is why a stalled table shows its
                 * data with the spinner still up and no visible error).
                 * responseAdapter, by contrast, runs for every response that
                 * arrives, before any of those exits. Also coerce `count` so the
                 * throw can't happen, and swallow adapter errors into an empty
                 * page rather than a dead table. */
                const baseResponseAdapter = self.optionsObj.responseAdapter || function (response) {

                    const payload = this.getResponseData(response);

                    return { data: payload.data, count: payload.count };
                };

                result.responseAdapter = function (response) {

                    let adapted;

                    try {

                        adapted = baseResponseAdapter.call(this, response) || {};

                    } catch {

                        adapted = {};
                    }

                    const rows = adapted.data || [];

                    const total = Number(adapted.count);

                    // after set-data has assigned the rows, so they paint together
                    setTimeout(() => {

                        self.isLoading = false;

                        /* 🔴 `loading` and the table's own display were cleared ONLY in
                           onLoaded, which is the library's `loaded` event — and the comment
                           above lists three ways the library bails BEFORE emitting it
                           (draw-counter mismatch, a throwing adapter, a non-numeric count).
                           When that happened the table stayed `display:none` with the
                           spinner up and NOTHING in the console: the projects list, whose
                           endpoint renames the paginator's `data` key, sat like that
                           forever. They are cleared here for the same reason isLoading is —
                           this runs for every response that actually arrives, before any of
                           those exits. onLoaded still does its own work when it fires. */
                        self.loading = false;

                        self.styleObj.display = 'block';

                        self.$emit('loaderState', false);
                    }, 0);

                    return Object.assign({}, adapted, {
                        data: rows,
                        count: Number.isFinite(total) ? total : rows.length,
                    });
                };

                if(this.show_pagination || !this.showBottomPager) {

                    result['pagination'] = { show : false };
                }

                return result
			},

      //  the input text contains the content generated from 'searchFilter'
      isHighlighted() {
        const generatedContent = this.searchFilter.map(key => ('is:' + key + ' ')).join('');
        return this.search === generatedContent;
      },
		},

        mounted() {

            this.baseRequestAdapter = this.optionsObj.requestAdapter;

            if (this.optionsObj.perPage > 50 && this.dataColumns.includes('id')) {
                this.hideCheckboxColumn = true;
            }

          if(this.optionsObj.searchByCode) {

            this.search = this.formatSearchFilter();

            this.filterArray.push(this.search);

            this.getSearchShorCodes();
          }

          document.addEventListener('click', this.onDocumentClick);

          document.addEventListener('keydown', this.onDocumentKeydown);
        },

        beforeUnmount() {

          document.removeEventListener('click', this.onDocumentClick);

          document.removeEventListener('keydown', this.onDocumentKeydown);

          EventBus.off('vue-tables.'+this.scroll_to+'.sorted', this.onTableSorted);
          EventBus.off('vue-tables.limit', this.onTableLimitCheckbox);
          EventBus.off('vue-tables.pagination', this.onTablePagination);
          EventBus.off('vue-tables.limit', this.onTableLimitBroadcast);
          window.emitter.off('datatable-paginate', this.onExternalPaginate);
          EventBus.off('vue-tables.'+this.scroll_to+'.loading', this.onTableLoading);
          EventBus.off('vue-tables.'+this.scroll_to+'.loaded', this.onTableLoaded);
          EventBus.off('vue-tables.'+this.scroll_to+'.error', this.onTableError);

          window.emitter.off('tableDensity', this.onTableDensity);
          window.emitter.off(this.componentTitle+'refreshData', this.onUpdate);
          window.emitter.off(this.componentTitle+'uncheckCheckbox', this.unselectAll);
          window.emitter.off('disableCheckbox', this.disableAll);
        },

		created(){

			window.emitter.on(this.componentTitle+'refreshData',this.onUpdate)

			window.emitter.on(this.componentTitle+'uncheckCheckbox',this.unselectAll);

			window.emitter.on('disableCheckbox', this.disableAll);

			/* REGISTERED IN created(), NOT mounted(): v-server-table is a CHILD, so
			 * its first getData() — and the `loading` dispatch that goes with it —
			 * runs while this component is still rendering, i.e. BEFORE mounted().
			 * Subscribing there missed the opening event of every fresh table, so a
			 * parent driving its own overlay off `loaderState` (the Packages tab,
			 * whose disableLoader suppresses ours) saw no loader at all when the
			 * Orders/Invoice components were swapped.
			 * Named handlers so beforeUnmount can unregister them — tab panels
			 * mount/unmount these tables constantly, and stale global listeners
			 * from destroyed instances broke the live table's event chain. */
			EventBus.on('vue-tables.'+this.scroll_to+'.sorted', this.onTableSorted);

			// what the table opens ordered by, kept so "Default order" in Sort By can put it back
			this.initialOrderBy = this.optionsObj?.orderBy ? { ...this.optionsObj.orderBy } : null;

			this.applyFirstColumnSort();

			this.syncSortByFromOptions();

			window.emitter.on('tableDensity', this.onTableDensity);

			EventBus.on('vue-tables.limit', this.onTableLimitCheckbox);

			if(this.show_pagination){

				EventBus.on('vue-tables.pagination', this.onTablePagination);
			}

			EventBus.on('vue-tables.limit', this.onTableLimitBroadcast);

			// external toolbar pager (contacts-list recipe): a page component can
			// render its own from-to/prev/next and drive this table by name
			window.emitter.on('datatable-paginate', this.onExternalPaginate);

			EventBus.on('vue-tables.'+this.scroll_to+'.loading', this.onTableLoading);

			EventBus.on('vue-tables.'+this.scroll_to+'.loaded', this.onTableLoaded);

			EventBus.on('vue-tables.'+this.scroll_to+'.error', this.onTableError);
		},

		methods :{
      lang,

      onDocumentClick(event) {

        if (this.$refs.searchByEl && !this.$refs.searchByEl.contains(event.target)) this.searchByOpen = false;
      },

      onDocumentKeydown(event) {

        if (event.key === 'Escape') this.searchByOpen = false;
      },

			checkFile() {

        // A search keeps the page size the user chose: it used to force the limit back to 10 (25 for the two plugin lists),
        // so picking 25 or 50 rows and then searching snapped the table to 10. The default is only used before the first
        // load, when there is no chosen size yet. (setLimit also sends the table back to page 1, which a new search wants.)
        const defaultLimit = ['plugins-list', 'available-plugins-list'].includes(this.scroll_to) ? 25 : 10;
        this.$refs.table.setLimit(Number(this.dataPerPage) || defaultLimit);
				this.$refs.table.setFilter(this.search_str)
			},

			unmarkAll() {
				this.allMarked = false;
			},

      disableAll(value) {
        this.disableBox = value;
      },

			unselectAll() {
				this.allMarked = false;
				this.markedRows = [];
			},

			toggleAll() {
				if (this.allMarked) {
					this.markedRows = this.$refs.table.data
						.filter(row => {

							const shouldExcludeLoggedInUser = this.hideCheckboxForLoggedIn && (row.id === this.auth?.user_data.id);

							const exclude = this.disableCheckbox && (row?.available_seats < 1 || row?.assigned_to_user);

							const shouldExcludePluginsList = this.scroll_to === 'plugins-list' &&
								(row.is_update === null || row.license_status === 0 || row.is_update === 2);

                return !shouldExcludeLoggedInUser && !shouldExcludePluginsList && !exclude;
						})
						.map(row => this.scroll_to === 'plugins-list' ? row.path : row.id)
						.filter(Boolean);
				} else {
					this.markedRows = [];
				}
			},

			onUpdate() {
				this.counter++;
			},

			/**
			 * What the table's `ascending` flag means to the page that owns it. v-tables-3 sets it true for the UP arrow, so a page's
			 * requestAdapter should send `ascending ? 'asc' : 'desc'` and opts in with `sortFlagMeansAscending: true`. Pages written before
			 * that read it the other way round (`ascending ? 'desc' : 'asc'`, so their arrows run backwards), and keep that meaning until
			 * they are moved over one by one: this is the "Sort By" picker's half of the same convention.
			 */
			flagFor(direction) {
				return this.optionsObj?.sortFlagMeansAscending ? direction === 'asc' : direction === 'desc';
			},

			/** the inverse of flagFor: the picker's direction for the table's current `ascending` flag */
			directionOf(ascending) {
				const sortsUp = this.optionsObj?.sortFlagMeansAscending ? ascending : !ascending;

				return sortsUp ? 'asc' : 'desc';
			},

			/**
			 * Point the "Sort By" dropdown at the column the table is ACTUALLY sorted by.
			 * It was only ever updated after a user clicked a header or picked a field, so
			 * on first load it fell back to a hardcoded "Id" — e.g. the Category table opens
			 * sorted by Display Order (the arrow sits on that header) while the dropdown
			 * claimed "Id", which is not even one of its options.
			 */
			/**
			 * A table that opens with no column of its own as its order (id / nothing) used to offer a separate "Default order" entry, which
			 * read as a sort field nobody could place. It now opens on its first sortable column instead, so Sort By always names a real field.
			 */
			applyFirstColumnSort() {
				if (this.sortDirectionsOnly || this.hasNamedDefaultSort || !this.sortableColumns.length || !this.optionsObj) return;

				const first = this.sortableColumns[0].key;
				const ascending = this.optionsObj.orderBy ? this.optionsObj.orderBy.ascending : this.flagFor('asc');

				this.optionsObj.orderBy = { column: this.columnArray.includes(first) ? first : first.split('.')[0], ascending };
			},

			syncSortByFromOptions() {
				const orderBy = this.optionsObj?.orderBy;
				const column = orderBy?.column;

				if (!column) return;

				const found = this.sortableColumns.find(c => c.key === column || c.key.split('.')[0] === column);

				let label = found?.label;

				// a sort column that is not offered in the picker is still the real sort:
				// name it by its heading rather than letting the button say "Id"
				if (!label && column !== 'id') {
					const heading = this.optionsObj?.headings?.[column];
					label = typeof heading === 'string' ? heading : (this.optionsObj?.sortLabels?.[column] || this.readableFieldName(column));
				}

				// A table whose declared sort IS `id` has no honest label: id is not in the picker
				// and usually is not even a column. It used to be labelled "Id" purely to get past
				// the guard below, because its DIRECTION still has to reach the menu — a table that
				// opens newest-first used to tick "Ascending" over rows that were descending.
				// Now it syncs with an EMPTY label instead (QA 371): the direction still shows, and
				// the button says just "Sort by" rather than naming a field the menu cannot offer.
				if (!label && column !== 'id') return;

				// a direction-only table offers no field to name, so the button must not advertise one (the plugins list opened as "Sort By: Status")
				if (this.sortDirectionsOnly) label = '';

				this._syncingFromTable = true;
				this.sortBy = { field: found ? found.key : '', label: label || '', direction: this.directionOf(orderBy.ascending) };
				this.$nextTick(() => { this._syncingFromTable = false; });
			},

			/**
			 * A field with no heading of its own used to be named by its raw key in the Sort By button and menu (`updated_at`,
			 * `avg_response_time`). It is named the way the app words it when there is a translation for the key, and otherwise as plain words
			 * ("Updated at", "Avg response time").
			 */
			readableFieldName(key) {
				const translated = this.trans(key);

				if (translated && translated !== key) return translated;

				const words = String(key).replace(/[._-]+/g, ' ').trim();

				return words.charAt(0).toUpperCase() + words.slice(1);
			},

			onTableSorted({ column, ascending }) {
				const found = this.sortableColumns.find(c => c.key === column || c.key.split('.')[0] === column);
				if (found) {
					this._syncingFromTable = true;
					this.sortBy = { field: found.key, label: found.label, direction: this.directionOf(ascending) };
					this.$nextTick(() => { this._syncingFromTable = false; });
				}
			},

			onTableDensity(val) {
				this.isCompact = val === 'compact';
			},

			onTableLimitCheckbox(value) {
				if (value > 50 && this.dataColumns.includes('id')) {
					this.hideCheckboxColumn = true;
					this.unselectAll();
				} else {
					this.hideCheckboxColumn = false;
				}
			},

			onTablePagination() {
				this.endPoint = this.url;
			},

			onTableLimitBroadcast(value) {
				window.emitter.emit('updatedLimit', value);
			},

			onTableLoading() {
				this.$emit('loaderState', true);
				this.isLoading = true;
			},

			/* 🔴 These two handle the LIBRARY'S OWN EventBus events, which fire even when the
			   component-level `@loaded` does not — and `@loaded` (onLoaded) was the only place
			   clearing `loading` and un-hiding the table. When the library finished a cycle
			   without emitting the component event (its documented bail-outs: draw-counter
			   mismatch, a throwing adapter, a non-numeric count), `isLoading` cleared here but
			   `loading` stayed true and styleObj.display stayed 'none' — a spinner over a
			   hidden table with the rows sitting in the payload and nothing in the console.
			   It was intermittent because it depended on the column-config response landing
			   before or after the list response, which is why a refresh usually "fixed" it
			   (user, 2026-09-28: "response received still stuck with loader - not always").
			   Both are cleared here now; onLoaded still does its own pager-meta work. */
			onTableLoaded() {
				this.isLoading = false;
				this.loading = false;
				this.styleObj.display = 'block';
				this.$emit('loaderState', false);
			},

			onTableError() {
				this.isLoading = false;
				this.loading = false;
				this.styleObj.display = 'block';
				this.$emit('loaderState', false);
			},

			onError(data){

				if(data && data.response && data.response.status) {

					if(data?.status === 404){

						window.location.href = window.axios.defaults.baseURL + '/404';

						return
					}


					if(this.alertComponentName && data && data.response && data.response.status) {

						errorHandler(data, this.alertComponentName)

					} else {

						if(data && data.response) {

							this.error_message = data.response.data.message;

							this.onUpdate();
						}
					}

					if(data && data.response && data.response.data.message === 'Invalid API end-point'){

						this.$refs.table.refresh();

						this.showTable = true;

						this.loading = true;
					} else {

						this.showTable = true

						this.loading = false
					}
				}

			},

            /** `{ total }` taken from the table library's own row count, or null when it has none (see onLoaded) */
            libraryCountMeta() {

                const total = Number(this.$refs.table?.count);

                return Number.isFinite(total) ? { total } : null;
            },

            onLoaded(resp){

                // broadcast pager meta so a page toolbar can render its own
                // from-to/prev/next pager (keyed by table name; laravel paginator
                // shape — some endpoints wrap it in `message` instead of `data`).
                // Pick whichever part actually IS the paginator, in precedence order:
                //   resp.data.data — successResponse('', $paginator->toArray()), the common case
                //   resp.data.message — /get-comment puts the paginator here and its own tab
                //     COUNTS in `data`, so a plain ?? took the counts object
                //   resp.data — the endpoint returned the paginator itself, unwrapped
                //     (RatingsController::getRatingsList does this: no successResponse, so
                //     `total` sits at the top level and `data` is the row array). Without
                //     this third case those tables broadcast no meta at all and their
                //     toolbar pager never appeared.
                //   resp.data.data.data — successResponse with the paginator under a KEY
                //     alongside others, e.g. EleaAssistant's crawlGet returns
                //     ['category' => …, 'data' => $paginator], so `total` sits two levels in.
                //     Every Elea data-source list broadcast no meta at all without this, and
                //     their toolbar pagers stayed invisible; the show_pagination branch below
                //     already reaches for the same shape via its componentTitle check.
                const meta = [resp?.data?.data, resp?.data?.message, resp?.data, resp?.data?.data?.data]
                    .find(candidate => candidate && candidate.total !== undefined);

                // 🔴 total and per_page come from that SAME resolution, not from a hard-coded
                // `resp.data.data`. They used to read the narrow path, so on every endpoint
                // that puts its paginator anywhere else `dataTotal` stayed null and the
                // classes keyed on it never applied -- `datatable-empty` included, which is
                // why an empty one of those tables still drew a pager after that fix.
                // `successResponse($paginator)` passes it as the MESSAGE argument (the helper's
                // first parameter is $message, the second is $data), and the client org users
                // list -- GuestController::getOrgUserList -- is exactly that shape.
                if (meta) {
                    this.dataTotal = meta.total;
                    this.dataPerPage = Number(meta.per_page) || null;
                }

                /*
                    A paginator in the response is the usual source. Some endpoints answer with rows only and let the page's
                    responseAdapter hand the library a `count`; the library keeps that on the table, so it stands in for the total
                    here and the toolbar pager still appears for those lists.
                */
                const pagerMeta = (meta && meta.total !== undefined) ? meta : this.libraryCountMeta();

                if (pagerMeta) {
                    this.next_page = pagerMeta.next_page_url;
                    this.prev_page = pagerMeta.prev_page_url;
                    /*
                        Not every endpoint answers with a full Laravel paginator: some send only `total` next to
                        their own rows key (the organisation page's SD Associates > Changes / Releases do), so
                        from / to / the next-prev links and the page number are absent. Derive them from the
                        library's own page and limit, which are what it asked the endpoint for. A real paginator's
                        values always win.
                    */
                    const perPage = Number(pagerMeta.per_page) || Number(this.$refs.table?.limit) || this.optionsObj?.perPage || 10;
                    // the page the response answers: its own request carries it (the library's `page` is updated only after this event)
                    const requestedPage = Number(resp?.config?.params?.page) || Number(new URLSearchParams(String(resp?.config?.url || '').split('?')[1] || '').get('page'));
                    const page = Number(pagerMeta.current_page) || requestedPage || Number(this.$refs.table?.page) || 1;
                    const total = Number(pagerMeta.total) || 0;

                    this.currentPage = page;
                    const pageMeta = {
                        name: this.scroll_to,
                        from: pagerMeta.from ?? (total ? (page - 1) * perPage + 1 : 0),
                        to: pagerMeta.to ?? Math.min(page * perPage, total),
                        total: pagerMeta.total,
                        hasNext: 'next_page_url' in pagerMeta ? !!pagerMeta.next_page_url : page * perPage < total,
                        hasPrev: 'prev_page_url' in pagerMeta ? !!pagerMeta.prev_page_url : page > 1,
                    };

                    this.topPagerMeta = pageMeta;

                    window.emitter.emit('datatable-page-meta', pageMeta);
                }


                if(this.show_pagination && meta){
                  /*
                      🔴 `meta`, not a hand-rolled `resp.data.data` with a DataSource special
                      case. That branch threw a TypeError on any endpoint whose paginator sits
                      elsewhere -- `successResponse($paginator)` puts it in `message`, and the
                      client org users list is exactly that -- so switching such a table into
                      show_pagination mode crashed on the first response. The resolution above
                      already covers all four shapes, DataSource's included (its `resp.data.data`
                      has no top-level `total`, so the finder falls through to the right one).
                  */
                  const data = meta;
                  this.next_page = data.next_page_url;
                  this.prev_page = data.prev_page_url;
                  this.total = data.total;
                  this.to = data.to;
                  this.from = data.from;

                  /*
                      The pager needs the page the SERVER is on, and this response carries it
                      only as from/to/total. `to - from + 1` is the size of the LAST page, which
                      is short -- so per-page comes from `data.per_page` when the API sends it
                      and falls back to the option. Derived, never assumed to be 10.
                  */
                  this.serverPerPage = Number(data.per_page) || this.optionsObj.perPage || 10;
                  this.serverPage = data.current_page
                      ? Number(data.current_page)
                      : Math.floor((Number(data.from || 1) - 1) / this.serverPerPage) + 1;
                }

				this.loading = false

				this.styleObj.display = 'block'
			},

            onExternalPaginate(payload) {

                if (payload?.name !== this.scroll_to) return;

                // show_pagination mode paginates through the endPoint ?page
                // param (its adapter deliberately omits data.page)
                if (this.show_pagination) return this.onPagination(payload.direction === 'next' ? 'next' : 'prev');

                // otherwise drive the library's own page state (setPage →
                // adapter sends data.page) — editing the endPoint ?page is a
                // dead end here because the adapter overrides it with data.page
                const target = payload.direction === 'next' ? this.currentPage + 1 : this.currentPage - 1;

                if (target >= 1 && this.$refs.table) this.$refs.table.setPage(target);
            },

            /*
                Jump straight to a page. Same mechanism onPagination uses -- rewrite `?page` on
                the endpoint -- but with a number rather than a direction.
            */
            goToPage(page) {

                this.endPoint = this.updateQueryParam(this.endPoint, "page", page);

                this.scrollToTable();
            },

            /*
                🔴 Turning a page reloads the rows IN PLACE, and the pager is at the BOTTOM --
                so the reader was left staring at the foot of a fresh page with row 1 off
                screen above them (user, 2026-09-15: "scroll should be to the table"). Send the
                table's own top into view; `scrollIntoView` finds whichever ancestor actually
                scrolls, which differs per panel (#main-content in the client shell).
            */
            scrollToTable() {

                this.$nextTick(() => {

                    /*
                        The TABLE, not `this.$el` (user, 2026-09-15: "scroll should be only to the
                        table"). This component's root also holds the search field, the per-page
                        select and the sort control, so scrolling the root put all of that at the
                        top of the viewport and pushed the rows the reader wanted halfway down it.
                    */
                    /*
                        Through the ROOT REF, never `this.$el`. Even with the root restored to a
                        single element, `$el` is whatever the renderer put first -- one stray
                        comment or `v-if` at the top of the template turns it back into a node
                        with no querySelector, and the failure lands in a promise where it reads
                        as "the pager went back to page 1" rather than as a type error.
                    */
                    const root = this.$refs.dtRoot;

                    const table = root && root.querySelector ? root.querySelector('table') : null;

                    if (table && table.scrollIntoView) {

                        table.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                });
            },

            onPagination(direction) {

                const targetUrl = direction === 'next' ? this.next_page : this.prev_page;

                if (targetUrl) {

                    const url = new URL(targetUrl);

                    const pageValue = url.searchParams.get("page");

                    this.endPoint = this.updateQueryParam(this.endPoint, "page", pageValue);

                    this.scrollToTable();
                }
            },

            updateQueryParam(url, param, value) {

                url = url.replace(/([?&])page=\d+/, '');

                const separator = url.includes('?') ? '&' : '?';

                return `${url}${separator}${param}=${value}`;
            },
      /*
      * this function is used to get the list of data outside this component
      */
      getTableData() {

        return this.$refs.table.data;
      },

      getSearchShorCodes() {
        this.loading = true;
        // Make GET request to fetch search shortcodes
        axios.get('/filter/search-shortcodes').then(res => {
          // Update searchShortCode data property with the response data
          this.searchShortCode = res.data;

          this.loading = false;

        }).catch(() => {

          this.loading = false;
        })
      },

      toggleSearchFilter(event, key) {

        const index = this.searchFilter.indexOf(key);

        if (index !== -1) {

          this.searchFilter.splice(index, 1); // Remove from array if already selected

        } else {

          this.searchFilter.push(key); // Add to array if not yet selected
        }

        let removeFilterRegex = /is:[^ ]+\s/g;
        let searchValue = this.search.replace(removeFilterRegex, '');
        this.search = this.formatSearchFilter() + searchValue;

        this.filterArray = this.searchFilter.map(key => ('is:' + key+' '));

        event.stopPropagation();
      },

      doSearch(event, value) {

        let removeFilter = this.formatSearchFilter();

        let searchValue = value.replace(removeFilter, '');

        let decoded = decodeURIComponent(searchValue).replace(/[^\x20-\x7E]/g, '');

        let searchFilterCopy = [...this.searchFilter];

        if(Array.isArray(searchFilterCopy) && searchFilterCopy.includes('ticket_subject') && searchFilterCopy.includes('ticket_content')) {
          // if ticket_subject and ticket_content, both are present, then replace both with content short code
          searchFilterCopy = searchFilterCopy.filter(item => item !== 'ticket_content' && item !== 'ticket_subject');
          searchFilterCopy.push('content');
        }

        this.optionsObj.requestAdapter = (data) => {

          const base = this.baseRequestAdapter ? this.baseRequestAdapter(data) : {};

          return {
            ...base,
            'search-query': decoded,
            'short_code': searchFilterCopy,
          };
        };

        this.onUpdate(); // refresh table to load new result
      },

      handleKeyDown(event) {
        // Check if backspace key is pressed and all text is selected
        if (event.key === 'Backspace' && this.isAllTextSelected()) {
          // Clear the input field
          this.search = '';
          // Clear the search filters
          this.searchFilter = [];
          // Clear the Filter Array
          this.filterArray = [];
        }
      },

      isAllTextSelected() {

        return document.activeElement.selectionStart === 0 && document.activeElement.selectionEnd === this.search.length;
      },

      formatSearchFilter() {
        // Map each element in searchFilter to a string with 'is:'
        return this.searchFilter.map(key => ('is:'+ key+' ')).join('');
      },
		},

		components : {

            SortByDropdown,
		}
	};
</script>

<style type="text/css">

.VueTables__row a {
  text-decoration: none !important;
}

/* ── House table skin (contacts-list standard, user-approved 2026-08-05:
      "this table we are going to use throughout the system"):
      white airy rows, bottom-only separators (#e5e7eb header / #f3f4f6 rows),
      NO zebra, NO vertical grid, NO outer frame, hover #f5f7f9, #3da6d7 links.
      Scoped to .datatable so EVERY shared DataTable renders identically;
      page-specific id skins (e.g. #tickets-index) still win on specificity. ── */
.datatable .table-responsive {
  overflow-x: auto;
  /* Rounds the header band. Done on the CONTAINER, not on th:first-child /
     th:last-child: those radii ride the first and last COLUMNS, so on a table
     wide enough to scroll sideways they slide off screen and leave the band
     square-cut. Clipping here curves it at the VISIBLE edges at any scroll
     position. Top only — the foot of the scroller is the horizontal
     scrollbar's. */
  border-start-start-radius: 8px;
  border-start-end-radius: 8px;
}
.datatable .VueTables__table {
  width: 100%;
  /* separate (not collapse): collapsed borders + sticky thead make Chrome
     ghost row/header pixels into the gap above the pinned header on scroll */
  border-collapse: separate;
  border-spacing: 0;
  border: 0;
  font-size: 13px;
  line-height: 1.35;
}
.datatable .VueTables__table thead th {
  /* sticky engages wherever the page gives the table a proper vertical
     scroll container (e.g. #my_user lifts overflow off .table-responsive);
     elsewhere it degrades to a normal header */
  position: sticky;
  top: 0;
  z-index: 10;
  background: #f5f7f9;
  color: #333;
  font-size: 13px;
  font-weight: 600;
  text-align: start;
  padding: 14px 12px;
  /* no rules top or bottom — the band carries itself on its grey fill, and a
     1px line under a rounded corner reads as a chipped edge */
  border: 0;
  white-space: nowrap;
  /* neutralize Bootstrap .table-* accent painting (striped/hover skins) */
  --bs-table-accent-bg: transparent;
}
.datatable .VueTables__table tbody td {
  padding: 13px 12px;
  border: 0;
  border-bottom: 1px solid #f3f4f6;
  color: #333;
  vertical-align: middle;
  background: #fff;
  --bs-table-accent-bg: transparent;
}
.datatable .VueTables__table tbody tr { transition: background-color 0.15s; }
.datatable .VueTables__table tbody tr:hover td {
  background: #f5f7f9;
}
/* text links only: a link styled as a button (a row's Pay Now) keeps its own colours */
/* a column a page right-aligns (columnsClasses: the row actions) takes its heading with it */
.datatable .VueTables__table thead th.text-end { text-align: end; }
.datatable .VueTables__table a:not(.client-btn):not(.client-btn-alt) {
  color: #3da6d7;
    font-weight: 500;
}
/* sort arrows — light gray like the contacts header, not full-strength text */
.datatable .VueTables th .VueTables__sort-icon { color: #99a1af; }
/* backend hyperlink HTML cells (name/subject links) — contacts recipe */
.datatable .VueTables__table tbody td .dynamic-hyper-link a {
  color: #3da6d7;
  font-weight: 500;
  text-decoration: none;
}
.datatable .VueTables__table tbody td .dynamic-hyper-link a:hover { text-decoration: underline; }
/* status/verify icon groups (DataTableStatuses) — inherited size bump */
.datatable .VueTables__table tbody td .btn-group { font-size: 14px; }
/* custom checkbox (CheckboxField.vue recipe, contacts-list standard) —
   accent-color lets the browser pick a black glyph on our sky blue;
   this keeps the tick WHITE */
.datatable .VueTables input[type="checkbox"] {
  width: 14px;
  height: 14px;
  appearance: none;
  border: 1px solid #d1d5dc;
  border-radius: 3px;
  background: #fff center no-repeat;
  cursor: pointer;
  vertical-align: middle;
  transition: background-color 0.15s, border-color 0.15s;
}
.datatable .VueTables input[type="checkbox"]:checked {
  border-color: #3da6d7;
  background-color: #3da6d7;
  background-image: url('data:image/svg+xml;charset=utf-8,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2016%2016%22%20fill=%22white%22%3E%3Cpath%20d=%22M12.7%205.1a1%201%200%200%201%200%201.4l-4.8%204.8a1%201%200%200%201-1.4%200L4.1%208.9a1%201%200%201%201%201.4-1.4l1.7%201.7%204.1-4.1a1%201%200%200%201%201.4%200z%22/%3E%3C/svg%3E');
}
.datatable .VueTables__limit {
  display: flex;
  align-items: center;
  /* 12px, matching the toolbar band these controls share a row with -- the pager /
     Filter / Export group is `gap-x-3` (0.75rem). At 8px the left group (Change Status,
     per-page, Sort By) read as a tighter cluster than the buttons at the other end of the
     same row (user, 2026-10-22: "i want similar spacing"). */
  gap: 12px;
  margin-bottom: 12px;
}
.datatable .VueTables__limit-field select {
  height: 32px;
  border: 1px solid #d1d5dc;
  border-radius: 4px;
  padding-block: 0;
  padding-inline-start: 8px;
  font-size: 13px;
  color: #525252;
  background-color: #fff;
  cursor: pointer;
  appearance: none;
  -webkit-appearance: none;
  padding-inline-end: 26px;
  background-image: var(--chevron-down);
  background-repeat: no-repeat;
  background-position: right 9px center;
  /* --chevron-size, not a literal: this rule and components.css's .dt-sticky-shell one have
     EQUAL specificity, so a hardcoded size here silently decides the arrow's size wherever this
     rule is emitted last -- which is how the per-page select kept rendering larger than the
     Change Status / Sort By carets beside it after the artwork was already shared. */
  background-size: var(--chevron-size, 10px 10px);
}
/* toolbar-input recipe (contacts standard); !important beats the classic
   form-control sizing so the input matches the 32px Columns button */
.datatable .globe-search {
  height: 32px !important;
  border: 1px solid #d1d5dc;
  border-radius: 4px;
  padding: 0 12px;
  font-size: 13px;
  color: #333;
  outline: none;
  background: #fff;
}
.datatable .globe-search:focus {
  border-color: #74c0e3;
  box-shadow: none;
}
/* status pills rendered via the dead Bootstrap 'badge' class + inline bg color */
.datatable .badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 10px;
  border-radius: 9999px;
  font-size: 11px;
  font-weight: 600;
  line-height: 1.5;
}
/* library pager: bare <ul> → compact bordered page buttons, active sky */
.datatable .VuePagination nav ul,
.datatable .pagination {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  list-style: none;
  margin: 10px 0 0;
  padding: 0;
}
.datatable .pagination li a,
.datatable .pagination li button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 28px;
  height: 28px;
  padding: 0 6px;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
  background: #fff;
  color: #4a5565;
  font-size: 12px;
  cursor: pointer;
  text-decoration: none;
}
.datatable .pagination li.active a,
.datatable .pagination li.active button {
  background: #3da6d7;
  border-color: #3da6d7;
  color: #fff;
}
.datatable .pagination li.disabled a,
.datatable .pagination li.disabled button {
  opacity: .45;
  cursor: not-allowed;
}
.datatable .VuePagination__count {
  font-size: 12px;
  color: #6a7282;
}
.datatable .pagination-container {
  font-size: 13px;
  color: #4a5565;
}

table{
		border-collapse: collapse;
	}
	.datatable{
		padding-top:10px !important;
		padding-bottom: 10px !important;
	}
	.VueTables__search-field input, .globe-search{
		width : 300px !important;
	}

	.VueTables__search{
		float : right;
	}

	.datatable .VueTables__search{
		display: none;
	}

	/* classic negative margins compensated Bootstrap .row gutters that no
	   longer exist — they pulled the limit select / pagination out of the
	   container edge (looked clipped) */
	.VueTables__limit{
		float : left !important;
	}
	.VuePagination__pagination{
			margin-top: -5px !important;
			float: right !important;
	}
/* Apply left alignment when the language is Arabic */
.rtl .VuePagination__pagination {
  float: left !important;
}
.rtl .VuePagination .text-center{
  text-align: right !important;
  width: inherit;
}
.rtl .VueTables__limit{
  float : right !important;
}
.rtl i {
  margin-left: 5px!important
}
	.VuePagination{
		margin-top: 10px !important;
	}
	.VuePagination__count {
		display: contents;
		margin-top: -10px !important;
	}
	.VuePagination .text-center{
		text-align: left !important;
		width: inherit;
	}
	/*.undefined{*/
	/*	margin-left: 10px !important;*/
	/*}*/
	.VueTables__columns-dropdown button {
		background: none !important;
		border: 1px solid #d4d3d3 !important;
		margin-right: 5px !important;
	}
	.VueTables__columns-dropdown ul li a input{
		width: 13px; height: 13px; padding: 0; margin:0; vertical-align: bottom; position: relative; top: -3px;
		overflow: hidden;
	}
	.overlay-loader {
	  position: absolute;
	  top: 0;
	  width: 100%;
	  height: 100%;
	  background-color: white;
	  opacity: 0.8;
	  filter: blur(5px);
	}

	.clip-loader {
	  position: absolute;
	  left: 50%;
	  right: 50%;
	  bottom: 70%;
	  top: 30%;
	}
	/* placeholder rows (first load) */
	.datatable-skel-row {
		display: flex;
		align-items: center;
		gap: 6%;
		padding: 18px 12px;
		border-bottom: 1px solid #f3f4f6;
	}
	/* refresh: the rows stay, faded, after the same 200ms grace as the placeholders */
	.datatable-busy .VueTables__table tbody {
		opacity: .45;
		pointer-events: none;
		transition: opacity .15s 200ms;
	}
	.datatable-loader.is-refresh {
		position: relative;
		z-index: 11;
		height: 2px;
		overflow: hidden;
	}
	.datatable-loader.is-refresh::before {
		content: "";
		position: absolute;
		inset-block: 0;
		width: 35%;
		background: var(--color-portal-header, #0d6efd);
		animation: datatable-bar 1.1s ease-in-out infinite;
	}
	@keyframes datatable-bar { from { left: -35%; } to { left: 100%; } }
	@media (prefers-reduced-motion: reduce) { .datatable-loader.is-refresh::before { animation: none; left: 0; width: 100%; } }
	.VueTables__table {
		font-size: 13px !important;
	}

	/*.VueTables__table th{
		font-weight: 500 !important;
	}*/
  .pagination-container {
    display: flex;
    justify-content: space-between;
    align-items: center;
  }

.VueTables__sort-icon {
  padding-left: 10px !important;
  cursor: pointer !important;
}

.VueTables__limit-field .form-control{
  cursor: pointer!important;
  /* Do NOT re-enable the native dropdown indicator here. Forcing it back on
     outranked the suppression on the rules that paint the shared --chevron-down
     (this file's .datatable rule and components.css's .dt-sticky-shell one), so the
     per-page select drew the native chevron AND the background one, side by side.
     One shared arrow for every select-like control is the documented intent; see
     tests/Unit/Frontend/Common/SelectArrow.spec.js. */
}

.datatable .VueTables__limit-field label{
  display: none !important;
}

.VueTables .table-responsive{
  width: 100% !important;
  /* Bootstrap's .table-responsive used to provide this — without it the wide
     table forces the WHOLE page to scroll (toolbar included) instead of just
     the table area */
  overflow-x: auto;
}

.datatable .filter-ticket{
  margin-right : 0 !important;
}
.datatable .filter-column{
  max-width: 450px !important;
  width: 300px !important;
}
.datatable .highlighted {
  color: #949494;
}
.datatable .input-search{ height: 35px!important; }

/* density + small-result treatments (upstream v9.4.3.9) */
.datatable-limit-hidden .VueTables__limit-field {
    display: none;
}

.datatable-compact .VueTables__table td,
.datatable-compact .VueTables__table th {
    padding-top: 4px !important;
    padding-bottom: 4px !important;
    line-height: 1.3;
}

.hide-checkbox-column th:first-child,
.hide-checkbox-column td:first-child {
  display: none !important;
}
</style>
