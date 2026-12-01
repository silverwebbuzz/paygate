<?php

namespace App\Domain\Core\Identity\Enums;

/**
 * Which portal a user belongs to. Every user is exactly one type.
 */
enum UserType: string
{
    case Admin = 'admin';
    case Partner = 'partner';
    case Branch = 'branch';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Partner => 'Partner',
            self::Branch => 'Branch',
        };
    }

    /**
     * Route name of this portal's landing page.
     */
    public function homeRoute(): string
    {
        return $this->value.'.dashboard';
    }
}
