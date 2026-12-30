import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { PgButton } from '@/components/pg/button';
import { ConfirmDialog } from '@/components/pg/confirm-dialog';
import { DailyStatementUpload } from '@/components/pg/daily-statement-upload';
import { DataTable, Panel } from '@/components/pg/data-table';
import type { Column } from '@/components/pg/data-table';
import { EmptyState } from '@/components/pg/empty-state';
import { SelectInput, TextInput } from '@/components/pg/field';
import { FigureGrid, FigureTile } from '@/components/pg/kpi-card';
import type { FigureColor } from '@/components/pg/kpi-card';
import { PageHeader } from '@/components/pg/page-header';
import { StatusBadge } from '@/components/pg/status-badge';
import { useAutoRefresh } from '@/hooks/use-auto-refresh';
import { formatDate, formatDateTime } from '@/lib/dates';
import adminDaily from '@/routes/admin/daily-statements';
import branchDaily from '@/routes/branch/daily-statements';
import { show as fileUrl } from '@/routes/files';
import type { UserType } from '@/types';

type StatementFile = {
    id: string;
    file_id: string | null;
    name: string | null;
    is_pdf: boolean;
    size: number | null;
    status: 'uploaded' | 'checked' | 'wrong';
    note: string | null;
    uploaded_at: string;
    uploaded_by: string | null;
    checked_at: string | null;
    checked_by: string | null;
    wrong_reason: string | null;
};

type State = 'pending' | 'uploaded' | 'checked' | 'wrong' | 'off';

type Row = {
    id: string;
    label: string;
    bank: string | null;
    number: string | null;
    upi: string | null;
    branch: string;
    state: State;
    can_upload: boolean;
    current: StatementFile | null;
    older: StatementFile[];
};

type Filters = {
    branch: string | null;
    account: string | null;
    status: State | null;
};

