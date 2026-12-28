import { router } from '@inertiajs/react';
import { useEffect } from 'react';

type Options = {
    /** Milliseconds between refreshes. */
    every?: number;
    /** No refresh while a form or dialog that could be disturbed is open. */
    paused?: boolean;
};

/**
 * Live page: loads the given props again every few seconds (5 by default),
 * without a page reload. Skipped while the browser tab is hidden, while the
 * last refresh is still running (slow connection) and while the person is
 * opening another page or filter. The page address is never changed, so a
 * closed panel's id can't come back into it.
 */
export function useAutoRefresh(
    only: string[],
    { every = 5000, paused = false }: Options = {},
): void {
    const names = only.join(',');

    useEffect(() => {
        if (paused) return;

        let running = false;
        let cancel: (() => void) | null = null;
        let visits = 0;

        const offStart = router.on('start', (event) => {
            if (!event.detail.visit.async) visits++;
        });
        const offFinish = router.on('finish', (event) => {
            if (!event.detail.visit.async) visits = Math.max(0, visits - 1);
        });

        const timer = setInterval(() => {
            if (document.hidden || running || visits > 0) return;

            running = true;
            router.reload({
                only: names.split(','),
                preserveUrl: true,
                preserveErrors: true,
                onCancelToken: (token) => {
                    cancel = token.cancel;
                },
                onFinish: () => {
                    running = false;
                    cancel = null;
                },
            });
        }, every);

        return () => {
            clearInterval(timer);
            offStart();
            offFinish();
            cancel?.();
        };
    }, [names, every, paused]);
}
