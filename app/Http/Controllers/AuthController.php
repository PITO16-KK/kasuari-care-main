<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            $this->recordAuthAudit($request, 'auth.failed', null, ['email' => $credentials['email']]);

            return back()->withErrors(['email' => 'Email atau kata sandi tidak sesuai.'])->onlyInput('email');
        }

        if (! $request->user()->is_active) {
            $blockedUser = $request->user();
            Auth::logout();
            $this->recordAuthAudit($request, 'auth.blocked_inactive', $blockedUser->id, ['email' => $blockedUser->email]);

            return back()->withErrors(['email' => 'Akun ini sedang dinonaktifkan.']);
        }

        $request->session()->regenerate();
        $this->recordAuthAudit($request, 'auth.login', $request->user()->id, ['email' => $request->user()->email]);

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        $this->recordAuthAudit($request, 'auth.logout', $user?->id, $user ? ['email' => $user->email] : []);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /** @param array<string, mixed> $details */
    private function recordAuthAudit(Request $request, string $event, ?int $actorId, array $details): void
    {
        DB::table('audit_logs')->insert([
            'actor_id' => $actorId,
            'event' => $event,
            'entity_type' => User::class,
            'entity_id' => $actorId,
            'after' => json_encode($details, JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);
    }
}
