<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * POST /logout, the button on the Persian 403 page (stage 9-2).
 *
 * The shop and the panel share one session, so a customer who opens /admin is refused
 * (403). Filament's own admin/logout sits behind the panel's Authenticate middleware and
 * refuses them too; this route logs anyone out and sends them to the panel login, where
 * they can sign in with an admin or staff account. The target is fixed: no "next" URL,
 * so it can never be turned into an open redirect.
 */
class SwitchToPanelController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to('/admin/login');
    }
}
