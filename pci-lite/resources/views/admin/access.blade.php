@extends('layouts.app')
@section('title', 'Access administration')
@section('content')
<div class="topbar"><div><h1 class="title">Access administration</h1><p class="subtle">Review assigned institutions' members and request access changes.</p></div><a class="button secondary" href="{{ route('mfa.stepup') }}">Security verification</a></div>
<section class="card flow-card">
    <h2>Choose an institution</h2>
    <div class="toolbar">
        @forelse($institutions as $choice)
            <a class="button {{ $institution && $institution->id === $choice->id ? '' : 'secondary' }}" href="{{ route('admin.access.index', $choice) }}" @if($institution && $institution->id === $choice->id) aria-current="page" @endif>{{ $choice->name }}</a>
        @empty
            <p class="muted">No assigned institutions. Create an institution or contact your operator.</p>
        @endforelse
    </div>
</section>
@if($institution)
<div class="admin-grid">
    <section class="card flow-card">
        <h2>Request a new member</h2>
        <p class="subtle">A trusted operator must verify identity, provision the account if needed, and approve membership. This form never searches the global account directory.</p>
        <form method="post" action="{{ route('admin.access.store', $institution) }}">
            @csrf
            <input type="hidden" name="action" value="grant">
            <div class="field"><label for="proposed-email">Member email</label><input id="proposed-email" name="email" type="email" maxlength="255" required autocomplete="off"></div>
            <button class="button" type="submit">Request membership</button>
        </form>
    </section>
    <section class="card flow-card">
        <h2>Access policy</h2>
        <p>Requests require recent MFA. Administrators cannot directly grant access, modify global roles, suspend accounts, issue MFA tokens or change another administrator's privileges.</p>
        <p class="subtle">Role requests for a user with more than one institution cannot be applied through this workflow. The trusted operator must review global impact separately.</p>
    </section>
</div>
<section class="card flow-card">
    <h2>Members — {{ $institution->name }}</h2>
    <form method="get" action="{{ route('admin.access.index', $institution) }}" class="filter-form">
        <div class="field"><label for="search-members">Search name or email</label><input id="search-members" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" placeholder="Search members"></div>
        <div class="field"><label for="filter-role">Role</label><select id="filter-role" name="role"><option value="">All roles</option>@foreach(['administrator','assessor','reviewer','viewer'] as $role)<option value="{{ $role }}" @selected(($filters['role'] ?? '') === $role)>{{ ucfirst($role) }}</option>@endforeach</select></div>
        <button class="button secondary" type="submit">Filter</button><a href="{{ route('admin.access.index', $institution) }}">Clear</a>
    </form>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Institution members">
    <table><thead><tr><th scope="col">Member</th><th scope="col">Role</th><th scope="col">Account security</th><th scope="col">Request change</th></tr></thead><tbody>
        @forelse($members as $member)
            <tr><td><strong>{{ $member->name }}</strong><div class="subtle">{{ $member->email }}</div></td>
                <td>{{ ucfirst($member->role) }}</td>
                <td>{{ $member->suspended_at ? 'Suspended' : 'Active' }}<div class="subtle">{{ $member->enrolled ? 'MFA enrolled' : 'MFA enrollment required' }}</div></td>
                <td>
                    @if($member->id !== auth()->id() && in_array($member->role, \App\Services\AccessAdministration::MEMBER_ROLES, true))
                        <form method="post" action="{{ route('admin.access.store', $institution) }}" class="inline-form">
                            @csrf<input type="hidden" name="action" value="role_change"><input type="hidden" name="target_user_id" value="{{ $member->id }}">
                            <label class="sr-only" for="role-{{ $member->id }}">Requested role for {{ $member->name }}</label>
                            <select id="role-{{ $member->id }}" name="requested_role" required>
                                @foreach(\App\Services\AccessAdministration::MEMBER_ROLES as $role)<option value="{{ $role }}" @selected($member->role === $role)>{{ ucfirst($role) }}</option>@endforeach
                            </select><button class="button secondary" type="submit">Request role</button>
                        </form>
                        <form method="post" action="{{ route('admin.access.store', $institution) }}" class="inline-form">
                            @csrf<input type="hidden" name="action" value="revoke"><input type="hidden" name="target_user_id" value="{{ $member->id }}">
                            <button class="button secondary" type="submit">Request removal</button>
                        </form>
                    @else
                        <span class="subtle">Operator only{{ $member->id === auth()->id() ? ' · You' : '' }}</span>
                    @endif
                </td>
            </tr>
        @empty<tr><td colspan="4">No matching institution members.</td></tr>@endforelse
    </tbody></table>
    </div>
    {{ $members->links() }}
</section>
<section class="card">
    <h2>Access request history</h2>
    <form method="get" action="{{ route('admin.access.index', $institution) }}" class="filter-form">
        <div class="field"><label for="request-status">Request status</label><select id="request-status" name="status"><option value="">All statuses</option>@foreach(['pending','applied','rejected'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach</select></div>
        <button type="submit" class="button secondary">Filter</button>
    </form>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Access requests">
    <table><thead><tr><th scope="col">Request</th><th scope="col">Target email</th><th scope="col">Action</th><th scope="col">Status</th><th scope="col">Submitted</th></tr></thead><tbody>
    @forelse($requests as $entry)
        <tr><td>#{{ $entry->id }}</td><td>{{ $entry->target_email }}</td><td>{{ ucfirst(str_replace('_', ' ', $entry->action)) }}{{ $entry->requested_role ? ' · '.$entry->requested_role : '' }}</td><td><span class="badge {{ $entry->status === 'applied' ? 'good' : ($entry->status === 'pending' ? 'warn' : '') }}">{{ ucfirst($entry->status) }}</span></td><td>{{ $entry->created_at }}</td></tr>
    @empty<tr><td colspan="5">No matching access requests.</td></tr>@endforelse
    </tbody></table></div>
    {{ $requests->links() }}
</section>
@else
    <p class="muted">Choose an institution to see its member directory and access requests.</p>
@endif
@endsection
