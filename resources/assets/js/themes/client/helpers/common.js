// Billing adapter: only the helpers the theme components import, same names and behaviour.
// lang() reads billing's translations (lang/<locale>/message.php) instead of a flat key table.
import { __ } from '@/plugins/i18n'

export const lang = (string) => {
	const key = `message.${string}`
	const value = __(key)
	return value === key ? string : value
}

export const getSubStringValue = (name, count) => {
	if (name) {
		const txt = document.createElement('textarea')
		txt.innerHTML = name
		return txt.value.length > count ? txt.value.substring(0, count) + '...' : txt.value
	}
}

export const boolean = (value) => {
	if (Array.isArray(value) && value.length === 0) return false
	switch (value) {
		case 0: case '0': case null: case '': case undefined: case false:
			return false
		default:
			return true
	}
}

// Billing labels have no emoji shortcodes.
export const renderLabelWithEmoji = (content) => content

export const carbonToMomentFormatter = (carbonFormat) => {
	if (!carbonFormat) return 'LLL'
	return carbonFormat.replace('m', 'MM')
		.replace('d', 'DD').replace('i', 'mm')
		.replace('s', 'ss').replace('H', 'HH')
		.replace('F', 'MMMM').replace('g', 'hh')
		.replace('j', 'DD').replace('S', '')
}

export const findObjectByKey = (array, key, value) => {
	for (let i = 0; i < array.length; i++) {
		if (array[i][key] == value) return array[i]
	}
	return null
}

// Visitor's country for the phone field's default flag: the same lookup billing's phone field uses.
export const getCountry = () =>
	fetch('https://ipapi.co/json')
		.then(r => r.json())
		.then(d => {
			const code = d?.country_code
			if (!code || !/^[A-Za-z]{2}$/.test(code)) throw new Error('unable to fetch the country')
			return code.toUpperCase()
		})
