<?php

namespace Pterodactyl\Roles\Http;

use Illuminate\View\View;
use Pterodactyl\Roles\Role;
use Illuminate\Http\Request;
use Pterodactyl\Models\User;
use Illuminate\Validation\Rule;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Roles\Permissions;
use Illuminate\Http\RedirectResponse;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Http\Controllers\Controller;

/*
 * The Roles admin page. Root admins only: the route map gives staff no way in.
 */
class RolesController extends Controller
{
    public function __construct(private AlertsMessageBag $alert)
    {
    }

    public function index(): View
    {
        $roles = Role::query()->withCount('users')->orderByDesc('rank')->get();

        return view('admin.roles.index', [
            'roles' => $roles,
            'total' => count(Permissions::all()),
            'members' => User::query()->with('staffRole')
                ->where(fn ($q) => $q->where('root_admin', true)->orWhereNotNull('staff_role_id'))
                ->get()
                ->sortBy([fn (User $a, User $b) => [$b->root_admin, $b->staffRole?->rank] <=> [$a->root_admin, $a->staffRole?->rank], 'username'])
                ->values(),
        ]);
    }

    public function view(int $role): View
    {
        return view('admin.roles.view', [
            'role' => Role::query()->withCount('users')->findOrFail($role),
            'groups' => Permissions::GROUPS,
        ]);
    }

    public function update(Request $request, int $role): RedirectResponse
    {
        $role = Role::query()->findOrFail($role);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64', Rule::unique('staff_roles', 'name')->ignore($role->id)],
            'permissions' => 'array',
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        $new = array_values(array_unique($data['permissions'] ?? []));
        $added = array_values(array_diff($new, $role->permissions));
        $removed = array_values(array_diff($role->permissions, $new));
        $renamed = $data['name'] !== $role->name ? [$role->name, $data['name']] : null;

        if ($added || $removed || $renamed) {
            $role->update(['name' => $data['name'], 'permissions' => $new]);
            Activity::event('admin:roles.update')
                ->property(array_filter(['role' => $role->id, 'renamed' => $renamed, 'added' => $added, 'removed' => $removed]))
                ->log();
        }
        $this->alert->success("Saved $role->name.")->flash();

        return redirect()->route('admin.roles.view', $role->id);
    }

    public function assign(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user' => 'required|string|max:191',
            'role' => ['nullable', 'integer', Rule::exists('staff_roles', 'id')],
        ]);

        $user = User::query()->where('email', $data['user'])->orWhere('username', $data['user'])->first();
        if (!$user) {
            throw new DisplayException('There is no user with that email or username.');
        }
        if ($user->root_admin) {
            throw new DisplayException("$user->username is a root admin and already has every permission.");
        }

        $role = empty($data['role']) ? null : Role::query()->findOrFail($data['role']);
        $user->forceFill(['staff_role_id' => $role?->id])->save();

        Activity::event('admin:roles.assign')->subject($user)->property('role', $role?->name)->log();
        $this->alert->success($role ? "$user->username is now $role->name." : "$user->username no longer has a role.")->flash();

        return redirect()->route('admin.roles');
    }
}
