// A data-table row-click handler that opens the row. Clicks on the row's own controls (links,
// buttons, inputs, popovers) and a click that ends a text selection are left alone.
// Mouse convenience only: each row keeps a real link (its name or number) for the keyboard.
export function openRow(open) {
    return ({ row, event }) => {
        if (event?.target?.closest?.('a, button, input, select, textarea, label, .v-popper')) return
        if (globalThis.getSelection?.()?.toString()) return
        open(row)
    }
}

// Pass as the table option, so rows show they can be clicked
export const clickableRow = () => 'cursor-pointer'
