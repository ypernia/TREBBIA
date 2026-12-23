<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class AssistedInvitationController extends Controller
{
    public function show(Request $request, string $key)
    {
        $user = User::where('assisted_invite_key', $key)->firstOrFail();

        return response()->view('auth.assisted-invitation', [
            'user' => $user,
            'acceptUrl' => $request->fullUrl(),
            'trialDays' => (int) config('trebbia.trial.days', 14),
        ], 200, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function accept(Request $request, string $key)
    {
        $data = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
            'accept_trial' => ['accepted'],
        ], ['accept_trial.accepted' => 'Confirma que deseas iniciar la prueba gratuita.']);

        $user = DB::transaction(function () use ($key, $data): User {
            $user = User::where('assisted_invite_key', $key)->lockForUpdate()->firstOrFail();
            $user->forceFill([
                'password' => $data['password'],
                'assisted_invite_key' => null,
                'email_verified_at' => now(),
                'remember_token' => null,
            ])->save();

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('business.create');
    }
}