type Props = {
    portal: UserType;
    date: string;
    today: string;
    rows: {
        data: Row[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    counts: Record<State | 'total', number>;
    filters: Filters;
    accounts: { id: string; label: string }[];
    branches: { id: string; name: string }[];
    can: { upload: boolean; check: boolean };
};

const TILES: [State | 'total', string, FigureColor][] = [
    ['total', 'Total banks', 'blue'],
    ['checked', 'Checked', 'green'],
    ['pending', 'Pending', 'orange'],
    ['wrong', 'Wrong', 'red'],
    ['uploaded', 'Uploaded, to check', 'blue'],
];

const fileSize = (bytes: number | null) =>
    bytes === null
        ? ''
        : bytes >= 1048576
          ? `${(bytes / 1048576).toFixed(1)} MB`
          : `${Math.max(1, Math.round(bytes / 1024))} KB`;

/**
 * Daily Statements (UX-87): every bank / UPI account of a date with the
 * statement file its branch uploaded, or Pending. Branch uploads, Admin
 * checks.
 */
export default function DailyStatements(props: Props) {
    const { portal, date, today, rows, counts, filters } = props;
    const { accounts, branches, can } = props;
    const isAdmin = portal === 'admin';
    const routes = isAdmin ? adminDaily : branchDaily;
    const [uploading, setUploading] = useState<Row | null>(null);
    const [checking, setChecking] = useState<{
        row: Row;
        file: StatementFile;
        status: 'checked' | 'wrong';
    } | null>(null);
    const [busy, setBusy] = useState(false);

    useAutoRefresh(['rows', 'counts'], {
        paused: uploading !== null || checking !== null,
    });

    const visit = (next: Partial<Filters & { date: string }>) =>
        router.get(
            routes.index({
                query: Object.fromEntries(
                    Object.entries({ date, ...filters, ...next }).filter(
                        ([, value]) => value,
                    ),
                ) as Record<string, string>,
            }).url,
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const columns: Column<Row>[] = [
        {
            key: 'account',
            header: 'Account',
            valign: 'top',
            cell: (row) => (
                <div className="text-xs">
                    <div className="text-[13px] font-medium">{row.label}</div>
                    <div className="text-tx3">
                        {[
                            row.number && `${row.bank ?? ''} ${row.number}`,
                            row.upi,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </div>
                </div>
            ),
        },
        ...(isAdmin
            ? [
                  {
                      key: 'branch',
                      header: 'Branch',
                      valign: 'top' as const,
                      cell: (row: Row) => row.branch,
                  },
              ]
            : []),
        {
            key: 'status',
            header: 'Status',
            valign: 'top',
            cell: (row) => (
                <div className="flex max-w-[260px] flex-col gap-1 text-xs">
                    <div>
                        {row.state === 'off' ? (
                            <StatusBadge
                                status="inactive"
                                label="Switched off"
                            />
                        ) : (
                            <StatusBadge status={row.state} />
                        )}
                    </div>
                    {row.current?.wrong_reason && (
                        <div className="break-words text-er">
                            {row.current.wrong_reason}
                        </div>
                    )}
                    {row.current?.checked_at && (
                        <div className="text-tx3">
                            {row.current.checked_by},{' '}
                            {formatDateTime(row.current.checked_at)}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'file',
            header: 'File',
            valign: 'top',
            cell: (row) => (
                <div className="flex max-w-[340px] flex-col gap-1 text-xs">
                    {row.current ? (
                        <FileLine file={row.current} />
                    ) : (
                        <span className="text-tx3">No file</span>
                    )}
                    {row.older.length > 0 && (
                        <details>
                            <summary className="cursor-pointer text-tx3">
                                {row.older.length} older{' '}
                                {row.older.length === 1 ? 'file' : 'files'}
                            </summary>
                            <div className="mt-1 flex flex-col gap-2 border-l-2 border-ln2 pl-2">
                                {row.older.map((file) => (
                                    <div key={file.id}>
                                        <FileLine file={file} />
                                        {file.wrong_reason && (
                                            <div className="break-words text-er">
                                                Wrong: {file.wrong_reason}
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </details>
                    )}
                </div>
            ),
        },
        {
            key: 'actions',
            header: '',
            align: 'right',
            valign: 'top',
            cell: (row) => {
                const file = row.current;

                return (
                    <div className="flex justify-end gap-1.5">
                        {can.upload &&
                            row.can_upload &&
                            row.state !== 'checked' && (
                                <PgButton
                                    className="h-7 text-xs"
                                    variant={
                                        row.state === 'pending' ||
                                        row.state === 'wrong'
                                            ? 'primary'
                                            : undefined
                                    }
                                    onClick={() => setUploading(row)}
                                >
                                    {file ? 'Replace' : 'Upload'}
                                </PgButton>
                            )}
                        {can.check && file && file.status !== 'checked' && (
                            <PgButton
                                className="h-7 text-xs"
                                variant="primary"
                                onClick={() =>
                                    setChecking({
                                        row,
                                        file,
                                        status: 'checked',
                                    })
                                }
                            >
                                Checked
                            </PgButton>
                        )}
                        {can.check && file && file.status !== 'wrong' && (
                            <PgButton
                                className="h-7 border-er/40 text-xs text-er"
                                onClick={() =>
                                    setChecking({ row, file, status: 'wrong' })
                                }
                            >
                                Wrong
                            </PgButton>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <>
            <Head title="Daily Statements" />
            <PageHeader
                title="Daily Statements"
                description={
                    isAdmin
                        ? 'The bank statement file of every account, uploaded by its branch each day. Open the file, then mark it Checked or Wrong.'
                        : 'Upload the bank’s statement file of every account, each day. Admin checks it. These files do not approve any deposit.'
                }
            />

            <FigureGrid>
                {TILES.map(([key, label, color]) => {
                    const state = key === 'total' ? null : key;

                    return (
                        <FigureTile
                            key={key}
                            label={label}
                            color={color}
                            count={counts[key]}
                            active={state !== null && filters.status === state}
                            onClick={() =>
                                visit({
                                    status:
                                        filters.status === state ? null : state,
                                })
                            }
                        />
                    );
                })}
            </FigureGrid>

            <Panel className="overflow-hidden">
                <div className="flex flex-wrap items-center gap-2 border-b border-ln2 px-3 py-2.5">
                    <TextInput
                        type="date"
                        aria-label="Statement date"
                        className="h-[30px] w-[150px] text-[12.5px]"
                        max={today}
                        value={date}
                        onChange={(event) =>
                            event.target.value &&
                            event.target.value <= today &&
                            visit({ date: event.target.value })
                        }
                    />
                    {isAdmin && (
                        <SelectInput
                            aria-label="Branch"
                            className="h-[30px] w-[190px] text-[12.5px]"
                            value={filters.branch ?? ''}
                            onChange={(event) =>
                                visit({
                                    branch: event.target.value || null,
                                    account: null,
                                })
                            }
                        >
                            <option value="">All branches</option>
                            {branches.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                </option>
                            ))}
                        </SelectInput>
                    )}
                    <SelectInput
                        aria-label="Account"
                        className="h-[30px] w-[240px] text-[12.5px]"
                        value={filters.account ?? ''}
                        onChange={(event) =>
                            visit({ account: event.target.value || null })
                        }
                    >
                        <option value="">All accounts</option>
                        {accounts.map((account) => (
                            <option key={account.id} value={account.id}>
                                {account.label}
                            </option>
                        ))}
                    </SelectInput>
                    <SelectInput
                        aria-label="Status"
                        className="h-[30px] w-[170px] text-[12.5px]"
                        value={filters.status ?? ''}
                        onChange={(event) =>
                            visit({
                                status: (event.target.value ||
                                    null) as State | null,
                            })
                        }
                    >
                        <option value="">All statuses</option>
                        <option value="pending">Pending</option>
                        <option value="uploaded">Uploaded, to check</option>
                        <option value="checked">Checked</option>
                        <option value="wrong">Wrong</option>
                        <option value="off">Switched off</option>
                    </SelectInput>
                    <div className="flex-1" />
                    <span className="text-xs text-tx3">
                        {formatDate(date)}
                        {counts.off > 0 &&
                            ` · ${counts.off} switched off, not counted`}
                    </span>
                </div>
                <DataTable
                    columns={columns}
                    rows={rows.data}
                    rowKey={(row) => row.id}
                    empty={
                        <EmptyState
                            title="No accounts here"
                            description="No bank or UPI account matches this date and these filters."
                        />
                    }
                />
                {(rows.prev_page_url || rows.next_page_url) && (
                    <div className="flex justify-end gap-2 px-3 py-2.5 text-xs">
                        {rows.prev_page_url && (
                            <Link
                                href={rows.prev_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                ‹ Previous
                            </Link>
                        )}
                        {rows.next_page_url && (
                            <Link
                                href={rows.next_page_url}
                                className="rounded-[7px] border border-ln px-2.5 py-1"
                            >
                                Next ›
                            </Link>
                        )}
                    </div>
                )}
            </Panel>

            {uploading && (
                <DailyStatementUpload
                    account={uploading}
                    date={date}
                    replace={uploading.current !== null}
                    onClose={() => setUploading(null)}
                />
            )}

            {checking && (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => !next && setChecking(null)}
                    title={
                        checking.status === 'wrong'
                            ? 'Mark this file wrong?'
                            : 'Mark this file checked?'
                    }
                    description={
                        <>
                            <b>{checking.file.name}</b> · {checking.row.branch}{' '}
                            · {checking.row.label} · {formatDate(date)}.{' '}
                            {checking.status === 'wrong'
                                ? 'The branch sees your reason and can upload the right file.'
                                : 'The branch can’t replace it after this, unless you mark it Wrong.'}
                        </>
                    }
                    confirmLabel={
                        checking.status === 'wrong'
                            ? 'Mark wrong'
                            : 'Mark checked'
                    }
                    tone={checking.status === 'wrong' ? 'danger' : 'primary'}
                    input={
                        checking.status === 'wrong'
                            ? {
                                  label: 'What is wrong?',
                                  placeholder: 'e.g. This is another date',
                                  required: true,
                              }
                            : undefined
                    }
                    processing={busy}
                    onConfirm={(reason) => {
                        setBusy(true);
                        router.put(
                            adminDaily.check(checking.file.id).url,
                            {
                                status: checking.status,
                                reason: reason || null,
                            },
                            {
                                preserveScroll: true,
                                onFinish: () => {
                                    setBusy(false);
                                    setChecking(null);
                                },
                            },
                        );
                    }}
                />
            )}
        </>
    );
}

function FileLine({ file }: { file: StatementFile }) {
    return (
        <div>
            <div className="font-medium break-all">
                {file.name}{' '}
                <span className="text-tx3">{fileSize(file.size)}</span>
            </div>
            {file.file_id && (
                <div className="flex gap-3">
                    {file.is_pdf && (
                        <a
                            href={fileUrl(file.file_id).url}
                            target="_blank"
                            rel="noreferrer"
                            className="font-medium text-ac hover:underline"
                        >
                            View
                        </a>
                    )}
                    <a
                        href={
                            fileUrl(file.file_id, { query: { download: 1 } })
                                .url
                        }
                        className="font-medium text-ac hover:underline"
                    >
                        Download
                    </a>
                </div>
            )}
            <div className="text-tx3">
                {file.uploaded_by}, {formatDateTime(file.uploaded_at)}
            </div>
            {file.note && <div className="break-words">Note: {file.note}</div>}
        </div>
    );
}
