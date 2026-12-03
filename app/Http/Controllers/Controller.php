<?php

namespace App\Http\Controllers;

use App\Support\CurrentEmployee;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Name of the signed-in employee making a staff request, written to the
     * existing free-text audit columns (created_by, decided_by, converted_by...).
     * It comes from the Sanctum token only: the old X-Employee-Name header is
     * ignored, so a client cannot write someone else's name.
     */
    protected function actor(Request $request): ?string
    {
        $employee = CurrentEmployee::get();

        return $employee ? mb_substr($employee->name, 0, 100) : null;
    }
}
