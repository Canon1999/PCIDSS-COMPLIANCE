<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SecurityAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function show(Request $request)
    {
        return view('account.show', ['account' => $request->user(),
            'memberships' => $request->user()->institutions()->orderBy('name')->get(['institutions.id', 'institutions.name'])]);
    }

    private function lockedActor(Request $request): User
    {
        $actor = $request->user();
        $fresh = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        abort_unless($fresh->suspended_at === null && $fresh->mfa_secret !== null
            && $fresh->auth_version === $actor->auth_version, 403);
        return $fresh;
    }

    public function update(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255'],
            ...array_fill_keys(['id', 'email', 'role', 'password', 'auth_version', 'suspended_at', 'mfa_secret'], ['prohibited'])]);
        DB::transaction(function () use ($request, $data) {
            $actor = $this->lockedActor($request);
            $actor->name = $data['name'];
            $actor->save();
            app(SecurityAuditLog::class)->web($request, 'account.profile_updated', resourceType: 'user', resourceId: $actor->id, httpStatus: 302);
        });
        return redirect()->route('account.show')->with('success', 'Display name updated.');
    }

    public function password(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'password' => ['required', 'string', 'confirmed', 'max:72', Password::min(12)->letters()->numbers()],
            ...array_fill_keys(['id', 'email', 'role', 'auth_version', 'suspended_at', 'mfa_secret'], ['prohibited']),
        ]);
        if (strlen($data['password']) > 72 || strlen($data['current_password']) > 72) {
            throw ValidationException::withMessages(['password' => 'Password must fit within 72 bytes.']);
        }
        DB::transaction(function () use ($request, $data) {
            $actor = $this->lockedActor($request);
            if (!Hash::check($data['current_password'], $actor->password) || Hash::check($data['password'], $actor->password)) {
                throw ValidationException::withMessages(['current_password' => 'Current password is incorrect or the new password is unchanged.']);
            }
            $actor->password = $data['password']; // existing hashed cast
            $actor->auth_version++;
            $actor->remember_token = null;
            $actor->save();
            app(SecurityAuditLog::class)->web($request, 'account.password_changed', resourceType: 'user', resourceId: $actor->id, httpStatus: 302);
        });
        $request->attributes->set('pci_lite_password_change_audited', true);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login')->with('success', 'Password changed. Sign in again with MFA.');
    }
}
