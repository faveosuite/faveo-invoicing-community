import { ref, computed } from 'vue'
import http from '@/plugins/axios'
import { isEmpty, categoryOf, canBeAddon } from '../plans/planFeatures'

/**
 * A product's pricing as one plan: its billing options (plans rows) with prices per currency, the
 * free trial, the features (set once) with add-on prices per option, and each option's dates.
 * Holds the state and the rules; the components only show and edit it.
 *
 * Feature prices are kept by the option's `key` (options added here have no id yet) and sent to
 * the server in the order of `terms`.
 */
export function usePricing(productId) {
    const product = ref(null)
    const currencies = ref([])
    const periods = ref([])
    const terms = ref([])
    const features = ref([])
    const dateFeatures = ref([])
    const warnings = ref([])
    const mixed = ref(false)
    const saved = ref('')

    let nextKey = 0
    const paidTerms = computed(() => terms.value.filter(t => !t.is_trial))
    const trial = computed(() => terms.value.find(t => t.is_trial) ?? null)
    const liveLicenses = computed(() => terms.value.reduce((n, t) => n + (t.live_licenses ?? 0), 0))

    const included = computed(() => features.value.filter(f => f.mode === 'included'))
    const addons = computed(() => features.value.filter(f => f.mode === 'optional'))
    const addable = computed(() => features.value.filter(f => f.mode === 'none' && f.is_active))
    // Included features with a value to set get a row; on/off ones are chips per category.
    const valued = computed(() => included.value.filter(f => f.type !== 'boolean'))
    const switchGroups = computed(() => {
        const byName = new Map()
        included.value.filter(f => f.type === 'boolean').forEach(f => byName.set(categoryOf(f), [...(byName.get(categoryOf(f)) ?? []), f]))
        return [...byName].map(([name, items]) => ({ name, items }))
    })

    // The price matrix: every term is a row, enabled when it's on sale. An old plan saved with no
    // term keeps a row of its own.
    const optionRows = computed(() => [
        ...periods.value.map(p => ({ period: p, term: paidTerms.value.find(t => t.period_id === p.id) ?? null })),
        ...paidTerms.value.filter(t => !periods.value.some(p => p.id === t.period_id)).map(t => ({ period: null, term: t })),
    ].map(({ period, term }) => ({
        key:     period ? `p${period.id}` : `t${term.key}`,
        label:   period?.name ?? term.name,
        term,
        periodId: period?.id ?? null,
        on:      !!term?.status,
        offText: term && !term.status && term.in_use ? __('message.pricing_off_in_use') : undefined,
    })))
    // Feature prices: one row per option on sale
    const pricedRows = computed(() => optionRows.value.filter(r => r.on))

    // The currency being previewed; the matrix, chips and preview all follow it.
    const active = ref('')
    const shown = computed(() => (currencies.value.includes(active.value) ? active.value : currencies.value[0] ?? ''))
    // Priced in a currency = every option on sale has a price in it.
    const isPriced = cur => pricedRows.value.length > 0 && pricedRows.value.every(r => !isEmpty(r.term.prices[cur]?.add_price))

    // What would stop a save: an option on sale without a price in a currency, a trial without days.
    const problems = computed(() => [
        ...pricedRows.value.flatMap(r => currencies.value.filter(cur => isEmpty(r.term.prices[cur]?.add_price))
            .map(cur => ({ key: r.key, cur, text: __('message.pricing_price_required', { term: r.label, currency: cur }) }))),
        ...(trial.value?.status && !(Number(trial.value.days) >= 1 && Number(trial.value.days) <= 365)
            ? [{ key: 'trial', cur: null, text: __('message.pricing_trial_days_range') }] : []),
    ])
    const missingPrice = (row, cur) => problems.value.some(x => x.key === row.key && x.cur === cur)

    function termLabel(term) {
        if (term.is_trial) return __('message.pricing_free_trial')
        return periods.value.find(p => p.id === term.period_id)?.name ?? term.name ?? '—'
    }

    function priceOf(term, cur) {
        term.prices[cur] ??= { add_price: '', renew_price: '', offer_price: '' }
        return term.prices[cur]
    }

    // ── Currencies and billing options ──
    function addCurrency(code) {
        if (code && !currencies.value.includes(code)) currencies.value.push(code)
    }

    function removeCurrency(code) {
        currencies.value = currencies.value.filter(c => c !== code)
    }

    const newTerm = extra => ({ key: ++nextKey, id: null, status: true, price_description: '', prices: {}, dates: {}, live_licenses: 0, in_use: false, ...extra })

    function addTerm(periodId) {
        if (!periodId) return
        // Starts with the first option's dates (updates, support), so none is forgotten.
        const dates = JSON.parse(JSON.stringify(paidTerms.value[0]?.dates ?? {}))
        terms.value.splice(paidTerms.value.length, 0, newTerm({ is_trial: false, period_id: periodId, dates }))
    }

    function removeTerm(term) {
        terms.value = terms.value.filter(t => t !== term)
    }

    // Switching an option off: one that orders use is kept off sale, an unused one goes.
    function switchTerm(term, on) {
        if (on || term.in_use) term.status = on
        else removeTerm(term)
    }

    function setOption(row, on) {
        if (row.term) switchTerm(row.term, on)
        else if (on) addTerm(row.periodId)
    }

    function setTrial(on) {
        if (trial.value) switchTerm(trial.value, on)
        else if (on) terms.value.push(newTerm({ is_trial: true, days: 14 }))
    }

    // ── Features ──
    const startValue = f => (f.type === 'boolean' || f.code === 'agents' ? '1' : (f.default_value ?? ''))

    function include(f) {
        if (f.type === 'boolean') f.prices = {}
        if (f.type !== 'number' && isEmpty(f.value)) f.value = startValue(f)
        if (f.type === 'number' && f.mode !== 'included') f.value ??= startValue(f)
        f.mode = 'included'
    }

    const sellAsAddon = f => { f.mode = 'optional' }
    const remove = f => { f.mode = 'none' }

    function addPicked({ ids, asAddon }) {
        features.value.filter(f => ids.includes(f.id)).forEach(f => (asAddon && canBeAddon(f) ? sellAsAddon(f) : include(f)))
    }

    function setUnlimited(f, on) {
        f.value = on ? null : startValue(f)
        if (on) f.buyMore = false
    }

    function setEnds(term, id, ends) {
        const rule = term.dates[id] ?? {}
        term.dates[id] = ends ? { ...rule, ends, ...(ends === 'custom' ? { every: rule.every ?? 365, unit: rule.unit ?? 'day' } : {}) } : null
    }

    // ── What is sent, and whether it changed ──
    const orNull = v => (isEmpty(v) ? null : v)
    // A currency whose boxes were only shown, never typed in, isn't a price.
    const filled = (byCur = {}) => Object.fromEntries(Object.entries(byCur).filter(([, p]) => Object.values(p ?? {}).some(v => !isEmpty(v))))

    const payload = () => ({
        currencies: currencies.value,
        terms: terms.value.map(t => ({
            id:                t.id,
            is_trial:          t.is_trial,
            period_id:         t.is_trial ? null : t.period_id,
            days:              t.is_trial ? t.days : null,
            status:            !!t.status,
            price_description: t.price_description || null,
            prices:            Object.fromEntries(currencies.value.map(cur => {
                const p = priceOf(t, cur)
                return [cur, { add_price: orNull(p.add_price), renew_price: orNull(p.renew_price), offer_price: orNull(p.offer_price) }]
            })),
            dates:             t.dates,
        })),
        features: features.value.map(f => {
            const priced = f.mode === 'optional' || (f.mode === 'included' && f.type === 'number' && f.value !== null && f.buyMore)
            return {
                id:     f.id,
                mode:   f.mode,
                value:  f.mode !== 'included' ? null : f.type === 'boolean' ? '1' : orNull(f.value === null ? null : String(f.value)),
                // Empty: the trial gets the plan's value
                trial_value: f.mode === 'included' && f.type !== 'boolean' && trial.value ? orNull(String(f.trial_value ?? '')) : null,
                prices: terms.value.map(t => (priced && !t.is_trial ? filled(f.prices[t.key]) : {})),
            }
        }),
    })

    const dirty = computed(() => saved.value !== '' && JSON.stringify(payload()) !== saved.value)

    // PHP sends an empty map as [].
    const map = v => (Array.isArray(v) || !v ? {} : v)

    let last = [{}]
    function fill(d, fallbackCurrency) {
        last = [d, fallbackCurrency]
        product.value = d.product
        periods.value = d.periods ?? []
        currencies.value = d.currencies?.length ? [...d.currencies] : (fallbackCurrency ? [fallbackCurrency] : [])
        terms.value = (d.terms ?? []).map(t => ({
            ...t,
            key: ++nextKey,
            prices: { ...map(t.prices) },
            dates: Object.fromEntries(Object.entries(map(t.dates)).map(([id, rule]) => [id, rule ? { ...rule } : null])),
        }))
        features.value = (d.features ?? []).map(f => {
            const prices = Object.fromEntries(terms.value.map((t, i) => [t.key, JSON.parse(JSON.stringify(map(f.prices?.[i])))]))
            const value = f.mode === 'included' && f.type !== 'number' && isEmpty(f.value) ? (f.default_value ?? '') : (f.value ?? (f.type === 'number' ? null : ''))
            const anyPrice = Object.values(prices).some(byCur => Object.keys(byCur).length)
            return { ...f, value, trial_value: f.trial_value ?? '', prices, buyMore: f.mode === 'included' && f.type === 'number' && anyPrice }
        })
        dateFeatures.value = d.date_features ?? []
        warnings.value = d.warnings ?? []
        mixed.value = !!d.mixed
        saved.value = JSON.stringify(payload())
    }

    // Back to what was last loaded or saved
    const discard = () => fill(...last)

    async function load(fallbackCurrency) {
        const res = await http.get(`/pricing/product/${productId}`)
        fill(res.data?.data ?? {}, fallbackCurrency)
    }

    async function save() {
        const res = await http.put(`/pricing/product/${productId}`, payload())
        fill(res.data?.data ?? {})
        return res
    }

    return {
        product, currencies, periods, terms, features, dateFeatures, warnings, mixed,
        paidTerms, trial, liveLicenses, included, addons, addable, valued, switchGroups, optionRows, pricedRows, active, shown, isPriced, problems, missingPrice,
        termLabel, priceOf, addCurrency, removeCurrency, addTerm, removeTerm, setOption, setTrial,
        include, sellAsAddon, remove, addPicked, setUnlimited, setEnds, payload, dirty, discard, load, save,
    }
}
