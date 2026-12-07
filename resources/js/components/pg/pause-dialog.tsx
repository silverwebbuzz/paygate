import * as DialogPrimitive from '@radix-ui/react-dialog';
import { useState } from 'react';
import { cn } from '@/lib/utils';

const MINUTES = [5, 10, 15, 30] as const;

/**
 * What Pause is for, in plain words (UX-73). Shown in the Pause window and
 * on the Bank & UPI accounts pages so branch staff are not confused.
 */
export const PAUSE_HELP =
    'Use Pause when an account gets too many payments at once and you need time to enter them. ' +
    'While paused, new customers are not sent to this account. ' +
    'The account stays active, so you can still add its money in Manual Entry. ' +
    'When the time ends, it starts taking customers again by itself.';

/**
 * Pause window: choose 5, 10, 15 or 30 minutes (10 is chosen first).
 */
export function PauseDialog({
    open,
    label,
    onOpenChange,
    onConfirm,
}: {
    open: boolean;
    label: string;
    onOpenChange: (open: boolean) => void;
    onConfirm: (minutes: number) => void;
}) {
    const [minutes, setMinutes] = useState<number>(10);

    return (
        <DialogPrimitive.Root open={open} onOpenChange={onOpenChange}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-[rgba(10,15,28,.45)]" />
                <DialogPrimitive.Content className="fixed top-1/2 left-1/2 z-50 flex w-[min(440px,calc(100vw-32px))] -translate-1/2 flex-col gap-4 rounded-xl border border-ln bg-sf p-5 text-left text-tx shadow-[0_18px_48px_rgba(15,23,42,.18)]">
                    <div>
                        <DialogPrimitive.Title className="text-base font-semibold">
                            Pause {label}?
                        </DialogPrimitive.Title>
                        <DialogPrimitive.Description className="mt-1 text-[13px] whitespace-normal text-tx2">
                            {PAUSE_HELP}
                        </DialogPrimitive.Description>
                    </div>
                    <div>
                        <div className="mb-1.5 text-[12.5px] font-medium text-tx2">
                            Pause for
                        </div>
                        <div className="flex gap-2">
                            {MINUTES.map((value) => (
                                <button
                                    key={value}
                                    type="button"
                                    aria-pressed={minutes === value}
                                    onClick={() => setMinutes(value)}
                                    className={cn(
                                        'h-9 flex-1 rounded-lg border text-[13px] font-medium',
                                        minutes === value
                                            ? 'border-wn bg-wnb text-wn'
                                            : 'border-ln bg-sf',
                                    )}
                                >
                                    {value} min
                                </button>
                            ))}
                        </div>
                    </div>
                    <div className="flex justify-end gap-2">
                        <DialogPrimitive.Close className="h-8 rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium">
                            Cancel
                        </DialogPrimitive.Close>
                        <button
                            type="button"
                            onClick={() => onConfirm(minutes)}
                            className="h-8 rounded-[7px] bg-hd px-3.5 text-[13px] font-medium text-white"
                        >
                            Pause {minutes} min
                        </button>
                    </div>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

/** "What is Pause?" note on the Bank & UPI accounts pages (UX-73). */
export function PauseHelp() {
    return (
        <div className="mb-3 rounded-lg border border-wn/30 bg-wnb px-3.5 py-2.5 text-[12.5px] text-tx2">
            <span className="font-semibold text-wn">What is Pause? </span>
            {PAUSE_HELP} You can choose 5, 10, 15 or 30 minutes, use{' '}
            <b>Add 10 min</b> for more time, or <b>Resume now</b> to end it
            early. For a longer break, turn the account off instead.
        </div>
    );
}
