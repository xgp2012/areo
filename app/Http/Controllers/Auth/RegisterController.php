<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class RegisterController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Register', [
            'plans' => Plan::query()->active()->ordered()->get(['id', 'name', 'price', 'traffic_gb', 'duration_days']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:32'],
            'email' => ['required', 'string', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'invite_code' => ['nullable', 'string', 'max:12'],
        ]);

        $referrer = null;
        if (! empty($data['invite_code'])) {
            // Codes are generated uppercase; looking them up verbatim meant a
            // user typing "aero2024" silently got no referrer.
            $referrer = User::query()->where('invite_code', strtoupper($data['invite_code']))->first();
        }

        $user = DB::transaction(function () use ($data, $referrer) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'referred_by' => $referrer?->id,
                'traffic_limit' => 0,
                'expired_at' => null,
            ]);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', '账户已创建，选择一个套餐即可开始使用。');
    }
}
