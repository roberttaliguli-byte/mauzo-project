<?php

namespace App\Http\Controllers;

use App\Models\Advertisement;
use Illuminate\Http\Request;

class AdvertisementController extends Controller
{
    /** Habari / Matangazo — all live adverts posted by admin. */
    public function index()
    {
        $advertisements = Advertisement::active()
            ->orderByDesc('sort_order')
            ->latest()
            ->paginate(12);

        return view('advertisements.index', compact('advertisements'));
    }

    /**
     * Record one popup impression for the current user (max 2 per user per
     * advert across logins) and suppress it for the rest of this session.
     */
    public function seen(Request $request, $id)
    {
        $id = (int) $id;
        $request->session()->put('advertisement_seen_' . $id, true);

        try {
            if (\Illuminate\Support\Facades\Auth::check()) {
                \App\Models\AdvertisementImpression::record('user', (int) \Illuminate\Support\Facades\Auth::id(), $id);
            } elseif (\Illuminate\Support\Facades\Auth::guard('mfanyakazi')->check()) {
                \App\Models\AdvertisementImpression::record('mfanyakazi', (int) \Illuminate\Support\Facades\Auth::guard('mfanyakazi')->id(), $id);
            }
        } catch (\Throwable $e) {
            // Impression counting is best-effort; session suppression still applied.
        }

        return response()->json(['success' => true]);
    }
}
