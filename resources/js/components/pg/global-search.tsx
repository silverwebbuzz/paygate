import { router, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { formatDateTime } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import { cn } from '@/lib/utils';
import { StatusBadge } from './status-badge';

type Kind = 'deposit' | 'withdrawal' | 'partner';
type Result = {
    kind: Kind;
    id: string;
    title: string;
    order_id: string | null;
    utr: string | null;
    partner: string | null;
    amount: number | null;
    status: string;
    at: string | null;
    url: string;
};

const MIN_LENGTH = 3;
const HEADINGS: Record<Kind, string> = {
    deposit: 'Deposits',
    withdrawal: 'Withdrawals',
    partner: 'Partners',
};

const isMac = () =>
    typeof navigator !== 'undefined' &&
    /mac|iphone|ipad/i.test(navigator.userAgent);

/**
 * The top bar's search (UX-83): finds deposits, withdrawals (any date) and,
 * for Admin, partners. ⌘K on a Mac, Ctrl+K elsewhere; arrows and Enter work.
 */
export function GlobalSearch() {
    const portal = usePage().props.auth.user.type;
    const input = useRef<HTMLInputElement>(null);
    const box = useRef<HTMLDivElement>(null);
    const [text, setText] = useState('');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    // The answer and the text it is for; another text means still searching.
    const [answer, setAnswer] = useState<{
        for: string;
        results: Result[];
        failed: boolean;
    } | null>(null);

    const query = text.trim();
    const ready = answer !== null && answer.for === query;
    const results = ready ? answer.results : [];

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (
                event.key.toLowerCase() === 'k' &&
                (event.metaKey || event.ctrlKey) &&
                !event.shiftKey &&
                !event.altKey
            ) {
                event.preventDefault();
                input.current?.focus();
                input.current?.select();
            }
        };
        const onPointer = (event: PointerEvent) => {
            if (!box.current?.contains(event.target as Node)) setOpen(false);
        };
        window.addEventListener('keydown', onKey);
        window.addEventListener('pointerdown', onPointer);

        return () => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener('pointerdown', onPointer);
        };
    }, []);

    useEffect(() => {
        if (query.length < MIN_LENGTH) return;

        const abort = new AbortController();
        const timer = setTimeout(async () => {
            try {
                const response = await fetch(
                    `/search?q=${encodeURIComponent(query)}`,
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        signal: abort.signal,
                    },
                );

                if (!response.ok) throw new Error(String(response.status));

                const body = (await response.json()) as { results: Result[] };
                setActive(0);
                setAnswer({ for: query, results: body.results, failed: false });
            } catch {
                if (!abort.signal.aborted) {
                    setAnswer({ for: query, results: [], failed: true });
                }
            }
        }, 300);

        return () => {
            clearTimeout(timer);
            abort.abort();
        };
    }, [query]);

    const go = (result: Result) => {
        setOpen(false);
        setText('');
        setAnswer(null);
        input.current?.blur();
        router.visit(result.url);
    };

    const onKeyDown = (event: React.KeyboardEvent) => {
        // Enter that only confirms a word in an input method (e.g. Hindi).
        if (event.nativeEvent.isComposing) return;

        if (event.key === 'Escape') {
            setOpen(false);
            input.current?.blur();
        } else if (event.key === 'Enter' && open && results[active]) {
            event.preventDefault();
            go(results[active]);
        } else if (
            (event.key === 'ArrowDown' || event.key === 'ArrowUp') &&
            results.length > 0
        ) {
            event.preventDefault();
            setOpen(true);
            const step = event.key === 'ArrowDown' ? 1 : -1;
            setActive((active + step + results.length) % results.length);
        }
    };

    const message =
        query.length < MIN_LENGTH
            ? `Type at least ${MIN_LENGTH} characters.`
            : !ready
              ? 'Searching…'
              : answer.failed
                ? 'Search did not work. Refresh the page and try again.'
                : results.length === 0
                  ? 'Nothing found.'
                  : null;

    return (
        <div
            ref={box}
            className="relative ml-auto max-w-[340px] min-w-0 flex-[1_1_200px] max-md:hidden"
        >
            <label className="flex h-8 cursor-text items-center gap-2 rounded-lg border border-ln bg-sf2 px-2.5 text-tx3 focus-within:border-ac">
                <Search className="size-3.5 flex-none" />
                <input
                    ref={input}
                    type="text"
                    role="combobox"
                    aria-label="Search"
                    aria-expanded={open && query !== ''}
                    aria-controls="global-search-results"
                    aria-activedescendant={
                        open && results[active]
                            ? `global-search-${results[active].id}`
                            : undefined
                    }
                    autoComplete="off"
                    autoCorrect="off"
                    autoCapitalize="off"
                    spellCheck={false}
                    maxLength={100}
                    value={text}
                    onChange={(event) => {
                        setText(event.target.value);
                        setOpen(true);
                    }}
                    onFocus={() => setOpen(true)}
                    onKeyDown={onKeyDown}
                    placeholder={
                        portal === 'admin'
                            ? 'Search txn ID, UTR, order ID, partner…'
                            : 'Search txn ID, UTR, order ID…'
                    }
                    className="min-w-0 flex-1 truncate bg-transparent text-[12.5px] text-tx outline-none placeholder:text-tx3"
                />
                {text === '' ? (
                    <kbd className="rounded border border-ln bg-sf px-1.5 font-mono text-[10.5px] whitespace-nowrap">
                        {isMac() ? '⌘K' : 'Ctrl K'}
                    </kbd>
                ) : (
                    <button
                        type="button"
                        aria-label="Clear search"
                        onClick={() => {
                            setText('');
                            input.current?.focus();
                        }}
                        className="flex-none hover:text-tx"
                    >
                        <X className="size-3.5" />
                    </button>
                )}
            </label>

            {open && query !== '' && (
                <div
                    id="global-search-results"
                    role="listbox"
                    aria-label="Search results"
                    className="absolute top-full right-0 z-20 mt-1.5 max-h-[420px] w-[420px] overflow-y-auto rounded-lg border border-ln bg-sf shadow-lg"
                >
                    {message && (
                        <p className="px-3 py-6 text-center text-xs text-tx3">
                            {message}
                        </p>
                    )}
                    {results.map((result, index) => (
                        <div key={`${result.kind}-${result.id}`}>
                            {results[index - 1]?.kind !== result.kind && (
                                <p className="border-b border-ln2 bg-sf2 px-3 py-1.5 text-[11px] font-semibold text-tx2">
                                    {HEADINGS[result.kind]}
                                </p>
                            )}
                            <button
                                id={`global-search-${result.id}`}
                                type="button"
                                role="option"
                                aria-selected={index === active}
                                tabIndex={-1}
                                ref={(element) => {
                                    if (index === active) {
                                        element?.scrollIntoView({
                                            block: 'nearest',
                                        });
                                    }
                                }}
                                onMouseMove={() => setActive(index)}
                                onClick={() => go(result)}
                                className={cn(
                                    'flex w-full items-center gap-3 border-b border-ln2 px-3 py-2 text-left',
                                    index === active && 'bg-sf2',
                                )}
                            >
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-[13px] font-medium text-tx">
                                        {result.title}
                                    </span>
                                    <span className="block truncate text-xs text-tx2">
                                        {[
                                            result.order_id,
                                            result.utr && `UTR ${result.utr}`,
                                            result.partner,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                    {result.at && (
                                        <span className="block text-[11px] text-tx3">
                                            {formatDateTime(result.at)}
                                        </span>
                                    )}
                                </span>
                                <span className="flex flex-none flex-col items-end gap-1">
                                    {result.amount !== null && (
                                        <span className="text-[13px] font-semibold text-tx">
                                            {formatPaise(result.amount)}
                                        </span>
                                    )}
                                    <StatusBadge status={result.status} />
                                </span>
                            </button>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
