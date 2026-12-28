import { ref, computed, watch } from 'vue'
import http from '@/plugins/axios'
import { isEmpty, canBeAddon } from '../plans/planFeatures'
import { describeRule } from './dateRules'

// A one-time option is paid once: it has no renewal
// What a term is comes from its period's kind (or the plan itself for an old term with no period), never its name
export const isOnce = row => (row.kind ? row.kind === 'one_time' : !!row.term?.one_time)

const orNull = v => (isEmpty(v) ? null : v)

// Copies { key: row }, so editing the copy leaves the original as it was
const copyRows = rows => Object.fromEntries(Object.entries(rows ?? {}).map(([k, row]) => [k, row ? { ...row } : row]))

// A term's price in a currency, made empty when it has none yet
function priceOf(term, cur) {
    term.prices[cur] ??= { add_price: '', renew_price: '', offer_price: '' }
    return term.prices[cur]
}

function setEnds(term, id, ends) {
    const rule = term.dates[id] ?? {}
    term.dates[id] = ends ? { ...rule, ends, ...(ends === 'custom' ? { every: rule.every ?? 365, unit: rule.unit ?? 'day' } : {}) } : null
}

// A date feature taken off the product is given on no option; the trial's ends with the trial
function sentDate(d, term) {
    if (!d.on) return null
    return term.is_trial ? { ends: 'subscription' } : (term.dates[d.id] ?? null)
}

// The value sent for one option's setting: only what it includes has one
function sentValue(f, cell) {
    if (cell.mode !== 'included') return null
    if (f.type === 'boolean') return '1'
    return orNull(cell.value === null ? null : String(cell.value ?? ''))
}

// One option's setting for a feature, in words
function cellText(f, cell) {
    if (cell.mode === 'optional') return __('message.pricing_paid_addon')
    if (cell.mode !== 'included') return __('message.pricing_excluded')
    if (f.type === 'number') return isEmpty(cell.value) ? __('message.unlimited') : String(cell.value)
    return f.type === 'boolean' || isEmpty(cell.value) ? __('message.pricing_mode_included') : String(cell.value)
}

// Takes a feature off the product
function remove(f) {
    if (f.type === 'date') f.on = false
    else f.mode = 'none'
}

