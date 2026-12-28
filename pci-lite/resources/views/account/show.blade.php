@extends('layouts.app')
@section('title', 'My account')
@section('content')
<div class="topbar"><div><h1 class="title">My account</h1><p class="subtle">Manage your profile and account security.</p></div><a class="button secondary" href="{{ route('mfa.stepup') }}">Security verification</a></div>
<div class="admin-grid">
    <section class="card flow-card">
        <h2>Profile</h2>
        <form method="post" action="{{ route('account.update') }}">
            @csrf
            <div class="field"><label for="account-name">Display name</label><input id="account-name" name="name" value="{{ old('name', $account->name) }}" maxlength="255" required autocomplete="name"></div>
            <button class="button" type="submit">Save profile</button>
        </form>
        <dl class="account-details">
            <dt>Email</dt><dd>{{ $account->email }}</dd><dt>Role</dt><dd>{{ ucfirst($account->role) }}</dd>
            <dt>Multi-factor authentication</dt><dd><span class="badge good">Enrolled</span></dd>
        </dl>
    </section>
    <section class="card flow-card">
        <h2>Assigned institutions</h2>
        <ul class="membership-list">@forelse($memberships as $item)<li>{{ $item->name }}</li>@empty<li>No assigned institutions.</li>@endforelse</ul>
        <p class="subtle">Contact your authorized administrator or server operator for changes to email, role, membership or MFA recovery.</p>
    </section>
</div>
<section class="card form-card">
    <h2>Change password</h2>
    <p class="subtle">Recent security verification is required. Use at least 12 characters with letters and numbers, up to 72 bytes. Successful changes sign out all existing sessions.</p>
    <form method="post" action="{{ route('account.password') }}">
        @csrf
        <div class="field"><label for="current-password">Current password</label><input id="current-password" name="current_password" type="password" required maxlength="72" autocomplete="current-password"></div>
        <div class="field"><label for="new-password">New password</label><input id="new-password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></div>
        <div class="field"><label for="password-confirmation">Confirm new password</label><input id="password-confirmation" name="password_confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></div>
        <button class="button" type="submit">Change password and sign out</button>
    </form>
</section>
@endsection
