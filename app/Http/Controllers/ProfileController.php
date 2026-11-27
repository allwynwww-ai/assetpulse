<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function updateAlerts(Request $request): RedirectResponse
    {
        $prefs = ['email' => $request->boolean('email')];
        foreach (array_keys(\App\Models\User::ALERT_CATEGORIES) as $k) {
            $prefs[$k] = $request->boolean($k);
        }
        $request->user()->forceFill(['notification_preferences' => $prefs])->save();

        return Redirect::to(route('profile.edit').'#alerts')->with('status', 'alerts-updated');
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
}