// An option's price boxes: the box id's start, the field and its name
const PRICE_BOXES = [
    ['price', 'add_price', 'message.price'],
    ['offer', 'offer_price', 'message.pricing_offer_pct'],
    ['renew', 'renew_price', 'message.pricing_renewal_price'],
]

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

    // Each option sets every feature its own way, the trial too: f.cells[term.key] = { mode, value }.
    // f.mode is 'none' when the feature is not on the product at all, else it is listed.
    // The trial sells nothing, so an add-on starts off on it; a new trial starts with the product's value.
    const startMode = (f, term) => (f.mode === 'none' || (term.is_trial && f.mode === 'optional') ? 'none' : f.mode)
    const cellOf = (f, term) => (f.cells[term.key] ??= { mode: startMode(f, term), value: f.value })
    const listed = computed(() => features.value.filter(f => f.mode !== 'none'))
    const cellsWith = (f, mode) => paidTerms.value.some(t => t.status && cellOf(f, t).mode === mode)
    const included = computed(() => listed.value.filter(f => cellsWith(f, 'included')))
    const addons = computed(() => listed.value.filter(f => cellsWith(f, 'optional')))
    // Date features (updates, support…) are picked like any feature; on the product, each option sets how long it lasts.
    const listedDates = computed(() => dateFeatures.value.filter(d => d.on))
    const addable = computed(() => [...features.value.filter(f => f.mode === 'none'), ...dateFeatures.value.filter(d => !d.on)].filter(f => f.is_active))

    // The price matrix: every term is a row, enabled when it's on sale. An old plan saved with no
    // term keeps a row of its own.
    const optionRows = computed(() => [
        // A retired plan may share its term with the one on sale: the row shows the one on sale
        ...periods.value.map(p => ({ period: p, term: paidTerms.value.find(t => t.period_id === p.id && t.status) ?? paidTerms.value.find(t => t.period_id === p.id) ?? null })),
        ...paidTerms.value.filter(t => !periods.value.some(p => p.id === t.period_id)).map(t => ({ period: null, term: t })),
    ].map(({ period, term }) => ({
        key:     period ? `p${period.id}` : `t${term.key}`,
        label:   period?.name ?? term.name,
        term,
        periodId: period?.id ?? null,
        kind:    period?.kind ?? null,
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
    // What would stop a save, the same rules the server checks. Each names the box it's about (`id`, the
    // element's id), says it in full (`text`, for the list) and short (`short`, under the box). `missing`:
    // a box left empty, marked once a save was tried; a wrong value is marked at once.
    const keyOf = t => (t.is_trial ? 'trial' : optionRows.value.find(r => r.term === t)?.key)
    const whole = v => /^\d+$/.test(String(v).trim())
    const number = v => String(v).trim() !== '' && Number.isFinite(Number(v)) && Number(v) >= 0
    const MAX = 10000000
    // One feature on one option (or the trial): its amount, then its prices
    function checkCell(f, t, add) {
        const key = keyOf(t)
        const name = t.is_trial ? __('message.pricing_free_trial') : optionRows.value.find(r => r.key === key)?.label
        const cell = cellOf(f, t)
        if (cell.mode === 'included' && f.type === 'number' && cell.value !== null && cell.value !== '' && !(whole(cell.value) && (f.code !== 'agents' || Number(cell.value) <= 9999))) {
            add(`amount-${f.id}-${key}`, __('message.pricing_bad_value', { feature: f.label, term: name }), __('message.pricing_err_whole'))
        }
        if (t.is_trial) return
        const prices = f.prices[t.key] ?? {}
        // An add-on on sale is bought in every currency; an extra unit's price, when typed, is a number
        if (cell.mode === 'optional') currencies.value.forEach(cur => {
            const v = prices[cur]?.unit_price
            if (isEmpty(v)) add(`addon-${f.id}-${key}-${cur}`, __('message.pricing_addon_price_required', { feature: f.label, term: name, currencies: cur }), __('message.pricing_required'), true)
            else if (!number(v) || Number(v) > MAX) add(`addon-${f.id}-${key}-${cur}`, `${f.label}, ${name} ${cur}: ${__('message.pricing_unit_price_range')}`, __('message.pricing_err_number'))
        })
        if (cell.mode === 'included' && f.type === 'number' && cell.value !== null) currencies.value.forEach(cur => {
            const v = prices[cur]?.unit_price
            if (!isEmpty(v) && (!number(v) || Number(v) > MAX)) add(`extra-${f.id}-${key}-${cur}`, `${f.label}, ${name} ${cur}: ${__('message.pricing_unit_price_range')}`, __('message.pricing_err_number'))
        })
    }
    const problems = computed(() => {
        const out = []
        const add = (id, text, short, missing = false, extra = {}) => out.push({ id, text, short, missing, ...extra })
        pricedRows.value.forEach(r => currencies.value.forEach(cur => {
            const pr = r.term.prices[cur] ?? {}
            if (isEmpty(pr.add_price)) add(`price-${r.key}-${cur}`, __('message.pricing_price_required', { term: r.label, currency: cur }), __('message.pricing_required'), true, { key: r.key, cur })
            else if (!whole(pr.add_price)) add(`price-${r.key}-${cur}`, `${r.label} ${cur}: ${__('message.pricing_whole_number')}`, __('message.pricing_err_whole'), false, { key: r.key, cur })
            else if (Number(pr.add_price) > MAX) add(`price-${r.key}-${cur}`, `${r.label} ${cur}: ${__('message.pricing_price_too_high')}`, __('message.pricing_err_high'), false, { key: r.key, cur })
            if (!isEmpty(pr.renew_price) && (!whole(pr.renew_price) || Number(pr.renew_price) > MAX)) add(`renew-${r.key}-${cur}`, `${r.label} ${cur}: ${__('message.pricing_whole_number')}`, __('message.pricing_err_whole'))
            if (!isEmpty(pr.offer_price) && !(number(pr.offer_price) && Number(pr.offer_price) <= 100)) add(`offer-${r.key}-${cur}`, `${r.label} ${cur}: ${__('message.pricing_offer_range')}`, __('message.pricing_err_offer'))
        }))
        const cols = [...pricedRows.value.map(r => r.term), ...(trial.value?.status ? [trial.value] : [])]
        listed.value.forEach(f => cols.forEach(t => checkCell(f, t, add)))
        listedDates.value.forEach(d => pricedRows.value.forEach(r => {
            const rule = r.term.dates[d.id]
            if (rule?.ends === 'custom' && !(whole(rule.every ?? '') && Number(rule.every) >= 1 && Number(rule.every) <= 3650)) {
                add(`every-${d.id}-${r.key}`, __('message.pricing_bad_date', { term: r.label }), __('message.pricing_err_every'), isEmpty(rule.every))
            }
            if (rule?.ends === 'fixed' && !rule.date) add(`fixed_${d.id}_${r.key}`, __('message.pricing_bad_date', { term: r.label }), __('message.pricing_err_date'), true)
        }))
        if (trial.value?.status && !(whole(trial.value.days ?? '') && Number(trial.value.days) >= 1 && Number(trial.value.days) <= 365)) {
            add('trial-days', __('message.pricing_trial_days_range'), __('message.pricing_trial_days_range'), false, { key: 'trial' })
        }
        return out
    })

    // What the server refused on the last save, each on its box when it names one: { id, text, short }.
    // Gone as soon as anything is edited.
    const serverErrors = ref([])
    // The server's field (terms.0.prices.USD.add_price, features.2.terms.1.value, …) as the page's box id
    function boxOf(field) {
        const [kind, i, part, a, b] = field.split('.')
        if (kind === 'terms') return termBox(terms.value[Number(i)], part, a, b)
        if (kind === 'features') return featureBox(features.value[Number(i)], terms.value[Number(a)], part, b)
        return null
    }
    function termBox(t, part, a, b) {
        if (!t) return null
        const key = keyOf(t)
        if (part === 'days') return 'trial-days'
        if (part === 'price_description') return `note-${key}`
        if (part === 'prices' && a) return `${{ add_price: 'price', renew_price: 'renew', offer_price: 'offer' }[b] ?? 'price'}-${key}-${a}`
        if (part === 'dates' && a) return t.dates[a]?.ends === 'fixed' ? `fixed_${a}_${key}` : `every-${a}-${key}`
        return null
    }
    function featureBox(f, t, part, cur) {
        if (!f || !t) return null
        const key = keyOf(t)
        if (part === 'terms') return `amount-${f.id}-${key}`
        if (part === 'prices' && cur) return `${cellOf(f, t).mode === 'optional' ? 'addon' : 'extra'}-${f.id}-${key}-${cur}`
        return null
    }
    function setServerErrors(map) {
        serverErrors.value = Object.entries(map ?? {}).map(([field, msg]) => {
            const text = Array.isArray(msg) ? msg[0] : String(msg)
            return { id: boxOf(field), text, short: text }
        })
    }
    watch([terms, features, dateFeatures, currencies], () => { serverErrors.value = [] }, { deep: true })
    // Everything still to fix: the page's own checks, then what the server said
    const issues = computed(() => [...problems.value, ...serverErrors.value])
    // The note under one box, or null; a box left empty only once a save was tried
    const problemAt = (id, tried) => issues.value.find(x => x.id === id && (tried || !x.missing))?.short ?? null
    const missingPrice = (row, cur) => problems.value.some(x => x.key === row.key && x.cur === cur)

    function termLabel(term) {
        if (term.is_trial) return __('message.pricing_free_trial')
        return periods.value.find(p => p.id === term.period_id)?.name ?? term.name ?? '—'
    }

    // An empty renewal price means "same as the price". Prices are turned into that once, when loaded, and
    // never compared while typing: 500 retyped as 1, 10, 100 must not wipe a renewal price of 100.
    const loadedPrice = pr => (!isEmpty(pr?.renew_price) && String(pr.renew_price) === String(pr.add_price ?? '') ? { ...pr, renew_price: '' } : { ...pr })
    const boxValue = (term, cur, field) => String(term.prices[cur]?.[field] ?? '')
    function setBox(term, cur, field, v) {
        priceOf(term, cur)[field] = v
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
        const dates = copyRows(paidTerms.value[0]?.dates)
        const term = newTerm({ is_trial: false, period_id: periodId, dates })
        const first = paidTerms.value[0]
        features.value.forEach(f => { f.cells[term.key] = first ? { ...cellOf(f, first) } : { mode: f.mode, value: f.value } })
        terms.value.splice(paidTerms.value.length, 0, term)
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

    // One option's setting for a feature: included (with a value), a paid add-on, or off
    function setCell(f, term, mode) {
        const cell = cellOf(f, term)
        cell.mode = mode
        if (mode === 'included' && f.type !== 'number' && isEmpty(cell.value)) cell.value = startValue(f)
        if (mode === 'included' && f.type === 'number' && cell.value === undefined) cell.value = startValue(f)
    }
    const setAll = (f, mode) => paidTerms.value.forEach(t => setCell(f, t, mode))
    const setCellUnlimited = (f, term, on) => { cellOf(f, term).value = on ? null : startValue(f) }

    // A feature added to the product is on every option, the trial too; each can then drop it
    function include(f) {
        f.mode = 'included'
        setAll(f, 'included')
        if (trial.value) setCell(f, trial.value, 'included')
    }
    function sellAsAddon(f) {
        f.mode = 'optional'
        setAll(f, 'optional')
    }

    // Fills the trial with one option's features, once: what's included and the values. The trial
    // sells nothing, so an add-on there is off on it. Afterwards the trial is its own again.
    function copyToTrial(term) {
        if (!trial.value) return
        listed.value.forEach(f => {
            const { mode, value } = cellOf(f, term)
            f.cells[trial.value.key] = { mode: mode === 'optional' ? 'none' : mode, value }
        })
    }

    function addPicked({ ids, asAddon }) {
        features.value.filter(f => ids.includes(f.id)).forEach(f => (asAddon && canBeAddon(f) ? sellAsAddon(f) : include(f)))
        // A date feature starts as long as the subscription on every paid option
        dateFeatures.value.filter(d => ids.includes(d.id)).forEach(d => {
            d.on = true
            paidTerms.value.forEach(t => { t.dates[d.id]?.ends || setEnds(t, d.id, 'subscription') })
        })
    }

    // ── What is sent, and whether it changed ──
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
            dates:             Object.fromEntries(dateFeatures.value.map(d => [d.id, sentDate(d, t)])),
        })),
        features: features.value.map(f => {
            const on = f.mode !== 'none'
            const paid = paidTerms.value.map(t => cellOf(f, t))
            // The product's value: the first paid option's that includes it, else the trial's
            const firstIn = paid.find(c => c.mode === 'included') ?? (trial.value && cellOf(f, trial.value).mode === 'included' ? cellOf(f, trial.value) : null)
            // On the product: included if any option includes it, else an add-on if any sells it
            let mode = 'none'
            if (on && firstIn) mode = 'included'
            else if (on && paid.some(c => c.mode === 'optional')) mode = 'optional'
            // Priced on an option: an add-on there, or an included number that sells extra units
            const priced = cell => cell.mode === 'optional' || (cell.mode === 'included' && f.type === 'number' && cell.value !== null && f.buyMore)
            return {
                id:     f.id,
                mode,
                value:  firstIn ? sentValue(f, firstIn) : null,
                prices: terms.value.map(t => (!t.is_trial && on && priced(cellOf(f, t)) ? filled(f.prices[t.key]) : {})),
                terms:  terms.value.map(t => (on ? { mode: cellOf(f, t).mode, value: sentValue(f, cellOf(f, t)) } : { mode: 'none', value: null })),
            }
        }),
    })

    const dirty = computed(() => saved.value !== '' && JSON.stringify(payload()) !== saved.value)

    // ── What changed, box by box ──
    // Sells extra units on an option: a number it includes, with a limit
    const sellsExtra = (f, term) => f.type === 'number' && cellOf(f, term).mode === 'included' && !isEmpty(cellOf(f, term).value)

    // One option's price boxes, in every currency
    function putPrices(put, { key, label, term }, of) {
        currencies.value.forEach(cur => PRICE_BOXES.forEach(([id, field, name]) =>
            put(`${id}-${key}-${cur}`, `${label} ${cur} · ${__(name)}`, boxValue(term, cur, field), [...of, `cur-${cur}`])))
    }
    // The prices a feature has on a paid option: as an add-on, or for extra units of its limit
    function putFeaturePrices(put, f, { key, label, term }, of) {
        const isAddon = cellOf(f, term).mode === 'optional'
        if (!isAddon && !(f.buyMore && sellsExtra(f, term))) return
        const kind = isAddon ? 'addon' : 'extra'
        const name = isAddon ? f.label : __('message.pricing_extra_of', { feature: f.label })
        currencies.value.forEach(cur => put(`${kind}-${f.id}-${key}-${cur}`, `${label} ${cur} · ${name}`, f.prices[term.key]?.[cur]?.unit_price, [...of, `cur-${cur}`]))
    }

    // Everything on the page as { box: { label, value, of } }, `of` being what the box belongs to
    function boxes() {
        const out = {}
        const put = (id, label, value, of = []) => { out[id] = { label, value: isEmpty(value) ? '' : String(value), of } }
        currencies.value.forEach(cur => put(`cur-${cur}`, cur, __('message.pricing_on_sale')))
        const cols = optionRows.value.filter(r => r.term).map(r => ({ key: r.key, label: r.label, term: r.term }))
        cols.forEach(col => {
            const { key, label, term } = col
            const of = [`opt-${key}`]
            put(`opt-${key}`, label, __(term.status ? 'message.pricing_on_sale' : 'message.pricing_off_sale_state'))
            put(`note-${key}`, `${label} · ${__('message.pricing_description')}`, term.price_description, of)
            putPrices(put, col, of)
            listedDates.value.forEach(d => put(`date-${d.id}-${key}`, `${label} · ${d.label}`, describeRule(term.dates[d.id]), [...of, `feat-${d.id}`]))
        })
        if (trial.value?.status) {
            put('trial-days', __('message.pricing_free_trial'), __('message.pricing_days', { days: trial.value.days }))
            cols.push({ key: 'trial', label: __('message.pricing_free_trial'), term: trial.value })
        }
        listedDates.value.forEach(d => put(`feat-${d.id}`, d.label, __('message.pricing_on_product')))
        listed.value.forEach(f => {
            put(`feat-${f.id}`, f.label, __('message.pricing_on_product'))
            cols.forEach(col => {
                const { key, label, term } = col
                const of = [`feat-${f.id}`, key === 'trial' ? 'trial-days' : `opt-${key}`]
                put(`cell-${f.id}-${key}`, `${label} · ${f.label}`, cellText(f, cellOf(f, term)), of)
                if (!term.is_trial) putFeaturePrices(put, f, col, of)
            })
        })
        return out
    }
    const savedBoxes = ref({})
    // What was edited since the last save: { id, label, before, after }. Something removed is one line, not
    // one per box it had; something added lists the prices typed for it, not every box it starts with.
    const changes = computed(() => {
        const [was, now] = [savedBoxes.value, boxes()]
        return [...new Set([...Object.keys(was), ...Object.keys(now)])].flatMap(id => {
            const { label, of } = now[id] ?? was[id]
            const [before, after] = [was[id]?.value ?? '', now[id]?.value ?? '']
            if (before === after || of.some(x => !now[x])) return []
            if (of.some(x => !was[x]) && !/^(price|offer|renew|addon|extra)-/.test(id)) return []
            return [{ id, label, before, after }]
        })
    })
    const changedIds = computed(() => new Set(changes.value.map(c => c.id)))
    const isChanged = id => changedIds.value.has(id)

    // PHP sends an empty map as [].
    const map = v => (Array.isArray(v) || !v ? {} : v)

    let last = [{}]
    function fill(d, fallbackCurrency) {
        last = [d, fallbackCurrency]
        product.value = d.product
        periods.value = d.periods ?? []
        const fallback = fallbackCurrency ? [fallbackCurrency] : []
        currencies.value = d.currencies?.length ? [...d.currencies] : fallback
        terms.value = (d.terms ?? []).map(t => ({
            ...t,
            key: ++nextKey,
            prices: Object.fromEntries(Object.entries(map(t.prices)).map(([cur, pr]) => [cur, loadedPrice(pr)])),
            dates: Object.fromEntries(Object.entries(map(t.dates)).map(([id, rule]) => [id, rule ? { ...rule } : null])),
        }))
        features.value = (d.features ?? []).map(f => {
            const prices = Object.fromEntries(terms.value.map((t, i) => [t.key, copyRows(map(f.prices?.[i]))]))
            const norm = (mode, v) => {
                if (mode === 'included' && f.type !== 'number' && isEmpty(v)) return f.default_value ?? ''
                return v ?? (f.type === 'number' ? null : '')
            }
            const value = norm(f.mode, f.value)
            const cells = Object.fromEntries(terms.value.map(t => {
                const own = f.terms?.[terms.value.indexOf(t)]
                return [t.key, own ? { mode: own.mode, value: norm(own.mode, own.value) } : { mode: startMode({ mode: f.mode }, t), value }]
            }))
            // Extra units are sold when an option that includes a limited number has a price for it
            const buyMore = f.type === 'number' && terms.value.some(t => cells[t.key]?.mode === 'included' && cells[t.key].value !== null && Object.keys(prices[t.key] ?? {}).length)
            return { ...f, value, prices, cells, buyMore }
        })
        dateFeatures.value = (d.date_features ?? []).map(f => ({ ...f, type: 'date', on: terms.value.some(t => !!t.dates[f.id]?.ends) }))
        warnings.value = d.warnings ?? []
        mixed.value = !!d.mixed
        saved.value = JSON.stringify(payload())
        savedBoxes.value = boxes()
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
        product, currencies, periods, terms, features, dateFeatures, listedDates, warnings, mixed,
        paidTerms, trial, liveLicenses, listed, included, addons, addable, optionRows, pricedRows, active, shown, isPriced, problems, missingPrice, issues, problemAt, serverErrors, setServerErrors,
        termLabel, priceOf, boxValue, setBox, sellsExtra, changes, isChanged, addCurrency, removeCurrency, addTerm, removeTerm, setOption, setTrial,
        cellOf, setCell, setAll, setCellUnlimited, include, sellAsAddon, remove, copyToTrial, addPicked, setEnds, payload, dirty, discard, load, save,
    }
}
