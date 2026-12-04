import { Form, Head, Link, router, setLayoutProps } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { Check, Copy } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import {
    OTP_MAX_LENGTH,
    submitOtpForm,
    useTwoFactorAuth,
} from '@/hooks/use-two-factor-auth';
import { cn } from '@/lib/utils';
import { dashboard, logout } from '@/routes';
import { confirm, enable } from '@/routes/two-factor';

type Props = {
    /** Just confirmed: show the recovery codes, then go to the dashboard. */
    done: boolean;
    username: string | null;
    portal: 'admin' | 'branch' | 'partner';
};

const STEPS = ['Install app', 'Scan QR code', 'Enter code', 'Save codes'];

const TITLES: [string, string][] = [
    [
        'Secure your login',
        'One-time setup, about 2 minutes. You need your mobile phone. Your password stays the same.',
    ],
    ['Scan the QR code', 'Do this in the app on your phone.'],
    ['Enter the 6-digit code', 'Type the code the app shows for this login.'],
    [
        'Setup complete',
        'Last step: save these recovery codes. If you lose your phone, one code lets you log in. Each code works once.',
    ],
];

/**
 * 2FA setup one step at a time, shown after login to everyone who must set
 * it up (TwoFactorSetupController), instead of the Security settings page.
 */
export default function TwoFactorSetup({ done, username, portal }: Props) {
    const [current, setCurrent] = useState(0);
    const [starting, setStarting] = useState(false);
    const [failed, setFailed] = useState(false);
    const step = done ? 3 : current;
    const { qrCodeSvg, manualSetupKey, errors, fetchSetupData } =
        useTwoFactorAuth();

    setLayoutProps({ title: TITLES[step][0], description: TITLES[step][1] });

    // Makes the secret (kept if they come back later), then shows its QR code.
    const start = () =>
        router.post(
            enable().url,
            {},
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => {
                    setStarting(true);
                    setFailed(false);
                },
                onSuccess: () => {
                    setCurrent(1);
                    void fetchSetupData();
                },
                onError: () => setFailed(true),
                onFinish: () => setStarting(false),
            },
        );

    return (
        <>
            <Head title="Set up two-factor login" />

            <ol className="grid grid-cols-4 gap-2">
                {STEPS.map((label, index) => (
                    <li
                        key={label}
                        aria-current={index === step ? 'step' : undefined}
                        className={cn(
                            'border-t-[3px] pt-1.5 text-[11px] leading-tight',
                            index <= step
                                ? 'border-ac font-medium text-tx'
                                : 'border-ln text-tx3',
                        )}
                    >
                        {index + 1}. {label}
                    </li>
                ))}
            </ol>

            {step === 0 && (
                <div className="flex flex-col gap-5">
                    <Instructions
                        items={[
                            <>
                                On your phone, open <b>Play Store</b> (Android)
                                or <b>App Store</b> (iPhone).
                            </>,
                            <>
                                Search for <b>Google Authenticator</b> and
                                install it. It is free.
                            </>,
                            <>
                                When it is installed, click <b>Next</b>.
                            </>,
                        ]}
                    />
                    <p className="text-[13px] text-tx2">
                        Already have Google or Microsoft Authenticator? Just
                        click <b>Next</b>.
                    </p>
                    {failed && (
                        <p className="text-[13px] text-er">
                            Something went wrong. Please try again.
                        </p>
                    )}
                    <Button onClick={start} disabled={starting}>
                        {starting && <Spinner />}
                        Next
                    </Button>
                </div>
            )}

            {step === 1 && (
                <div className="flex flex-col gap-5">
                    <Instructions
                        items={[
                            <>
                                Open the app and tap <b>+</b> (or{' '}
                                <b>Add a code</b>).
                            </>,
                            <>
                                Tap <b>Scan a QR code</b> and point the camera
                                at this picture.
                            </>,
                            <>
                                The app now shows a <b>6-digit code</b>. Click{' '}
                                <b>Next</b>.
                            </>,
                        ]}
                    />
                    {errors.length > 0 ? (
                        <div className="flex flex-col gap-3 rounded-lg bg-erb p-3 text-[13px] text-er">
                            The QR code could not be loaded.
                            <Button
                                variant="outline"
                                onClick={() => window.location.reload()}
                            >
                                Reload the page
                            </Button>
                        </div>
                    ) : (
                        <>
                            {/* Always dark on white, so every phone can scan it. */}
                            <div className="mx-auto grid size-52 place-items-center rounded-lg border border-ln bg-white p-3 text-black [&_svg]:size-full">
                                {qrCodeSvg ? (
                                    <div
                                        className="size-full"
                                        dangerouslySetInnerHTML={{
                                            __html: qrCodeSvg,
                                        }}
                                    />
                                ) : (
                                    <Spinner />
                                )}
                            </div>
                            {manualSetupKey && (
                                <details className="text-[13px] text-tx2">
                                    <summary className="cursor-pointer">
                                        Can’t scan it?
                                    </summary>
                                    <p className="my-2">
                                        In the app choose{' '}
                                        <b>Enter a setup key</b>, type any
                                        account name, then this key:
                                    </p>
                                    <CopyBox text={manualSetupKey} />
                                </details>
                            )}
                        </>
                    )}
                    <div className="flex gap-3">
                        <Button
                            variant="outline"
                            className="flex-1"
                            onClick={() => setCurrent(0)}
                        >
                            Back
                        </Button>
                        <Button
                            className="flex-1"
                            disabled={!qrCodeSvg}
                            onClick={() => setCurrent(2)}
                        >
                            Next
                        </Button>
                    </div>
                </div>
            )}

            {step === 2 && <CodeStep onBack={() => setCurrent(1)} />}

            {step === 3 && <RecoveryCodes />}

            {!done && (
                <div className="flex flex-col gap-3 border-t border-ln pt-4 text-[12.5px] text-tx3">
                    <p>
                        From now on you need your password <b>and</b> the code
                        from the app at each login.{' '}
                        {portal === 'admin'
                            ? 'Need help? Ask another Admin.'
                            : 'Need help? Contact Admin.'}
                    </p>
                    <div className="flex items-center justify-between gap-3">
                        <span className="truncate">
                            Logged in as <b>{username}</b>
                        </span>
                        <Link
                            href={logout()}
                            as="button"
                            className="flex-none cursor-pointer font-medium text-ac"
                        >
                            Log out
                        </Link>
                    </div>
                </div>
            )}
        </>
    );
}

