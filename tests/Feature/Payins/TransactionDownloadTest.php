<?php

namespace Tests\Feature\Payins;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\Transaction\Models\Transaction;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

/**
 * Download on All deposits / All withdrawals (client request 2026-12-29).
 */
class TransactionDownloadTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->buildNetwork();
        $this->activeAccount();
        $this->rate('partner', $this->partner->id, 'deposit', '6');
        $this->rate('branch', $this->branch->id, 'deposit', '4');
    }

    /**
     * @return list<array<string, string>> rows keyed by column title
     */
    private function csv(User $user, string $route, array $query = []): array
    {
        $response = $this->actingAs($user)->get(route($route, ['format' => 'csv', ...$query]))->assertOk();
        $file = $response->baseResponse->getFile()->getPathname();
        $lines = array_map(fn (string $line) => str_getcsv($line, escape: '\\'), file($file, FILE_IGNORE_NEW_LINES));
        $header = $lines[0];
        $header[0] = str_replace("\xEF\xBB\xBF", '', $header[0]);
        @unlink($file);

        return array_map(fn (array $line) => array_combine($header, $line), array_slice($lines, 1));
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    public function test_each_panel_downloads_its_own_deposits_with_only_what_it_may_see()
    {
        $payin = $this->submittedPayin(['order_id' => 'ORD-1']);

        $admin = $this->csv($this->admin(), 'admin.transactions.export');
        $this->assertCount(1, $admin);
        $this->assertSame($payin->reference, $admin[0]['Transaction']);
        $this->assertSame($this->partner->name, $admin[0]['Partner']);
        $this->assertSame($this->branch->name, $admin[0]['Branch']);
        $this->assertSame('626812820491', $admin[0]['Customer UTR']);
        $this->assertSame('Pending', $admin[0]['Status']);
        $this->assertSame($payin->created_at->setTimezone(config('app.business_timezone'))->format('Y-m-d H:i:s'), $admin[0]['Created']);
        $this->assertSame(Money::toRupees($payin->amount), $admin[0]['Amount']);

        $branch = $this->csv(User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create(), 'branch.payins.export');
        $this->assertCount(1, $branch);
        $this->assertArrayNotHasKey('Branch', $branch[0]);
        $this->assertCount(0, $this->csv(User::factory()->branch(SystemRoles::BRANCH_OWNER, Branch::factory()->create())->withTwoFactor()->create(), 'branch.payins.export'));

        $partner = $this->csv(User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create(), 'partner.payins.export');
        $this->assertCount(1, $partner);

        foreach (['Partner', 'Branch', 'Bank / UPI account', 'Decided by'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $partner[0]);
        }

        $this->assertCount(0, $this->csv(User::factory()->partner(SystemRoles::PARTNER_OWNER)->create(), 'partner.payins.export'));

        // No fees or commission for anyone here.
        $this->assertDoesNotMatchRegularExpression('/fee|commission|margin/i', implode(',', array_keys($admin[0])));
        $this->assertDatabaseHas('audit_logs', ['action' => 'transactions.exported']);
    }

    public function test_an_offline_partner_can_download_too()
    {
        $this->submittedPayin();
        $this->partner->forceFill(['partner_type' => 'offline'])->save();
        $this->assertTrue($this->partner->refresh()->isOffline());
        $owner = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->create();

        $this->assertCount(1, $this->csv($owner, 'partner.payins.export'));
        $this->assertCount(0, $this->csv($owner, 'partner.payouts.export'));
    }

    public function test_it_follows_the_tab_period_search_and_filters_on_the_screen()
    {
        $waiting = $this->submittedPayin(['order_id' => 'ORD-WAITING'], '777766665551');
        $expired = $this->submittedPayin(['order_id' => 'ORD-EXPIRED'], '777766665552');
        $expired->forceFill(['status' => 'expired'])->save();
        $admin = $this->admin();
        $found = fn (array $query) => array_column($this->csv($admin, 'admin.transactions.export', $query), 'Transaction');

        $this->assertSame([$waiting->reference], $found([]));
        $this->assertSame([$expired->reference], $found(['status' => 'closed']));
        $this->assertSame([$expired->reference], $found(['search' => 'ORD-EXPIRED']));
        $this->assertSame([], $found(['range' => 'yesterday']));
        $this->assertSame([$waiting->reference], $found(['partners' => [$this->partner->id]]));
        $this->assertSame([], $found(['branches' => [Branch::factory()->create()->id]]));
    }

    public function test_every_page_is_in_the_file_in_the_order_of_the_screen()
    {
        $payin = $this->submittedPayin();
        $copies = [];

        for ($i = 1; $i <= 520; $i++) {
            $copies[] = [...$payin->getAttributes(), 'id' => fake()->uuid(), 'reference' => "PICOPY{$i}", 'partner_transaction_id' => "COPY-{$i}", 'partner_request_id' => null, 'customer_utr_normalized' => null, 'status' => 'created', 'created_at' => now()->subSeconds($i)];
        }

        $columns = array_flip(array_filter(array_keys($copies[0]), fn (string $key) => $key !== 'partner_request_id' || array_key_exists($key, $payin->getAttributes())));
        foreach (array_chunk($copies, 100) as $chunk) {
            Transaction::query()->toBase()->insert(array_map(fn (array $copy) => array_intersect_key($copy, $columns), $chunk));
        }

        $this->travel(1)->seconds();
        $rows = $this->csv($this->admin(), 'admin.transactions.export', ['range' => '24h']);

        $this->assertCount(521, $rows);
        $this->assertCount(521, array_unique(array_column($rows, 'Transaction')));
        $this->assertSame('PICOPY520', $rows[520]['Transaction']);
    }

    public function test_excel_keeps_a_utr_as_text_and_only_export_roles_may_download()
    {
        $this->submittedPayin();
        $response = $this->actingAs($this->admin())->get(route('admin.transactions.export'))->assertOk();
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('Content-Disposition'));

        $path = $response->baseResponse->getFile()->getPathname();
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($path);

        $this->assertCount(2, $rows);
        $this->assertContains('626812820491', $rows[1]);
        $this->assertSame('626812820491', $rows[1][array_search('Customer UTR', $rows[0], true)]);

        // Viewers and branch operators have no export permission.
        $this->actingAs(User::factory()->partner(SystemRoles::PARTNER_VIEWER, $this->partner)->create())->get(route('partner.payins.export'))->assertForbidden();
        $this->actingAs(User::factory()->branch(SystemRoles::BRANCH_OPERATOR, $this->branch)->withTwoFactor()->create())->get(route('branch.payins.export'))->assertForbidden();
    }
}
