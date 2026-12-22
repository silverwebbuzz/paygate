import * as DialogPrimitive from '@radix-ui/react-dialog';
import { router } from '@inertiajs/react';
import {
    Check,
    Copy,
    KeyRound,
    Puzzle,
    ShieldAlert,
    ShieldCheck,
    Trash2,
    TriangleAlert,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { PgButton } from '@/components/pg/button';
import { ConfirmDialog } from '@/components/pg/confirm-dialog';
import { Panel } from '@/components/pg/data-table';
import { useClipboard } from '@/hooks/use-clipboard';
import { formatDate, formatDateTime } from '@/lib/dates';
import { formatPaise } from '@/lib/money';
import statementExtension from '@/routes/branch/statement-extension';

/**
 * The statement Chrome extension (UX-82), on the branch's Manual Entry tab.
 *
 * - "Extension token": make (or stop) the branch's one token. A new token
 *   is shown once, then only its last 4 characters.
 * - "From extension: to check": lines the extension read from the bank's
 *   statement page. Nothing is added until a branch user checks each line:
 *   "Approve & add" makes it a normal Manual Entry line (the same matching
 *   and auto-approval), "Skip" is for personal entries and never comes back.
 * - "Skipped": the skipped lines, to delete one by one when not needed.
 */
export type ExtensionLine = {
    id: string;
    date: string;
    direction: 'credit' | 'debit';
    amount: number;
    utr: string;
    description: string | null;
    balance: string | null;
    account: string;
    account_number: string | null;
    account_checked: boolean;
    received_at: string;
};

export type ExtensionProps = {
    token: {
        ending: string;
        created_by: string;
        created_at: string;
        expires_at: string;
        last_used_at: string | null;
    } | null;
    lines: ExtensionLine[];
    waiting: number;
    skipped: SkippedLine[];
    skipped_count: number;
} | null;

export type SkippedLine = {
    id: string;
    date: string;
    direction: 'credit' | 'debit';
    amount: number;
    utr: string;
    description: string | null;
    account: string;
    skipped_by: string | null;
    skipped_at: string | null;
};

export function ExtensionTokenButton({
    extension,
}: {
    extension: ExtensionProps;
}) {
    const [open, setOpen] = useState(false);
    const [plain, setPlain] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<'new' | 'stop' | null>(null);
    const [busy, setBusy] = useState(false);

    // The new token arrives once, as flash data.
    useEffect(
        () =>
            router.on('flash', (event) => {
                const value = (event as CustomEvent).detail?.flash
                    ?.extension_token as string | undefined;

                if (value) setPlain(value);
            }),
        [],
    );

    if (!extension) return null;

    const token = extension.token;
    const send = (kind: 'new' | 'stop') => {
        setBusy(true);
        const route =
            kind === 'new'
                ? statementExtension.token.store()
                : statementExtension.token.destroy();
        router.visit(route.url, {
            method: route.method,
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setConfirm(null);
            },
        });
    };

    return (
        <>
            <PgButton onClick={() => setOpen(true)}>
                <Puzzle className="size-3.5" /> Extension token
            </PgButton>

            <DialogPrimitive.Root open={open} onOpenChange={setOpen}>
                <DialogPrimitive.Portal>
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-[rgba(10,15,28,.45)]" />
                    <DialogPrimitive.Content className="fixed top-1/2 left-1/2 z-50 flex w-[min(480px,calc(100vw-32px))] -translate-1/2 flex-col gap-4 rounded-xl border border-ln bg-sf p-5 text-tx shadow-[0_18px_48px_rgba(15,23,42,.18)]">
                        <div>
                            <DialogPrimitive.Title className="text-base font-semibold">
                                Statement extension token
                            </DialogPrimitive.Title>
                            <DialogPrimitive.Description className="mt-1 text-[13px] text-tx2">
                                Paste this token in the A27Pay Statement Chrome
                                extension. The extension reads your open bank
                                statement page and sends the lines here. Nothing
                                is added until you check each line.
                            </DialogPrimitive.Description>
                        </div>

                        {token ? (
                            <div className="rounded-lg border border-ln bg-sf2 px-3 py-2.5 text-[13px]">
                                <div className="flex items-center gap-2 font-medium">
                                    <KeyRound className="size-4 text-ok" />
                                    Active token ending …{token.ending}
                                </div>
                                <div className="mt-1 text-xs text-tx3">
                                    Made by {token.created_by} on{' '}
                                    {formatDateTime(token.created_at)} · works
                                    until {formatDateTime(token.expires_at)} ·
                                    last used{' '}
                                    {token.last_used_at
                                        ? formatDateTime(token.last_used_at)
                                        : 'never'}
                                </div>
                            </div>
                        ) : (
                            <div className="rounded-lg border border-ln bg-sf2 px-3 py-2.5 text-[13px] text-tx2">
                                No active token. Make one to connect the
                                extension.
                            </div>
                        )}

                        <div className="flex justify-end gap-2">
                            {token && (
                                <PgButton
                                    variant="danger"
                                    disabled={busy}
                                    onClick={() => setConfirm('stop')}
                                >
                                    Stop token
                                </PgButton>
                            )}
                            <PgButton
                                variant="primary"
                                disabled={busy}
                                onClick={() =>
                                    token ? setConfirm('new') : send('new')
                                }
                            >
                                {token ? 'Make new token' : 'Make token'}
                            </PgButton>
                        </div>
                    </DialogPrimitive.Content>
                </DialogPrimitive.Portal>
            </DialogPrimitive.Root>

            <ConfirmDialog
                open={confirm !== null}
                onOpenChange={(next) => !next && setConfirm(null)}
                title={
                    confirm === 'stop'
                        ? 'Stop the extension token?'
                        : 'Make a new token?'
                }
                description={
                    confirm === 'stop'
                        ? 'The extension stops sending lines straight away. Lines already waiting stay in the list.'
                        : 'The old token stops working straight away. Paste the new one in the extension.'
                }
                confirmLabel={
                    confirm === 'stop' ? 'Stop token' : 'Make new token'
                }
                tone={confirm === 'stop' ? 'danger' : 'primary'}
                processing={busy}
                onConfirm={() => confirm && send(confirm)}
            />

            <NewTokenDialog plain={plain} onClose={() => setPlain(null)} />
        </>
    );
}