function Instructions({ items }: { items: React.ReactNode[] }) {
    return (
        <ol className="flex flex-col gap-3 text-[14px]">
            {items.map((item, index) => (
                <li key={index} className="flex gap-3">
                    <span className="grid size-6 flex-none place-items-center rounded-full bg-acs text-xs font-semibold text-act">
                        {index + 1}
                    </span>
                    <span className="pt-0.5">{item}</span>
                </li>
            ))}
        </ol>
    );
}

function CodeStep({ onBack }: { onBack: () => void }) {
    const [code, setCode] = useState('');
    const codeInput = useRef<HTMLInputElement>(null);

    return (
        <Form
            {...confirm.form()}
            options={{ preserveScroll: true }}
            onError={() => setCode('')}
            className="flex flex-col gap-5"
        >
            {({
                processing,
                errors,
            }: {
                processing: boolean;
                errors?: { confirmTwoFactorAuthentication?: { code?: string } };
            }) => (
                <>
                    <InputOTP
                        name="code"
                        aria-label="6-digit code"
                        value={code}
                        maxLength={OTP_MAX_LENGTH}
                        onChange={setCode}
                        ref={codeInput}
                        onComplete={() => submitOtpForm(codeInput)}
                        disabled={processing}
                        pattern={REGEXP_ONLY_DIGITS}
                        autoFocus
                    >
                        <InputOTPGroup>
                            {Array.from(
                                { length: OTP_MAX_LENGTH },
                                (_, index) => (
                                    <InputOTPSlot key={index} index={index} />
                                ),
                            )}
                        </InputOTPGroup>
                    </InputOTP>
                    <InputError
                        message={errors?.confirmTwoFactorAuthentication?.code}
                    />
                    <p className="text-[13px] text-tx2">
                        The code changes every 30 seconds. If it is not
                        accepted, type the new one and check that your phone’s
                        date and time are set to automatic.
                    </p>
                    <div className="flex gap-3">
                        <Button
                            type="button"
                            variant="outline"
                            className="flex-1"
                            disabled={processing}
                            onClick={onBack}
                        >
                            Back
                        </Button>
                        <Button
                            type="submit"
                            className="flex-1"
                            disabled={
                                processing || code.length < OTP_MAX_LENGTH
                            }
                        >
                            {processing && <Spinner />}
                            Finish
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

function RecoveryCodes() {
    const { recoveryCodesList, errors, fetchRecoveryCodes } =
        useTwoFactorAuth();
    const [saved, setSaved] = useState(false);
    const fetchRef = useRef(fetchRecoveryCodes);

    useEffect(() => {
        void fetchRef.current();
    }, []);

    return (
        <div className="flex flex-col gap-5">
            {errors.length > 0 ? (
                <p className="text-[13px] text-tx2">
                    The codes could not be loaded. You can see them later in
                    Profile &amp; settings › Security.
                </p>
            ) : recoveryCodesList.length === 0 ? (
                <Spinner />
            ) : (
                <>
                    <CopyBox text={recoveryCodesList.join('\n')} />
                    <p className="text-[13px] text-tx2">
                        Write them on paper or keep them in a safe place. Don’t
                        share them with anyone.
                    </p>
                    <label className="flex items-center gap-2 text-[14px]">
                        <input
                            type="checkbox"
                            className="size-4 accent-ac"
                            checked={saved}
                            onChange={(event) => setSaved(event.target.checked)}
                        />
                        I have saved these codes
                    </label>
                </>
            )}
            <Button
                disabled={!saved && errors.length === 0}
                onClick={() => router.visit(dashboard().url)}
            >
                Go to dashboard
            </Button>
        </div>
    );
}

function CopyBox({ text }: { text: string }) {
    const [copied, copy] = useClipboard();
    const Icon = copied === text ? Check : Copy;

    return (
        <div className="flex items-start gap-2 rounded-lg border border-ln bg-sf p-3">
            <pre className="min-w-0 flex-1 font-mono text-[13px] break-all whitespace-pre-wrap">
                {text}
            </pre>
            <button
                type="button"
                aria-label="Copy"
                title="Copy"
                onClick={() => void copy(text)}
                className="flex-none cursor-pointer text-tx2 hover:text-tx"
            >
                <Icon className="size-4" />
            </button>
        </div>
    );
}
