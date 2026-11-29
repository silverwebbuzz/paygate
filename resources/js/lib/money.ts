/**
 * Amounts travel as integer paise (₹1 = 100). Format for display in Indian
 * grouping: 1234567 paise → "₹12,345.67".
 */
export function formatPaise(
    paise: number | null | undefined,
    decimals = 2,
): string {
    if (paise === null || paise === undefined) {
        return '—';
    }

    return (
        '₹' +
        (paise / 100).toLocaleString('en-IN', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals,
        })
    );
}

/**
 * Reports (client request 2026-11-29): no ₹ sign and no thousands commas,
 * just rupees with two decimals: 12345632 paise → "123456.32".
 */
export function plainRupees(paise: number | null | undefined): string {
    if (paise === null || paise === undefined) {
        return '—';
    }

    return (paise / 100).toFixed(2);
}

/** Limits: null means unlimited (an empty limit field on input). */
export function formatLimit(paise: number | null | undefined): string {
    return paise === null || paise === undefined
        ? 'Unlimited'
        : formatPaise(paise, 0);
}
