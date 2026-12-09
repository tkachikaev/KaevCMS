<?php

namespace App\Http\Controllers\Payments;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/** Browser return is navigation only, never payment evidence. */
final class PallyReturnController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $reference = $request->input('InvId');
        if (is_string($reference) && Str::isUuid($reference) && $reference === strtolower($reference)
            && Route::has('modules.donations.orders.show')) {
            return redirect()->route('modules.donations.orders.show', ['orderUuid' => $reference], 303);
        }

        return redirect('/', 303);
    }
}
