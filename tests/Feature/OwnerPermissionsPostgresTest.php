<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\IsolatedWave2PostgresTestCase;

class OwnerPermissionsPostgresTest extends IsolatedWave2PostgresTestCase
{
    private function staff(string $login): User
    {
        return User::where('email', $login.'@wave1.invalid')->firstOrFail();
    }

    public function test_owner_inherits_super_admin_route_permissions_without_changing_other_roles(): void
    {
        $roles = [
            UserType::OWNER, UserType::SUPER_ADMIN, UserType::ADMIN, UserType::HR,
            ...UserType::SALES_ROLES, ...UserType::OPERATIONS_ROLES, ...UserType::ACCOUNTS_ROLES,
        ];
        $middleware = app(RoleMiddleware::class);
        $roleGroups = collect(Route::getRoutes()->getRoutes())
            ->flatMap(fn ($route) => $route->gatherMiddleware())
            ->filter(fn ($entry) => is_string($entry) && str_starts_with($entry, 'role:'))
            ->unique();

        $this->assertNotEmpty($roleGroups);
        foreach ($roleGroups as $entry) {
            $groups = explode(',', substr($entry, strlen('role:')));
            $allowed = array_merge(...array_map(static function ($group) {
                $constant = UserType::class.'::'.$group;
                return defined($constant) ? (array) constant($constant) : [$group];
            }, $groups));

            foreach ($roles as $role) {
                $actor = (new User())->setRelation('userType', new UserType(['user_type' => $role]));
                $request = Request::create('/admin/users', 'PUT');
                $request->setUserResolver(fn () => $actor);
                $expected = in_array($role, $allowed, true)
                    || ($role === UserType::OWNER && in_array(UserType::SUPER_ADMIN, $allowed, true));

                try {
                    $status = $middleware->handle($request, fn () => response()->noContent(), ...$groups)->getStatusCode();
                } catch (HttpException $exception) {
                    $status = $exception->getStatusCode();
                }

                $this->assertSame($expected ? 204 : 403, $status, $entry.' for '.$role);
            }
        }
    }

    public function test_owner_can_open_and_save_staff_forms(): void
    {
        $owner = $this->staff('owner');
        $role = $this->staff('sales-executive')->user_type_id;
        $this->actingAs($owner);

        $this->get(route('admin.users.index'))->assertOk()
            ->assertSee('Add Staff')
            ->assertSee('edit-staff-btn')
            ->assertSee(route('admin.user-types.create'))
            ->assertDontSee('The owner role is view-only.');
        $this->get(route('admin.users.create'))->assertOk()->assertSee('Add Staff');

        $payload = [
            'name' => 'Wave Five Staff',
            'email' => 'wave5-'.Str::lower(Str::random(10)).'@iana.org',
            'password' => 'QaOnly!Password5',
            'address' => '123 Example Street',
            'contact_number' => (string) random_int(7000000000, 7999999999),
            'user_type_id' => $role,
            'status' => 1,
        ];
        $this->post(route('admin.users.store'), $payload)
            ->assertSessionHas('success', 'Staff created successfully.')->assertRedirect(route('admin.users.index'));
        $staff = User::where('email', $payload['email'])->sole();

        $this->get(route('admin.users.edit', $staff))->assertOk()->assertSee('Edit Staff');
        $this->getJson(route('admin.users.getUserforEdit', ['user_id' => $staff->id]))
            ->assertOk()->assertJsonPath('id', $staff->id);
        unset($payload['password']);
        $payload['name'] = 'Updated Wave Five Staff';
        $this->put(route('admin.users.update', $staff), $payload)
            ->assertSessionHas('success', 'Staff updated successfully.')->assertRedirect(route('admin.users.index'));
        $this->assertSame($payload['name'], $staff->fresh()->name);
        $this->patchJson(route('admin.users.toggle-status', $staff))->assertOk()->assertJsonPath('success', true);
        $this->assertFalse((bool) $staff->fresh()->status);
        $this->assertSame(UserType::OWNER, $owner->fresh()->userType->user_type);
    }

    public function test_owner_can_manage_ordinary_roles_with_privileged_staff_boundaries_intact(): void
    {
        $owner = $this->staff('owner');
        $admin = $this->staff('super-admin');
        $this->actingAs($owner);

        $roleName = 'QA Staff '.Str::random(8);
        $this->get(route('admin.user-types.create'))->assertOk();
        $this->post(route('admin.user-types.store'), ['user_type' => $roleName, 'status' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.user-types.create'));
        $role = UserType::where('user_type', $roleName)->sole();
        $this->putJson(route('admin.user-types.update', $role), [
            'user_type' => $roleName, 'status' => 1, 'description' => 'Updated in isolated QA',
        ])->assertOk();
        $this->assertSame('Updated in isolated QA', $role->fresh()->description);

        $this->getJson(route('admin.users.edit', $admin))->assertForbidden();
        $this->patchJson(route('admin.users.toggle-status', $admin))->assertForbidden();
        $this->deleteJson(route('admin.users.destroy', $admin))->assertForbidden();
        $this->postJson(route('admin.user-types.store'), [
            'user_type' => UserType::SUPER_ADMIN, 'status' => 1,
        ])->assertForbidden();
        $this->getJson(route('admin.user-types.edit', $admin->user_type_id))->assertForbidden();
        $this->postJson(route('admin.user-types.toggle-status', $admin->user_type_id))->assertForbidden();

        foreach (['sales-executive', 'operations', 'accounts'] as $login) {
            $this->actingAs($this->staff($login))->getJson(route('admin.users.create'))->assertForbidden();
            $this->postJson(route('admin.user-types.store'), ['user_type' => $roleName, 'status' => 1])->assertForbidden();
        }
        $this->actingAs($this->staff('hr'))->get(route('admin.users.create'))->assertOk();
        $this->patchJson(route('admin.users.toggle-status', $owner))->assertForbidden();
        $this->getJson(route('admin.user-types.create'))->assertForbidden();
    }

    public function test_owner_keeps_dashboard_and_company_navigation(): void
    {
        $this->get(route('admin.users.create'))->assertRedirect(route('login'));
        $this->actingAs($this->staff('owner'))->get(route('admin.owner.dashboard'))
            ->assertOk()
            ->assertSee('Owner Dashboard')
            ->assertSee('Booking Profit')
            ->assertSee('Commision earned')
            ->assertSee(route('admin.report.profit-loss'))
            ->assertSee(route('admin.lead-chat.overview'))
            ->assertSee(route('admin.users.index'))
            ->assertSee(route('admin.account.invoices'))
            ->assertSee('data-navigation-role="Owner"', false);
    }
}
