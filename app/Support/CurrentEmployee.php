<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Support\Facades\Auth;

/**
 * The employee authenticated by the Sanctum token of the current request, or
 * null (console, queue, portal and public requests). This is the only source
 * of "who is acting": ownership fields sent by a client are never trusted.
 */
final class CurrentEmployee
{
    public static function get(): ?Employee
    {
        $user = Auth::guard('sanctum')->user();

        return $user instanceof Employee ? $user : null;
    }

    public static function id(): ?int
    {
        return self::get()?->id;
    }
}
