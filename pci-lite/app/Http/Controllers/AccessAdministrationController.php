<?php

namespace App\Http\Controllers;

use App\Models\Institution;
use App\Services\AccessAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AccessAdministrationController extends Controller
{
    public function index(Request $request, ?Institution $institution = null)
    {
        $institutions = Institution::visibleTo($request->user())->orderBy('name')->get(['id', 'name']);
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'role' => ['nullable', Rule::in(['administrator', ...AccessAdministration::MEMBER_ROLES])],
            'status' => ['nullable', Rule::in(['pending', 'applied', 'rejected'])]]);
        $members = $requests = null;
        if ($institution) {
            $institution = Institution::visibleTo($request->user())->whereKey($institution->id)->firstOrFail();
            // A read-only projection avoids relationship pagination expanding users.*.
            $members = DB::table('users')->join('institution_user', 'institution_user.user_id', '=', 'users.id')
                ->where('institution_user.institution_id', $institution->id)
                ->select(['users.id', 'users.name', 'users.email', 'users.role', 'users.suspended_at'])
                ->selectRaw('CASE WHEN users.mfa_secret IS NULL THEN 0 ELSE 1 END AS enrolled')
                ->when(!empty($filters['q']), function ($query) use ($filters) {
                    $term = '%'.$filters['q'].'%';
                    $query->where(fn ($q) => $q->where('users.name', 'like', $term)->orWhere('users.email', 'like', $term));
                })->when(!empty($filters['role']), fn ($q) => $q->where('users.role', $filters['role']))
                ->orderBy('users.name')->orderBy('users.id')->paginate(15, ['users.id', 'users.name', 'users.email', 'users.role', 'users.suspended_at'], 'members_page')->withQueryString();
            $requests = DB::table('access_change_requests')->where('institution_id', $institution->id)
                ->when(!empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
                ->select(['id', 'target_email', 'action', 'requested_role', 'status', 'created_at', 'decided_at'])
                ->orderByDesc('id')->paginate(15, ['*'], 'requests_page')->withQueryString();
        }
        return view('admin.access', compact('institutions', 'institution', 'members', 'requests', 'filters'));
    }

    public function store(Request $request, Institution $institution, AccessAdministration $access)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(AccessAdministration::ACTIONS)],
            'email' => ['required_if:action,grant', 'prohibited_unless:action,grant', 'nullable', 'string', 'email', 'max:255'],
            'target_user_id' => ['required_if:action,revoke,role_change', 'prohibited_if:action,grant', 'nullable', 'integer', 'min:1'],
            'requested_role' => ['required_if:action,role_change', 'prohibited_unless:action,role_change', 'nullable', Rule::in(AccessAdministration::MEMBER_ROLES)],
            ...array_fill_keys(['institution_id', 'requested_by', 'requester_auth_version', 'status', 'decided_at', 'pending_key', 'role', 'auth_version'], ['prohibited']),
        ]);
        $access->submit($request, $institution, $data);
        return redirect()->route('admin.access.index', $institution)->with('success', 'Access request recorded for independent operator review. No access has changed.');
    }
}
