<?php

namespace Pterodactyl\Tests\Integration\Roles;

use Pterodactyl\Roles\Role;
use Pterodactyl\Models\User;
use Pterodactyl\Roles\Permissions;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

class RolesTest extends IntegrationTestCase
{
    // The stock tests share one database without transactions: put the default roles back first.
    public function setUp(): void
    {
        parent::setUp();

        foreach (Permissions::DEFAULT_ROLES as $i => [$name, $permissions]) {
            Role::query()->where('rank', $i + 1)->update(['name' => $name, 'permissions' => json_encode($permissions)]);
        }
    }

    private function role(string $name): Role
    {
        return Role::query()->where('name', $name)->firstOrFail();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['staff_role_id' => $this->role($role)->id])->save();

        return $user->fresh();
    }

    private function grant(string $role, array $permissions): void
    {
        $this->role($role)->update(['permissions' => $permissions]);
    }

    private function root(): User
    {
        return User::factory()->create(['root_admin' => true]);
    }

    public function testEveryAdminRouteHasAKnownPermissionOrIsRootOnly(): void
    {
        $rootOnly = [];
        foreach (Route::getRoutes() as $route) {
            if (!str_starts_with($route->uri(), 'admin')) {
                continue;
            }
            $permission = Permissions::forAction($route->getActionName());
            if ($permission === null) {
                $rootOnly[] = class_basename(explode('@', $route->getActionName())[0]);
                continue;
            }
            foreach ((array) $permission as $key) {
                $this->assertContains($key, Permissions::all(), "{$route->uri()} maps to unknown permission $key");
            }
        }

        // A stock admin page that is new in a later panel version shows up here until it is mapped.
        $this->assertEqualsCanonicalizing(['ApiController', 'RolesController'], array_values(array_unique($rootOnly)));
    }

    public function testDefaultRolesOnlyUseKnownPermissions(): void
    {
        foreach (Permissions::DEFAULT_ROLES as [$name, $permissions]) {
            $this->assertSame([], array_diff($permissions, Permissions::all()), $name);
        }
        $this->assertSame(['Helper', 'Support', 'Moderator', 'Developer', 'Manager'], Role::query()->orderBy('rank')->pluck('name')->all());
    }

    public function testNonStaffCannotOpenTheAdminArea(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
    }

    public function testRolePermissionsDecideEachAdminRoute(): void
    {
        $this->grant('Helper', ['users.view']);
        $helper = $this->staff('Helper');

        $this->actingAs($helper)->get('/admin/users')->assertOk()->assertDontSee('Application API');
        $this->actingAs($helper)->get('/admin/users/new')->assertForbidden();
        $this->actingAs($helper)->get('/admin/settings')->assertForbidden();
        $this->actingAs($helper)->get('/admin/api')->assertForbidden();
        $this->actingAs($helper)->get('/admin/roles')->assertForbidden();
        $this->actingAs($helper)->get('/admin')->assertRedirect('/admin/users');

        $this->grant('Helper', ['settings.view']);
        $this->actingAs($helper->fresh())->get('/admin/settings')->assertOk();
        $this->actingAs($helper->fresh())->get('/admin/users')->assertForbidden();
    }

    public function testStaffCanSubmitTheAdminFormsTheirRoleAllows(): void
    {
        $this->grant('Helper', ['locations.view', 'locations.create']);

        $this->actingAs($this->staff('Helper'))->post('/admin/locations', ['short' => $short = 'staff-' . uniqid(), 'long' => 'By staff'])
            ->assertRedirect();
        $this->assertDatabaseHas('locations', ['short' => $short]);
    }

    public function testRootAdminsReachEverything(): void
    {
        $root = $this->root();

        $this->actingAs($root)->get('/admin/api')->assertOk();
        $this->actingAs($root)->get('/admin/roles')->assertOk()->assertSee('Helper')->assertSee($root->email);
    }

    public function testViewPermissionOpensCustomerServersReadOnly(): void
    {
        [, $server] = $this->generateTestAccount();
        $this->grant('Helper', ['client.servers.view']);
        $helper = $this->staff('Helper');

        $this->actingAs($helper)->getJson("/api/client/servers/$server->uuid")->assertOk()
            ->assertJsonPath('meta.user_permissions', Permissions::CLIENT_READ);
        $this->actingAs($helper)->postJson("/api/client/servers/$server->uuid/power", ['signal' => 'start'])->assertForbidden();
        $this->actingAs($helper)->postJson("/api/client/servers/$server->uuid/command", ['command' => 'say hi'])->assertForbidden();
    }

    public function testControlPermissionGivesFullControl(): void
    {
        [, $server] = $this->generateTestAccount();
        $this->grant('Helper', ['client.servers.control']);

        $this->actingAs($this->staff('Helper'))->getJson("/api/client/servers/$server->uuid")->assertOk()
            ->assertJsonPath('meta.user_permissions', ['*']);
    }

    public function testStaffWithoutServerPermissionsDoNotSeeCustomerServers(): void
    {
        [, $server] = $this->generateTestAccount();
        $this->grant('Helper', ['servers.view']);

        $this->actingAs($this->staff('Helper'))->getJson("/api/client/servers/$server->uuid")->assertNotFound();
    }

    public function testStaffOnlyManageUsersRankedBelowThemAndNeverGrantRootAdmin(): void
    {
        $this->grant('Support', ['users.view', 'users.update', 'users.create']);
        $support = $this->staff('Support');
        $manager = $this->staff('Manager');
        $plain = User::factory()->create();
        $form = fn (User $u, array $extra = []) => array_merge(
            ['email' => $u->email, 'username' => $u->username, 'name_first' => 'Changed', 'name_last' => 'Name', 'language' => 'en'],
            $extra,
        );

        $this->actingAs($support)->patch("/admin/users/view/$plain->id", $form($plain, ['root_admin' => 1]));
        $this->assertSame('Changed', $plain->fresh()->name_first);
        $this->assertFalse($plain->fresh()->root_admin);

        $this->actingAs($support)->patch("/admin/users/view/$manager->id", $form($manager));
        $this->assertNotSame('Changed', $manager->fresh()->name_first);

        $root = $this->root();
        $this->actingAs($support)->patch("/admin/users/view/$root->id", $form($root));
        $this->assertNotSame('Changed', $root->fresh()->name_first);

        $this->actingAs($support)->post('/admin/users/new', [
            'email' => $email = uniqid() . '@example.com', 'username' => uniqid('staff'), 'name_first' => 'A', 'name_last' => 'B',
            'root_admin' => 1, 'language' => 'en',
        ]);
        $this->assertFalse((bool) User::query()->where('email', $email)->value('root_admin'));
    }

    public function testRootAdminsRenameRolesAndSetPermissions(): void
    {
        $role = $this->role('Helper');
        $member = $this->staff('Helper');

        $this->actingAs($this->root())->patch("/admin/roles/$role->id", ['name' => 'Trial Support', 'permissions' => ['users.view', 'nodes.view']])
            ->assertRedirect("/admin/roles/$role->id");

        $role->refresh();
        $this->assertSame('Trial Support', $role->name);
        $this->assertSame(['users.view', 'nodes.view'], $role->permissions);
        $this->assertSame($role->id, $member->fresh()->staff_role_id, 'renaming keeps the members');

        // Rejected: a name another role has, and a permission that does not exist.
        $this->actingAs($this->root())->patch("/admin/roles/$role->id", ['name' => 'Manager', 'permissions' => []]);
        $this->actingAs($this->root())->patch("/admin/roles/$role->id", ['name' => 'X', 'permissions' => ['made.up']]);
        $this->assertSame(['Trial Support', ['users.view', 'nodes.view']], [$role->fresh()->name, $role->fresh()->permissions]);
    }

    public function testStaffCannotEditRolesEvenWithEveryPermission(): void
    {
        $this->grant('Manager', Permissions::all());
        $role = $this->role('Helper');

        $this->actingAs($this->staff('Manager'))->patch("/admin/roles/$role->id", ['name' => 'Hacked'])->assertForbidden();
        $this->actingAs($this->staff('Manager'))->post('/admin/roles/assign', ['user' => 'x', 'role' => $role->id])->assertForbidden();
        $this->assertSame('Helper', $role->fresh()->name);
    }

    public function testRootAdminsGiveAndTakeRoles(): void
    {
        $user = User::factory()->create();
        $role = $this->role('Moderator');
        $root = $this->root();

        $this->actingAs($root)->post('/admin/roles/assign', ['user' => $user->email, 'role' => $role->id])->assertRedirect('/admin/roles');
        $this->assertSame($role->id, $user->fresh()->staff_role_id);

        $this->actingAs($root)->post('/admin/roles/assign', ['user' => $user->username, 'role' => ''])->assertRedirect('/admin/roles');
        $this->assertNull($user->fresh()->staff_role_id);

        $this->actingAs($root)->post('/admin/roles/assign', ['user' => $this->root()->email, 'role' => $role->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, User::query()->where('root_admin', true)->whereNotNull('staff_role_id')->count());
    }
}
