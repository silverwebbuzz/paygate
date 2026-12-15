<?php

namespace App\Domain\PaymentAccount\Enums;

/**
 * What an account is, chosen once when it is added and locked afterwards
 * (client request 2026-12-15, UX-81). "Both" accounts keep their Bank and
 * UPI on/off switches; "Only Bank" / "Only UPI" accounts never offer the
 * other method.
 */
enum AccountType: string
{
    case Bank = 'bank';
    case Upi = 'upi';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Bank => 'Only Bank',
            self::Upi => 'Only UPI',
            self::Both => 'Both Bank and UPI',
        };
    }

    public function hasBank(): bool
    {
        return $this !== self::Upi;
    }

    public function hasUpi(): bool
    {
        return $this !== self::Bank;
    }

    /** The type that fits a set of switches (seeders, tests, old data). */
    public static function fromSwitches(bool $bank, bool $upi): self
    {
        return match (true) {
            $bank && $upi => self::Both,
            $upi => self::Upi,
            default => self::Bank,
        };
    }
}
