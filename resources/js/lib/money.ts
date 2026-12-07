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

    // Paise show only when there are some: ₹2,000 but ₹2,000.50
    // (client request 2026-12-07).
    const whole = Math.round(paise) % 100 === 0;

    return (
        '₹' +
        (paise / 100).toLocaleString('en-IN', {
            minimumFractionDigits: whole ? 0 : decimals,
            maximumFractionDigits: decimals,
        })
    );
}

/**
 * Reports (client request 2026-11-29): no ₹ sign and no thousands commas:
 * 12345632 paise → "123456.32", 200000 → "2000".
 */
export function plainRupees(paise: number | null | undefined): string {
    if (paise === null || paise === undefined) {
        return '—';
    }

    return rupeesInput(paise);
}

/**
 * Rupees for a form field: 200000 paise → "2000", 200050 → "2000.50".
 * Paise show only when there are some (client request 2026-12-07).
 */
export function rupeesInput(paise: number): string {
    return (paise / 100).toFixed(2).replace(/\.00$/, '');
}

/** Limits: null means unlimited (an empty limit field on input). */
export function formatLimit(paise: number | null | undefined): string {
    return paise === null || paise === undefined
        ? 'Unlimited'
        : formatPaise(paise, 0);
}
