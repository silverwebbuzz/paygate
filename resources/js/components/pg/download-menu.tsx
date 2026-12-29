import { Download, LoaderCircle } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

/**
 * Download button of a list: the whole list as filtered on the screen, as
 * Excel or CSV. `href` gives the file's address for a format. A long period
 * takes some seconds, so the button says "Preparing…" until the file is here.
 */
export function DownloadMenu({
    total,
    href,
}: {
    total: number;
    href: (format: 'xlsx' | 'csv') => string;
}) {
    const [preparing, setPreparing] = useState(false);

    const download = async (format: 'xlsx' | 'csv') => {
        setPreparing(true);

        try {
            const response = await fetch(href(format), {
                credentials: 'same-origin',
            });
            const name = /filename="?([^";]+)"?/.exec(
                response.headers.get('Content-Disposition') ?? '',
            )?.[1];

            // No file name: an error page, or the login page (signed out).
            if (!response.ok || !name) throw new Error(String(response.status));

            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = name;
            document.body.append(link);
            link.click();
            link.remove();
            // Safari still reads it just after the click.
            setTimeout(() => URL.revokeObjectURL(url), 60_000);
        } catch {
            toast.error(
                'The download did not work. Refresh the page and try again, or choose a shorter period.',
            );
        } finally {
            setPreparing(false);
        }
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                disabled={total === 0 || preparing}
                className="inline-flex h-8 items-center gap-1.5 rounded-[7px] border border-ln bg-sf px-3 text-[13px] font-medium whitespace-nowrap text-tx hover:bg-sf2 disabled:pointer-events-none disabled:opacity-50"
            >
                {preparing ? (
                    <>
                        <LoaderCircle className="size-3.5 animate-spin" />{' '}
                        Preparing…
                    </>
                ) : (
                    <>
                        <Download className="size-3.5" /> Download
                    </>
                )}
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-[200px]">
                <DropdownMenuLabel className="text-xs font-normal text-tx3">
                    {total === 1
                        ? '1 row, as filtered now'
                        : `All ${total} rows, as filtered now`}
                </DropdownMenuLabel>
                <DropdownMenuItem onSelect={() => void download('xlsx')}>
                    Excel (.xlsx)
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => void download('csv')}>
                    CSV (.csv)
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
