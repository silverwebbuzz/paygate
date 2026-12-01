import { Head } from '@inertiajs/react';
import { Download, ExternalLink } from 'lucide-react';
import { Panel } from '@/components/pg/data-table';
import { PageHeader } from '@/components/pg/page-header';
import admin from '@/routes/admin';

/**
 * Guide › Deposit Cases (Super admin and Admin roles only): the flow charts of every deposit
 * matching case, with a PDF that downloads in one click (no print window).
 */
export default function DepositCases() {
    return (
        <>
            <Head title="Deposit Cases" />
            <PageHeader
                title="Deposit Cases"
                description="When is a deposit approved automatically? Each case has a title and a flow chart."
                actions={
                    <>
                        <a
                            href={admin.depositCases.preview().url}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium whitespace-nowrap hover:bg-sf2"
                        >
                            <ExternalLink className="size-3.5" /> Full screen
                        </a>
                        <a
                            href={admin.depositCases.download().url}
                            className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-transparent bg-brand px-3 text-[13px] font-medium whitespace-nowrap text-white hover:brightness-110"
                        >
                            <Download className="size-3.5" /> Download PDF
                        </a>
                    </>
                }
            />
            <Panel className="overflow-hidden">
                <iframe
                    src={admin.depositCases.preview().url}
                    title="Deposit cases"
                    className="block h-[78vh] w-full bg-white"
                />
            </Panel>
        </>
    );
}
