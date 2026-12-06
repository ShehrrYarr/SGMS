<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Staff sign in on their shop's own page (/{shop}/admin). The device
 * remembers which shop's page was used last, so an expired session or an
 * old /app link goes back to that page instead of a shared login.
 */
class StaffLogin
{
    public const COOKIE = 'sgms_staff_shop';

    /** Remember the shop on this device for a year. */
    public static function remember(Tenant $tenant): void
    {
        Cookie::queue(self::COOKIE, $tenant->slug, 60 * 24 * 365);
    }

    /** The shop this device last signed in to, if it still exists. */
    public static function rememberedShop(Request $request): ?Tenant
    {
        $slug = $request->cookie(self::COOKIE);

        return is_string($slug) && $slug !== '' ? Tenant::query()->where('slug', $slug)->first() : null;
    }

    /** Where a signed-out staff member is sent: their shop's page, or the product home page. */
    public static function url(Request $request): string
    {
        return self::rememberedShop($request)?->staffLoginUrl() ?? route('landing');
    }
}
