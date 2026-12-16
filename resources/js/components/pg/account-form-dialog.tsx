import { useForm } from '@inertiajs/react';
import type { ComponentProps, ReactNode } from 'react';
import { cn } from '@/lib/utils';
import { Field, TextInput } from './field';
import { FormDialog } from './form-dialog';
import { SearchSelect } from './multi-select';
import { SwitchField } from './switch-field';

/** Row shape from App\Http\Shared\Accounts\AccountPresenter. */
export type AccountRow = {
    id: string;
    label: string;
    /** Bank side: the bank account's holder name. */
    holder: string | null;
    branch?: { id: string; code: string; name: string };
    /** Chosen when the account is added, locked afterwards (UX-81). */
    account_type: AccountType;
    is_bank_enabled: boolean;
    bank_name: string | null;
    ifsc: string | null;
    account_number: string | null;
    is_upi_enabled: boolean;
    upi_id: string | null;
    /** UPI side: the name on the UPI ID. */
    upi_display_name: string | null;
    upi_code: string | null;
    is_qr_enabled: boolean;
    min_amount: number | null;
    max_amount: number | null;
    daily_amount_limit: number | null;
    daily_count_limit: number | null;
    max_open_sessions: number;
    used_today: { amount: number; count: number };
    verification: 'pending' | 'verified' | 'unverified';
    status: string;
    /** Set only while the account is paused (UX-73). */
    paused_until: string | null;
    /** Partner page only: when it was switched off (UX-76). */
    inactive_since?: string | null;
    rejected_reason: string | null;
    verified_at: string | null;
    created_at: string | null;
    can: {
        update: boolean;
        verify: boolean;
        set_verification: boolean;
        switch_to: string[];
        /** Pause / Add 10 min / Resume now (active accounts). */
        pause: boolean;
        /** Admin only; the account moves to the Deleted tab. */
        delete: boolean;
    };
};

export type AccountType = 'bank' | 'upi' | 'both';

export const ACCOUNT_TYPES: {
    value: AccountType;
    label: string;
    hint: string;
}[] = [
    {
        value: 'bank',
        label: 'Only Bank',
        hint: 'NEFT / IMPS / RTGS to a bank account.',
    },
    {
        value: 'upi',
        label: 'Only UPI',
        hint: 'A UPI ID, with a QR code for the exact amount.',
    },
    {
        value: 'both',
        label: 'Both Bank and UPI',
        hint: 'A bank account and a UPI ID.',
    },
];

/**
 * Each type box has its own colour border (client request 2026-12-16):
 * Only Bank blue, Only UPI green, Both purple. The chosen one is filled.
 */
const TYPE_COLOURS: Record<
    AccountType,
    { box: string; chosen: string; radio: string }
> = {
    bank: {
        box: 'border-in/60 hover:border-in',
        chosen: 'border-in bg-inb ring-1 ring-in',
        radio: 'accent-in',
    },
    upi: {
        box: 'border-ok/60 hover:border-ok',
        chosen: 'border-ok bg-okb ring-1 ring-ok',
        radio: 'accent-ok',
    },
    both: {
        box: 'border-pu/60 hover:border-pu',
        chosen: 'border-pu bg-pub ring-1 ring-pu',
        radio: 'accent-pu',
    },
};

export const accountTypeLabel = (type: AccountType) =>
    ACCOUNT_TYPES.find((option) => option.value === type)?.label ?? type;

const NO_LIMIT = '-1';

const rupees = (paise: number | null) =>
    paise === null ? NO_LIMIT : (paise / 100).toFixed(2).replace(/\.00$/, '');

/**
 * Add or edit a bank / UPI account. On edit the numbers are never shown;
 * leaving them empty keeps the current ones. Changing payment details sends
 * the account back to PayGate for verification.
 *
 * The type (Only Bank / Only UPI / Both) is chosen on add and locked
 * afterwards (UX-81). Only a "Both" account has the Bank and UPI switches,
 * and only on edit: a new account has every method of its type on.
 */
