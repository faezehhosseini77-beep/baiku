<?php

namespace App\Enums;

/**
 * Who a user is. Registration always makes a Customer; Staff and Admin are only
 * ever set by a command or the admin panel (stage 6), never from a request.
 */
enum UserRole: string
{
    case Customer = 'customer';
    case Staff = 'staff';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'مشتری',
            self::Staff => 'کارمند',
            self::Admin => 'مدیر',
        };
    }

    /**
     * Staff and Admin may use the admin panel (stage 6).
     */
    public function isStaff(): bool
    {
        return $this !== self::Customer;
    }
}
