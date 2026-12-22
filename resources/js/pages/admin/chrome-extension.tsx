import { Head } from '@inertiajs/react';
import { Download, Puzzle } from 'lucide-react';
import { Panel } from '@/components/pg/data-table';
import { PageHeader } from '@/components/pg/page-header';
import { formatDateTime } from '@/lib/dates';
import admin from '@/routes/admin';

type ExtensionInfo = {
    version: string | null;
    updated_at: string | null;
    size_kb: number;
} | null;

/**
 * Guide › Chrome Extension (Super admin and Admin roles only): download the
 * statement Chrome extension (UX-82) and give it to branches by hand. The
 * version comes from the zip itself, so a new zip shows its new version.
 */
export default function ChromeExtension({
    extension,
}: {
    extension: ExtensionInfo;
}) {
    return (
        <>
            <Head title="Chrome Extension" />
            <PageHeader
                title="Chrome Extension"
                description="A27Pay Statement Helper: reads the bank statement page and sends the lines to the branch's Manual Entry, to check one by one."
                actions={
                    extension && (
                        <a
                            href={admin.chromeExtension.download().url}
                            className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-transparent bg-brand px-3 text-[13px] font-medium whitespace-nowrap text-white hover:brightness-110"
                        >
                            <Download className="size-3.5" /> Download
                            {extension.version ? ` v${extension.version}` : ''}
                        </a>
                    )
                }
            />

            <Panel className="mb-4 flex flex-wrap items-center gap-4 px-4 py-3.5">
                <span className="grid size-10 place-items-center rounded-lg bg-acs text-ac">
                    <Puzzle className="size-5" />
                </span>
                {extension ? (
                    <div className="flex flex-wrap gap-x-8 gap-y-1 text-[13px]">
                        <div>
                            <div className="text-xs text-tx3">Version</div>
                            <div className="font-semibold">
                                {extension.version ?? 'unknown'}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-tx3">Updated</div>
                            <div className="font-semibold">
                                {extension.updated_at
                                    ? formatDateTime(extension.updated_at)
                                    : '—'}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-tx3">File</div>
                            <div className="font-semibold">
                                {extension.size_kb} KB zip
                            </div>
                        </div>
                    </div>
                ) : (
                    <div className="text-[13px] text-tx2">
                        The extension file is not on the server yet.
                    </div>
                )}
            </Panel>

            <div className="grid gap-4 lg:grid-cols-2">
                <Steps
                    title="1. Install (once per computer)"
                    steps={[
                        'Download the zip above and send it to the branch.',
                        'The branch unzips it into a folder and keeps that folder (do not delete it).',
                        'In Chrome open chrome://extensions and switch on Developer mode (top right).',
                        'Click Load unpacked and choose the unzipped folder.',
                        'Pin the extension: puzzle icon in the Chrome toolbar › pin A27Pay Statement Helper.',
                    ]}
                />
                <Steps
                    title="2. Connect (once)"
                    steps={[
                        'In the branch panel: Payments › Deposit › Manual Entry › Extension token › Make token.',
                        'Copy the token (it is shown only once).',
                        'Click the extension icon, paste the token, click Connect.',
                    ]}
                />
                <Steps
                    title="3. Use (every day)"
                    steps={[
                        'Log in to net banking and open the account statement (the page must show the account number).',
                        'Click the extension icon, choose the account and Credits only, click Start reading this page.',
                        'New lines are sent by themselves. Go through every page of the statement (Next).',
                        'In the branch panel, Manual Entry › From extension: Approve & add each real deposit, Skip personal entries.',
                    ]}
                />
                <Steps
                    title="4. New version"
                    steps={[
                        'When a new version is shown here, download it again and send it to the branches.',
                        'The branch removes the old extension in chrome://extensions, then loads the new folder (step 1).',
                        'They paste the token again (or make a new one).',
                    ]}
                />
            </div>
        </>
    );
}

function Steps({ title, steps }: { title: string; steps: string[] }) {
    return (
        <Panel className="px-4 py-3.5">
            <div className="mb-2 text-[13.5px] font-semibold">{title}</div>
            <ol className="list-decimal space-y-1.5 pl-5 text-[13px] text-tx2">
                {steps.map((step) => (
                    <li key={step}>{step}</li>
                ))}
            </ol>
        </Panel>
    );
}
