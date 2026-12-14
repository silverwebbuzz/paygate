import { router } from '@inertiajs/react';

/**
 * Closing a details panel: takes its id (e.g. ?txn=…) out of the page
 * address. Otherwise a refresh, or the live refresh every few seconds,
 * opens the closed panel again (client report 2026-12-14).
 */
export function clearDetailParam(...keys: string[]): void {
    const url = new URL(window.location.href);

    if (!keys.some((key) => url.searchParams.has(key))) {
        return;
    }

    keys.forEach((key) => url.searchParams.delete(key));

    router.replace({
        url: url.pathname + url.search + url.hash,
        props: (props) => ({ ...props, selected: null }),
        preserveState: true,
        preserveScroll: true,
    });
}
