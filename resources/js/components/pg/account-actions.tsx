import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { AccountRow } from './account-form-dialog';
import { PgButton } from './button';
import { ConfirmDialog } from './confirm-dialog';
import { PauseDialog } from './pause-dialog';

export function AccountActions({
    account,
    statusUrl,
    pauseUrl,
    deleteUrl,
    onEdit,
    hideStatus = false,
}: {
    account: AccountRow;
    statusUrl: string;
    /** Pause / Add 10 min / Resume now (UX-73). */
    pauseUrl?: string;
    /** Admin only: soft-deletes the account. */
    deleteUrl?: string;
    onEdit: () => void;
    hideStatus?: boolean;
}) {
    const [confirm, setConfirm] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [pausing, setPausing] = useState(false);
    const paused = account.paused_until !== null;

    const pause = (action: 'pause' | 'extend' | 'resume', minutes?: number) =>
        pauseUrl &&
        router.put(
            pauseUrl,
            { action, minutes: minutes ?? null },
            { preserveScroll: true, onFinish: () => setPausing(false) },
        );

    const change = (status: string, reason?: string) =>
        router.put(
            statusUrl,
            { status, reason: reason ?? null },
            { preserveScroll: true, onFinish: () => setConfirm(false) },
        );

    return (
        <>
            {account.can.update && (
                <PgButton className="h-7 text-xs" onClick={onEdit}>
                    Edit
                </PgButton>
            )}
            {pauseUrl && account.can.pause && !paused && (
                <PgButton
                    className="h-7 border-wn/40 text-xs text-wn"
                    title="Stop new customers for a few minutes. Manual Entry still works."
                    onClick={() => setPausing(true)}
                >
                    Pause
                </PgButton>
            )}
            {pauseUrl && account.can.pause && paused && (
                <>
                    <PgButton
                        className="h-7 text-xs"
                        variant="primary"
                        onClick={() => pause('resume')}
                    >
                        Resume now
                    </PgButton>
                    <PgButton
                        className="h-7 text-xs"
                        onClick={() => pause('extend')}
                    >
                        Add 10 min
                    </PgButton>
                </>
            )}
            {pauseUrl && (
                <PauseDialog
                    open={pausing}
                    label={account.label}
                    onOpenChange={setPausing}
                    onConfirm={(minutes) => pause('pause', minutes)}
                />
            )}
            {!hideStatus && account.can.switch_to.includes('active') && (
                <PgButton
                    className="h-7 text-xs"
                    variant="primary"
                    onClick={() => change('active')}
                >
                    Activate
                </PgButton>
            )}
            {!hideStatus && account.can.switch_to.includes('inactive') && (
                <PgButton
                    className="h-7 text-xs"
                    onClick={() => setConfirm(true)}
                >
                    Turn off
                </PgButton>
            )}
            <ConfirmDialog
                open={confirm}
                onOpenChange={(open) => !open && setConfirm(false)}
                title={`Turn off ${account.label}?`}
                description="New customers are not sent to this account until it is activated again. Payments already on their way are unaffected."
                confirmLabel="Turn off"
                tone="warning"
                input={{
                    label: 'Reason (kept in the account log)',
                    required: true,
                }}
                onConfirm={(reason) => change('inactive', reason)}
            />
            {deleteUrl && account.can.delete && (
                <>
                    <PgButton
                        className="h-7 border-er/40 text-xs text-er"
                        onClick={() => setDeleting(true)}
                    >
                        Delete
                    </PgButton>
                    <ConfirmDialog
                        open={deleting}
                        onOpenChange={(open) => !open && setDeleting(false)}
                        title={`Delete ${account.label}?`}
                        description="The account stops receiving customers and leaves the Admin and branch lists. It stays under the Deleted tab, and its history is kept. Payments already on their way are unaffected."
                        confirmLabel="Delete account"
                        tone="danger"
                        input={{ label: 'Reason (kept in the account log)' }}
                        onConfirm={(reason) =>
                            router.delete(deleteUrl, {
                                data: { reason: reason || null },
                                preserveScroll: true,
                                onFinish: () => setDeleting(false),
                            })
                        }
                    />
                </>
            )}
        </>
    );
}
