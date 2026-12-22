<?php

namespace Tests\Feature\Platform;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Enums\UserType;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\Enums\Permission;
use App\Domain\Core\Rbac\Models\Role;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Partner\Models\Partner;
use App\Domain\Platform\SectionRollout;
use App\Domain\Platform\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_admin_opens_the_guide_even_with_every_section_closed()
    {
        // Rollout on with nothing opened: the Guide is not a rollout section.
        $admin = User::factory()->admin()->withTwoFactor()->create();
        app(Settings::class)->set(SectionRollout::SETTING, ['active' => true, 'open' => ['admin' => [], 'branch' => [], 'partner' => []]], $admin);

        foreach ([SystemRoles::ADMIN_FULL, SystemRoles::ADMIN_OPS, SystemRoles::ADMIN_FINANCE, SystemRoles::ADMIN_VIEWER] as $role) {
            $this->actingAs(User::factory()->admin($role)->withTwoFactor()->create())
                ->get(route('admin.guide'))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component('admin/guide'));
        }
    }

    public function test_every_branch_user_opens_the_branch_guide_even_with_every_section_closed()
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        app(Settings::class)->set(SectionRollout::SETTING, ['active' => true, 'open' => ['admin' => [], 'branch' => [], 'partner' => []]], $admin);
        $branch = Branch::factory()->create();

        foreach ([SystemRoles::BRANCH_OWNER, SystemRoles::BRANCH_OPERATOR] as $role) {
            $this->actingAs(User::factory()->branch($role, $branch)->withTwoFactor()->create())
                ->get(route('branch.guide'))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component('branch/guide'));
        }

        // Partners and admins don't get the branch portal.
        $partner = User::factory()->partner(SystemRoles::PARTNER_OWNER, Partner::factory()->create())->withTwoFactor()->create();
        $this->assertNotSame(200, $this->actingAs($partner)->get(route('branch.guide'))->status());
    }

    public function test_every_branch_guide_picture_exists()
    {
        preg_match_all('/shot\(\s*\'([a-z0-9-]+)\'/', (string) file_get_contents(resource_path('js/lib/branch-guide-content.ts')), $matches);

        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $file) {
            $this->assertFileExists(public_path("guide/branch/{$file}.jpg"));
        }
    }

    public function test_main_admins_open_the_deposit_cases_and_download_the_pdf()
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        app(Settings::class)->set(SectionRollout::SETTING, ['active' => true, 'open' => ['admin' => [], 'branch' => [], 'partner' => []]], $admin);

        foreach ([SystemRoles::ADMIN_SUPER, SystemRoles::ADMIN_FULL] as $role) {
            $user = User::factory()->admin($role)->withTwoFactor()->create();
            $this->actingAs($user)->get(route('admin.deposit-cases.show'))->assertOk()
                ->assertInertia(fn ($page) => $page->component('admin/deposit-cases')->where('mainAdmin', true));

            $html = (string) $this->actingAs($user)->get(route('admin.deposit-cases.preview'))->assertOk()
                ->assertHeader('Content-Security-Policy')->getContent();
            foreach (range(1, 20) as $case) {
                $this->assertStringContainsString("id=\"case-{$case}\"", $html);
            }
            foreach (['why', 'fraud', 'risk-1', 'risk-2', 'risk-3', 'risk-4', 'risk-5', 'protect', 'who-paid', 'answers'] as $part) {
                $this->assertStringContainsString("id=\"{$part}\"", $html);
            }
            // Nothing is loaded from another site.
            $this->assertDoesNotMatchRegularExpression('#(src|href)="?https?://|url\(https?:|<script#i', $html);

            $this->actingAs($user)->get(route('admin.deposit-cases.download'))->assertOk()
                ->assertDownload('Deposit-Cases.pdf')->assertHeader('Content-Type', 'application/pdf');
        }

        $this->assertStringStartsWith('%PDF-', (string) file_get_contents(resource_path('documents/deposit-cases.pdf')));
    }

    public function test_nobody_else_gets_the_deposit_cases()
    {
        $routes = ['admin.deposit-cases.show', 'admin.deposit-cases.preview', 'admin.deposit-cases.download'];

        foreach ($routes as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }

        // Other admin roles: refused, even a custom role with every permission.
        $custom = Role::create(['user_type' => UserType::Admin, 'name' => 'Everything', 'is_system' => false, 'status' => 'active']);
        $custom->syncPermissions(Permission::forType(UserType::Admin));
        $others = [User::factory()->admin()->withTwoFactor()->create(['role_id' => $custom->id])];
        foreach ([SystemRoles::ADMIN_OPS, SystemRoles::ADMIN_FINANCE, SystemRoles::ADMIN_VIEWER] as $role) {
            $others[] = User::factory()->admin($role)->withTwoFactor()->create();
        }

        foreach ($others as $user) {
            foreach ($routes as $route) {
                $this->actingAs($user)->get(route($route))->assertForbidden();
            }

            // They still have the Guide, but not this menu item.
            $this->actingAs($user)->get(route('admin.guide'))->assertOk()
                ->assertInertia(fn ($page) => $page->where('mainAdmin', false));
        }

        $branch = User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create();
        $partner = User::factory()->partner(SystemRoles::PARTNER_OWNER, Partner::factory()->create())->withTwoFactor()->create();

        foreach ([$branch, $partner] as $user) {
            foreach ($routes as $route) {
                $this->assertNotSame(200, $this->actingAs($user)->get(route($route))->status());
            }
        }
    }

    public function test_main_admins_download_the_chrome_extension_with_its_version()
    {
        $manifest = json_decode((string) file_get_contents('zip://'.resource_path('extension/a27pay-statement-helper.zip').'#manifest.json'), true);
        $version = $manifest['version'];

        foreach ([SystemRoles::ADMIN_SUPER, SystemRoles::ADMIN_FULL] as $role) {
            $user = User::factory()->admin($role)->withTwoFactor()->create();

            $this->actingAs($user)->get(route('admin.chrome-extension.show'))->assertOk()
                ->assertInertia(fn ($page) => $page->component('admin/chrome-extension')->where('extension.version', $version));

            $this->actingAs($user)->get(route('admin.chrome-extension.download'))->assertOk()
                ->assertDownload("a27pay-statement-helper-v{$version}.zip");
        }

        $others = [User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create()];
        foreach ([SystemRoles::ADMIN_OPS, SystemRoles::ADMIN_FINANCE, SystemRoles::ADMIN_VIEWER] as $role) {
            $others[] = User::factory()->admin($role)->withTwoFactor()->create();
        }

        foreach ($others as $user) {
            foreach (['admin.chrome-extension.show', 'admin.chrome-extension.download'] as $route) {
                $this->assertContains($this->actingAs($user)->get(route($route))->status(), [403, 404], $route);
            }
        }
    }

    public function test_branches_and_partners_have_no_admin_guide()
    {
        $branch = User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create();
        $partner = User::factory()->partner(SystemRoles::PARTNER_OWNER, Partner::factory()->create())->withTwoFactor()->create();

        foreach ([$branch, $partner] as $user) {
            $this->assertNotSame(200, $this->actingAs($user)->get(route('admin.guide'))->status());
        }
    }
}
