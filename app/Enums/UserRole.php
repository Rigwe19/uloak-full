<?php

namespace App\Enums;

enum UserRole: string
{
    case Creator = 'creator';
    case Viewer = 'viewer';
    case BusinessAdmin = 'business_admin';

    public function label(): string
    {
        return match ($this) {
            self::Creator => 'Creator',
            self::Viewer => 'Viewer',
            self::BusinessAdmin => 'Business',
        };
    }

    /**
     * Landing route for this role after login or registration.
     */
    public function homePath(): string
    {
        return match ($this) {
            self::Viewer => '/watch',
            self::Creator, self::BusinessAdmin => '/dashboard',
        };
    }

    public function isViewer(): bool
    {
        return $this === self::Viewer;
    }
}