/** The new token, shown once; closes only after "I copied it". */
function NewTokenDialog({
    plain,
    onClose,
}: {
    plain: string | null;
    onClose: () => void;
}) {
    const [copied, copy] = useClipboard();
    const [saved, setSaved] = useState(false);

    return (
        <DialogPrimitive.Root
            open={plain !== null}
            onOpenChange={(open) => {
                if (!open && saved) {
                    setSaved(false);
                    onClose();
                }
            }}
        >
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-[rgba(10,15,28,.45)]" />
                <DialogPrimitive.Content
                    onEscapeKeyDown={(event) =>
                        !saved && event.preventDefault()
                    }
                    onPointerDownOutside={(event) => event.preventDefault()}
                    className="fixed top-1/2 left-1/2 z-50 flex w-[min(520px,calc(100vw-32px))] -translate-1/2 flex-col gap-4 rounded-xl border border-ln bg-sf p-5 text-tx shadow-[0_18px_48px_rgba(15,23,42,.18)]"
                >
                    <div>
                        <DialogPrimitive.Title className="text-base font-semibold">
                            Your new extension token
                        </DialogPrimitive.Title>
                        <DialogPrimitive.Description className="mt-1 text-[13px] text-tx2">
                            Click the A27Pay extension icon in Chrome, paste
                            this token and click Connect.
                        </DialogPrimitive.Description>
                    </div>
                    <div className="flex items-start gap-2 rounded-lg bg-wnb px-3 py-2.5 text-[12.5px] text-wn">
                        <TriangleAlert className="mt-0.5 size-4 flex-none" />
                        This is the only time the token is shown. Do not share
                        it. If it is lost, make a new one.
                    </div>
                    <div className="flex items-center gap-2">
                        <code className="flex-1 rounded-md border border-ln bg-sf2 px-2.5 py-2 font-mono text-[12.5px] break-all">
                            {plain}
                        </code>
                        <PgButton onClick={() => plain && copy(plain)}>
                            {copied === plain ? (
                                <Check className="size-3.5" />
                            ) : (
                                <Copy className="size-3.5" />
                            )}
                            {copied === plain ? 'Copied' : 'Copy'}
                        </PgButton>
                    </div>
                    <label className="flex items-center gap-2 text-[13px]">
                        <input
                            type="checkbox"
                            checked={saved}
                            onChange={(event) => setSaved(event.target.checked)}
                        />
                        I copied the token
                    </label>
                    <div className="flex justify-end">
                        <PgButton
                            variant="primary"
                            disabled={!saved}
                            onClick={() => {
                                setSaved(false);
                                onClose();
                            }}
                        >
                            Done
                        </PgButton>
                    </div>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

/** "From extension": "To check" (approve & add or skip) and "Skipped" (delete). */
export function ExtensionInbox({ extension }: { extension: ExtensionProps }) {
    const [busy, setBusy] = useState<string | null>(null);
    const [skip, setSkip] = useState<ExtensionLine | null>(null);
    const [remove, setRemove] = useState<SkippedLine | null>(null);
    const [tab, setTab] = useState<'check' | 'skipped'>('check');

    if (
        !extension ||
        (extension.lines.length === 0 && extension.skipped_count === 0)
    ) {
        return null;
    }

    const shown =
        tab === 'skipped' || extension.lines.length === 0 ? 'skipped' : 'check';

    const send = (
        id: string,
        route: { url: string; method: 'post' | 'delete' },
    ) => {
        setBusy(id);
        router.visit(route.url, {
            method: route.method,
            preserveScroll: true,
            onFinish: () => {
                setBusy(null);
                setSkip(null);
                setRemove(null);
            },
        });
    };

    const tabButton = (
        key: 'check' | 'skipped',
        label: string,
        count: number,
    ) => (
        <button
            type="button"
            onClick={() => setTab(key)}
            className={`flex items-center gap-1.5 rounded-md px-2.5 py-1 text-[13px] font-semibold ${shown === key ? 'bg-sf text-tx shadow-sm' : 'text-tx3 hover:text-tx'}`}
        >
            {label}
            <span
                className={`rounded-[5px] px-1.5 py-px text-[11px] ${key === 'check' ? 'bg-wnb text-wn' : 'bg-sf2 text-tx2'}`}
            >
                {count}
            </span>
        </button>
    );

    return (
        <Panel className="overflow-hidden border-ac/40">
            <div className="flex flex-wrap items-center gap-2 border-b border-ln2 bg-wnb/40 px-3 py-2">
                <Puzzle className="size-4 text-wn" />
                <span className="text-[13px] font-semibold">
                    From extension
                </span>
                <div className="flex items-center gap-1 rounded-lg bg-sf2/70 p-0.5">
                    {tabButton('check', 'To check', extension.waiting)}
                    {tabButton('skipped', 'Skipped', extension.skipped_count)}
                </div>
                <span className="text-xs text-tx3">
                    {shown === 'check'
                        ? 'Read from your bank statement page. Check each line: Approve & add, or Skip a personal entry.'
                        : 'Lines you skipped. Delete them one by one when you no longer need them.'}
                </span>
            </div>
            <div className="overflow-x-auto">
                {shown === 'check' ? (
                    <table className="w-full text-[13px]">
                        <thead className="bg-sf2 text-left text-xs text-tx3">
                            <tr>
                                <th className="px-3 py-2 font-medium">Date</th>
                                <th className="px-3 py-2 font-medium">
                                    Account
                                </th>
                                <th className="px-3 py-2 font-medium">UTR</th>
                                <th className="px-3 py-2 font-medium">
                                    Narration
                                </th>
                                <th className="px-3 py-2 text-right font-medium">
                                    Credit
                                </th>
                                <th className="px-3 py-2 text-right font-medium">
                                    Debit
                                </th>
                                <th className="px-3 py-2" />
                            </tr>
                        </thead>
                        <tbody>
                            {extension.lines.map((line) => (
                                <tr
                                    key={line.id}
                                    className="border-t border-ln2 align-top"
                                >
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {formatDate(line.date)}
                                    </td>
                                    <td className="px-3 py-2">
                                        <div className="whitespace-nowrap">
                                            {line.account}
                                        </div>
                                        <div
                                            className={`mt-0.5 flex items-center gap-1 text-[11px] ${line.account_checked ? 'text-ok' : 'text-wn'}`}
                                        >
                                            {line.account_checked ? (
                                                <ShieldCheck className="size-3" />
                                            ) : (
                                                <ShieldAlert className="size-3" />
                                            )}
                                            {line.account_checked
                                                ? 'Account matches page'
                                                : 'Account not seen on page: check'}
                                        </div>
                                    </td>
                                    <td className="px-3 py-2 font-mono text-xs whitespace-nowrap">
                                        {line.utr}
                                    </td>
                                    <td className="max-w-[320px] px-3 py-2 text-xs break-words text-tx2">
                                        {line.description ?? '—'}
                                    </td>
                                    <Amounts line={line} />
                                    <td className="px-3 py-2">
                                        <div className="flex justify-end gap-1.5">
                                            <PgButton
                                                variant="primary"
                                                className="h-7 px-2 text-xs"
                                                disabled={busy !== null}
                                                onClick={() =>
                                                    send(
                                                        line.id,
                                                        statementExtension.approve(
                                                            line.id,
                                                        ),
                                                    )
                                                }
                                            >
                                                Approve & add
                                            </PgButton>
                                            <PgButton
                                                className="h-7 px-2 text-xs"
                                                disabled={busy !== null}
                                                onClick={() => setSkip(line)}
                                            >
                                                Skip
                                            </PgButton>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <table className="w-full text-[13px]">
                        <thead className="bg-sf2 text-left text-xs text-tx3">
                            <tr>
                                <th className="px-3 py-2 font-medium">Date</th>
                                <th className="px-3 py-2 font-medium">
                                    Account
                                </th>
                                <th className="px-3 py-2 font-medium">UTR</th>
                                <th className="px-3 py-2 font-medium">
                                    Narration
                                </th>
                                <th className="px-3 py-2 text-right font-medium">
                                    Credit
                                </th>
                                <th className="px-3 py-2 text-right font-medium">
                                    Debit
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Skipped
                                </th>
                                <th className="px-3 py-2" />
                            </tr>
                        </thead>
                        <tbody>
                            {extension.skipped.map((line) => (
                                <tr
                                    key={line.id}
                                    className="border-t border-ln2 align-top"
                                >
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {formatDate(line.date)}
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap">
                                        {line.account}
                                    </td>
                                    <td className="px-3 py-2 font-mono text-xs whitespace-nowrap">
                                        {line.utr}
                                    </td>
                                    <td className="max-w-[320px] px-3 py-2 text-xs break-words text-tx2">
                                        {line.description ?? '—'}
                                    </td>
                                    <Amounts line={line} />
                                    <td className="px-3 py-2 text-xs whitespace-nowrap text-tx2">
                                        {line.skipped_by ?? '—'}
                                        {line.skipped_at && (
                                            <div className="text-[11px] text-tx3">
                                                {formatDateTime(
                                                    line.skipped_at,
                                                )}
                                            </div>
                                        )}
                                    </td>
                                    <td className="px-3 py-2">
                                        <div className="flex justify-end">
                                            <PgButton
                                                className="h-7 px-2 text-xs text-er"
                                                disabled={busy !== null}
                                                onClick={() => setRemove(line)}
                                            >
                                                <Trash2 className="size-3.5" />
                                                Delete
                                            </PgButton>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>

            <ConfirmDialog
                open={skip !== null}
                onOpenChange={(next) => !next && setSkip(null)}
                title="Skip this line?"
                description={
                    skip
                        ? `${formatPaise(skip.amount)} ${skip.direction}, UTR ${skip.utr}. It will not be added, and the extension will not bring it back. Use this for personal entries.`
                        : undefined
                }
                confirmLabel="Skip"
                tone="warning"
                processing={busy !== null}
                onConfirm={() =>
                    skip && send(skip.id, statementExtension.skip(skip.id))
                }
            />

            <ConfirmDialog
                open={remove !== null}
                onOpenChange={(next) => !next && setRemove(null)}
                title="Delete this skipped line?"
                description={
                    remove
                        ? `${formatPaise(remove.amount)} ${remove.direction}, UTR ${remove.utr}. It is removed for good. If it is still on the bank page, the extension may read it again.`
                        : undefined
                }
                confirmLabel="Delete"
                tone="danger"
                processing={busy !== null}
                onConfirm={() =>
                    remove &&
                    send(remove.id, statementExtension.destroy(remove.id))
                }
            />
        </Panel>
    );
}

function Amounts({
    line,
}: {
    line: { direction: 'credit' | 'debit'; amount: number };
}) {
    return (
        <>
            <td className="px-3 py-2 text-right whitespace-nowrap text-ok">
                {line.direction === 'credit' ? formatPaise(line.amount) : ''}
            </td>
            <td className="px-3 py-2 text-right whitespace-nowrap text-er">
                {line.direction === 'debit' ? formatPaise(line.amount) : ''}
            </td>
        </>
    );
}