export function AccountFormDialog({
    account,
    branches,
    url,
    method,
    onClose,
}: {
    account?: AccountRow;
    branches?: { id: string; code: string; name: string }[];
    url: string;
    method: 'post' | 'put';
    onClose: () => void;
}) {
    const editing = account !== undefined;
    const form = useForm({
        branch_id: '',
        label: account?.label ?? '',
        account_type: (account?.account_type ?? '') as AccountType | '',
        account_holder_name: account?.holder ?? '',
        is_bank_enabled: account?.is_bank_enabled ?? true,
        bank_name: account?.bank_name ?? '',
        ifsc: account?.ifsc ?? '',
        account_number: '',
        is_upi_enabled: account?.is_upi_enabled ?? false,
        upi_id: '',
        upi_display_name: account?.upi_display_name ?? account?.holder ?? '',
        min_amount: account ? rupees(account.min_amount) : '1',
        max_amount: rupees(account?.max_amount ?? null),
        daily_amount_limit: rupees(account?.daily_amount_limit ?? null),
        daily_count_limit: account?.daily_count_limit?.toString() ?? NO_LIMIT,
        max_open_sessions: (account?.max_open_sessions ?? 5).toString(),
    });
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const type = data.account_type;
    const hasBank = type === 'bank' || type === 'both';
    const hasUpi = type === 'upi' || type === 'both';
    // Only an existing "Both" account can switch one method off.
    const switches = editing && type === 'both';
    const showBank = hasBank && (!switches || data.is_bank_enabled);
    const showUpi = hasUpi && (!switches || data.is_upi_enabled);

    const submit = () => {
        form.transform((values) => ({
            ...values,
            branch_id: branches ? values.branch_id : undefined,
            // Locked once added.
            account_type: editing ? undefined : values.account_type,
        }));
        form[method](url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
        });
    };

    const text = (
        key: keyof typeof data,
        label: string,
        props: ComponentProps<typeof TextInput> & { hint?: ReactNode } = {},
    ) => {
        const { hint, ...rest } = props;

        return (
            <Field
                label={label}
                hint={hint}
                error={errors[key]}
                required={!!rest.required}
            >
                <TextInput
                    value={data[key] as string}
                    invalid={!!errors[key]}
                    onChange={(event) => setData(key, event.target.value)}
                    {...rest}
                />
            </Field>
        );
    };

    const unlimited = <span className="text-er">Note: -1 is unlimited</span>;

    const money = (key: keyof typeof data, label: string) =>
        text(key, label, {
            inputMode: 'decimal',
            required: true,
            pattern: '-1|\\d{1,11}(\\.\\d{1,2})?',
            placeholder: NO_LIMIT,
            hint: unlimited,
        });

    return (
        <FormDialog
            open
            width={640}
            onOpenChange={(open) => !open && onClose()}
            title={editing ? `Edit ${account.label}` : 'Add bank / UPI account'}
            description={
                editing
                    ? 'Changing the bank holder name, bank, IFSC, account number, UPI ID or UPI name sends the account back for verification.'
                    : 'PayGate verifies every new account before customers are sent to it.'
            }
            submitLabel={editing ? 'Save' : 'Add account'}
            processing={form.processing}
            onSubmit={submit}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                {branches && (
                    <div className="sm:col-span-2">
                        <Field label="Branch" error={errors.branch_id}>
                            <SearchSelect
                                noun="branches"
                                ariaLabel="Branch"
                                items={branches}
                                value={data.branch_id}
                                invalid={!!errors.branch_id}
                                placeholder="Choose a branch…"
                                onChange={(id) => setData('branch_id', id)}
                            />
                        </Field>
                    </div>
                )}
                <div className="sm:col-span-2">
                    {text('label', 'Label', {
                        required: true,
                        autoFocus: true,
                        hint: 'Your own name for it, e.g. “SBI current 2”.',
                    })}
                </div>

                <div className="sm:col-span-2">
                    {editing ? (
                        <div className="text-sm">
                            <span className="text-tx2">Type: </span>
                            <span className="font-medium">
                                {accountTypeLabel(account.account_type)}
                            </span>
                            <span className="ml-1.5 text-xs text-tx3">
                                (cannot be changed)
                            </span>
                        </div>
                    ) : (
                        <div className="flex flex-col gap-1.5 text-[12.5px] font-medium text-tx2">
                            <span>
                                Type
                                <span
                                    aria-hidden="true"
                                    className="ml-0.5 text-er"
                                >
                                    *
                                </span>
                            </span>
                            <div
                                role="radiogroup"
                                aria-label="Type"
                                className="grid gap-2 sm:grid-cols-3"
                            >
                                {ACCOUNT_TYPES.map((option) => (
                                    <label
                                        key={option.value}
                                        className={cn(
                                            'flex cursor-pointer items-start gap-2 rounded-lg border-2 px-3 py-2',
                                            type === option.value
                                                ? TYPE_COLOURS[option.value]
                                                      .chosen
                                                : TYPE_COLOURS[option.value]
                                                      .box,
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="account_type"
                                            value={option.value}
                                            checked={type === option.value}
                                            required
                                            onChange={() =>
                                                setData(
                                                    'account_type',
                                                    option.value,
                                                )
                                            }
                                            className={cn(
                                                'mt-0.5',
                                                TYPE_COLOURS[option.value]
                                                    .radio,
                                            )}
                                        />
                                        <span>
                                            <span className="block text-sm font-medium">
                                                {option.label}
                                            </span>
                                            <span className="block text-[11px] text-tx3">
                                                {option.hint}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                            <span
                                className={cn(
                                    'text-xs font-normal',
                                    errors.account_type
                                        ? 'text-er'
                                        : 'text-tx3',
                                )}
                            >
                                {errors.account_type ??
                                    'Cannot be changed after the account is added.'}
                            </span>
                        </div>
                    )}
                </div>

                {switches && (
                    <div className="sm:col-span-2">
                        <SwitchField
                            label="Bank transfer"
                            hint="Customers can pay by NEFT / IMPS / RTGS to this account."
                            checked={data.is_bank_enabled}
                            onChange={(checked) =>
                                setData('is_bank_enabled', checked)
                            }
                        />
                    </div>
                )}
                {showBank && (
                    <>
                        <div className="sm:col-span-2">
                            {text(
                                'account_holder_name',
                                'Account holder name (bank)',
                                {
                                    required: true,
                                    hint: 'Exactly as on the bank account. Customers paying by bank transfer see this name.',
                                },
                            )}
                        </div>
                        {text('bank_name', 'Bank name', { required: true })}
                        {text('ifsc', 'IFSC', {
                            required: true,
                            maxLength: 11,
                            className: 'font-mono uppercase',
                            placeholder: 'HDFC0001203',
                        })}
                        <div className="sm:col-span-2">
                            {text('account_number', 'Account number', {
                                inputMode: 'numeric',
                                autoComplete: 'off',
                                className: 'font-mono',
                                required: !editing || !account.account_number,
                                placeholder:
                                    editing && account.account_number
                                        ? `${account.account_number} (leave empty to keep)`
                                        : '',
                                hint: 'Stored encrypted; only the last 4 digits are shown afterwards.',
                            })}
                        </div>
                    </>
                )}

                {switches && (
                    <div className="sm:col-span-2">
                        <SwitchField
                            label="UPI"
                            hint="Customers can pay to a UPI ID, including a QR code for the exact amount."
                            checked={data.is_upi_enabled}
                            onChange={(checked) =>
                                setData('is_upi_enabled', checked)
                            }
                        />
                    </div>
                )}
                {showUpi && (
                    <>
                        {text('upi_id', 'UPI ID', {
                            autoComplete: 'off',
                            className: 'font-mono',
                            required: !editing || !account.upi_id,
                            placeholder:
                                editing && account.upi_id
                                    ? `${account.upi_id} (leave empty to keep)`
                                    : 'name@bank',
                        })}
                        {text('upi_display_name', 'UPI name', {
                            required: true,
                            hint: 'The name the UPI ID is registered to; customers paying by UPI see it. It may differ from the bank holder name.',
                        })}
                    </>
                )}
                {errors.is_bank_enabled && (
                    <p className="text-xs text-er sm:col-span-2">
                        {errors.is_bank_enabled}
                    </p>
                )}

                <div className="border-t border-ln2 pt-3 text-xs font-semibold tracking-[.04em] text-tx3 uppercase sm:col-span-2">
                    Limits
                </div>
                {money('min_amount', 'Minimum per payment')}
                {money('max_amount', 'Maximum per payment')}
                {money('daily_amount_limit', 'Daily amount limit')}
                {text('daily_count_limit', 'Daily number of payments', {
                    inputMode: 'numeric',
                    required: true,
                    pattern: '-1|[1-9]\\d*',
                    placeholder: NO_LIMIT,
                    hint: unlimited,
                })}
                {text(
                    'max_open_sessions',
                    'Customers paying at the same time',
                    {
                        type: 'number',
                        min: 1,
                        max: 100,
                        required: true,
                        hint: 'Keeps parallel payments to this account easy to tell apart.',
                    },
                )}
            </div>
        </FormDialog>
    );
}
