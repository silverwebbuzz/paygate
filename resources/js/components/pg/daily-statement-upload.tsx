import { useForm } from '@inertiajs/react';
import { formatDate } from '@/lib/dates';
import dailyStatements from '@/routes/branch/daily-statements';
import { Field, TextArea, TextInput } from './field';
import { FormDialog } from './form-dialog';

/** Today in India, moved by `days`, as "2026-12-28". */
function indiaDate(days = 0): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Kolkata',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date(Date.now() + days * 86_400_000));
}

/**
 * Upload the bank's statement file of one account and date (UX-87). From
 * Daily Statements the date is fixed (`date`); from Bank & UPI Accounts it
 * is chosen here, and a date that already has a file asks to replace it.
 */
export function DailyStatementUpload({
    account,
    date,
    replace = false,
    onClose,
}: {
    account: { id: string; label: string };
    date?: string;
    replace?: boolean;
    onClose: () => void;
}) {
    const form = useForm<{
        payment_account_id: string;
        statement_date: string;
        file: File | null;
        note: string;
        replace: boolean;
    }>({
        payment_account_id: account.id,
        statement_date: date ?? indiaDate(-1),
        file: null,
        note: '',
        replace,
    });
    const { errors } = form;
    const askReplace = !replace && (errors.replace || form.data.replace);

    return (
        <FormDialog
            open
            onOpenChange={(next) => !next && onClose()}
            title={`${replace ? 'Replace' : 'Upload'} statement · ${account.label}`}
            description={
                date
                    ? `For ${formatDate(date)}.${replace ? ' The old file is kept under older files.' : ''}`
                    : 'Choose the date and the bank’s statement file of that date.'
            }
            submitLabel={form.processing ? 'Uploading…' : 'Upload'}
            processing={form.processing}
            onSubmit={() =>
                form.post(dailyStatements.store().url, {
                    forceFormData: true,
                    preserveScroll: true,
                    onSuccess: onClose,
                })
            }
        >
            {errors.payment_account_id && (
                <p className="text-xs text-er">{errors.payment_account_id}</p>
            )}
            {date ? (
                errors.statement_date && (
                    <p className="text-xs text-er">{errors.statement_date}</p>
                )
            ) : (
                <Field
                    label="Statement date"
                    required
                    error={errors.statement_date}
                >
                    <TextInput
                        type="date"
                        required
                        max={indiaDate()}
                        value={form.data.statement_date}
                        onChange={(event) => {
                            form.setData((data) => ({
                                ...data,
                                statement_date: event.target.value,
                                replace,
                            }));
                            form.clearErrors();
                        }}
                    />
                </Field>
            )}
            <Field
                label="Statement file"
                required
                hint="PDF, Excel or CSV, up to 10 MB."
                error={errors.file}
            >
                <input
                    type="file"
                    required
                    accept=".pdf,.csv,.xls,.xlsx"
                    onChange={(event) =>
                        form.setData('file', event.target.files?.[0] ?? null)
                    }
                    className="text-[13px] file:mr-3 file:h-8 file:rounded-[7px] file:border file:border-ln file:bg-sf file:px-3 file:text-[13px] file:font-medium"
                />
            </Field>
            <Field label="Note (optional)" error={errors.note}>
                <TextArea
                    maxLength={500}
                    value={form.data.note}
                    onChange={(event) =>
                        form.setData('note', event.target.value)
                    }
                />
            </Field>
            {askReplace && (
                <div className="flex flex-col gap-1.5 text-[13px]">
                    {errors.replace && (
                        <p className="text-xs text-er">{errors.replace}</p>
                    )}
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={form.data.replace}
                            onChange={(event) =>
                                form.setData('replace', event.target.checked)
                            }
                        />
                        Replace the old file
                    </label>
                </div>
            )}
        </FormDialog>
    );
}
