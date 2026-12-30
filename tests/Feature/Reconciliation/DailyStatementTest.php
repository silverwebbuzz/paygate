<?php

namespace Tests\Feature\Reconciliation;

use App\Domain\Branch\Models\Branch;
use App\Domain\Core\Audit\Models\AuditLog;
use App\Domain\Core\Identity\Models\User;
use App\Domain\Core\Rbac\SystemRoles;
use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Reconciliation\Models\DailyStatement;
use App\Domain\Reconciliation\Models\StatementEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPayinNetwork;
use Tests\TestCase;

/**
 * Daily Statements (UX-87).
 */
class DailyStatementTest extends TestCase
{
    use BuildsPayinNetwork, RefreshDatabase;

    private User $owner;

    private User $admin;

    private PaymentAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        // 01:00 on 29 December in India, still the 28th in UTC.
        $this->travelTo('2026-12-28 19:30:00');
        Queue::fake();
        $this->buildNetwork();
        $this->account = $this->oldAccount();
        $this->owner = User::factory()->branch(SystemRoles::BRANCH_OWNER, $this->branch)->withTwoFactor()->create();
        $this->admin = User::factory()->admin()->withTwoFactor()->create();
    }

    private function oldAccount(?Branch $branch = null): PaymentAccount
    {
        $account = $this->activeAccount($branch);
        $account->forceFill(['created_at' => '2026-12-01 00:00:00'])->save();

        return $account;
    }

    private function pdf(string $name = 'hdfc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upload(array $data = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)->from('/branch/daily-statements')->post(route('branch.daily-statements.store'), [
            'payment_account_id' => $this->account->id,
            'statement_date' => '2026-12-28',
            'file' => $this->pdf(),
            ...$data,
        ]);
    }

    private function current(): DailyStatement
    {
        return DailyStatement::query()->whereNull('replaced_at')->sole();
    }

    public function test_the_branch_uploads_and_admin_checks()
    {
        // Opens on yesterday in India, with the account pending.
        $this->actingAs($this->owner)->get(route('branch.daily-statements.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('statements/daily')
                ->where('date', '2026-12-28')
                ->where('counts.total', 1)->where('counts.pending', 1)
                ->where('rows.data.0.state', 'pending')
                ->where('can.upload', true)->where('can.check', false));

        $this->upload(['note' => 'Full day'])->assertSessionHasNoErrors();
        $file = $this->current();

        $this->actingAs($this->admin)->get(route('admin.daily-statements.index', ['date' => '2026-12-28']))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('counts.pending', 0)->where('counts.uploaded', 1)
                ->where('rows.data.0.current.name', 'hdfc.pdf')
                ->where('rows.data.0.current.note', 'Full day')
                ->where('can.upload', false)->where('can.check', true));

        $this->actingAs($this->admin)->put(route('admin.daily-statements.check', $file), ['status' => 'checked'])->assertSessionHasNoErrors();

        // The branch sees it was Admin, not who.
        $this->actingAs($this->owner)->get(route('branch.daily-statements.index', ['date' => '2026-12-28']))
            ->assertInertia(fn ($page) => $page->where('counts.checked', 1)->where('rows.data.0.current.checked_by', 'Admin'));

        // Nothing was read from the file, and all of it is in the audit log.
        $this->assertSame(0, StatementEntry::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'daily_statement.uploaded')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'daily_statement.checked')->count());
    }

    public function test_a_wrong_file_is_replaced_and_the_old_one_is_kept()
    {
        $this->upload();
        $first = $this->current();

        $this->actingAs($this->admin)->put(route('admin.daily-statements.check', $first), ['status' => 'wrong'])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->put(route('admin.daily-statements.check', $first), ['status' => 'wrong', 'reason' => 'Another date'])->assertSessionHasNoErrors();

        // A second file for the date needs a clear "replace".
        $this->upload(['file' => $this->pdf('right.pdf')])->assertSessionHasErrors('replace');
        $this->upload(['file' => $this->pdf('right.pdf'), 'replace' => true])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->get(route('branch.daily-statements.index'))
            ->assertInertia(fn ($page) => $page
                ->where('rows.data.0.state', 'uploaded')
                ->where('rows.data.0.current.name', 'right.pdf')
                ->where('rows.data.0.older.0.name', 'hdfc.pdf')
                ->where('rows.data.0.older.0.wrong_reason', 'Another date'));

        // Admin had the old file open: it can't be marked any more.
        $this->actingAs($this->admin)->put(route('admin.daily-statements.check', $first), ['status' => 'checked'])->assertSessionHasErrors('status');

        // A checked file is locked until Admin marks it wrong.
        $this->actingAs($this->admin)->put(route('admin.daily-statements.check', $this->current()), ['status' => 'checked']);
        $this->upload(['replace' => true])->assertSessionHasErrors('file');
        $this->assertSame(2, DailyStatement::query()->count());
    }

    public function test_only_good_files_and_dates_are_taken()
    {
        $this->upload(['file' => UploadedFile::fake()->create('page.html', 5)])->assertSessionHasErrors('file');
        // A web page saved as .pdf (a real upload: the fake one guesses the type from the name).
        $path = (string) tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, '<html><body>hello</body></html>');
        $this->upload(['file' => new UploadedFile($path, 'fake.pdf', 'application/pdf', null, true)])->assertSessionHasErrors('file');
        unlink($path);
        $this->upload(['file' => UploadedFile::fake()->create('big.csv', 10241)])->assertSessionHasErrors('file');
        $this->upload(['file' => UploadedFile::fake()->createWithContent('empty.csv', '')])->assertSessionHasErrors('file');
        $this->upload(['statement_date' => '2026-12-30'])->assertSessionHasErrors('statement_date');
        $this->assertSame(0, DailyStatement::query()->count());

        // Today (in India) and a small CSV are fine.
        $this->upload(['statement_date' => '2026-12-29', 'file' => UploadedFile::fake()->createWithContent('s.csv', "Date,Amount\n")])->assertSessionHasNoErrors();
        $this->assertSame(1, DailyStatement::query()->count());
    }

    public function test_each_side_sees_only_its_own()
    {
        $other = Branch::factory()->create();
        $theirs = $this->oldAccount($other);
        $stranger = User::factory()->branch(SystemRoles::BRANCH_OWNER, $other)->withTwoFactor()->create();
        $partner = User::factory()->partner(SystemRoles::PARTNER_OWNER, $this->partner)->withTwoFactor()->create();
        $this->upload();
        $file = $this->current();
        $url = route('files.show', $file->file_id);

        $this->upload(['payment_account_id' => $theirs->id])->assertSessionHasErrors('payment_account_id');
        $this->actingAs($this->owner)->get(route('branch.daily-statements.index'))->assertInertia(fn ($page) => $page->has('rows.data', 1));
        $this->actingAs($this->admin)->get(route('admin.daily-statements.index'))->assertInertia(fn ($page) => $page->has('rows.data', 2)->where('counts.pending', 1));
        $this->actingAs($this->admin)->get(route('admin.daily-statements.index', ['branch' => $other->id]))->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('counts.total', 1));
        $this->actingAs($this->admin)->get(route('admin.daily-statements.index', ['status' => 'uploaded']))->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.state', 'uploaded'));

        $this->assertStringStartsWith('inline', (string) $this->actingAs($this->owner)->get($url)->assertOk()->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment', (string) $this->actingAs($this->admin)->get($url.'?download=1')->assertOk()->headers->get('Content-Disposition'));
        $this->actingAs($stranger)->get($url)->assertNotFound();
        $this->actingAs($partner)->get($url)->assertNotFound();
        $this->assertNotSame(200, $this->actingAs($partner)->get(route('branch.daily-statements.index'))->status());
        $this->assertNotSame(302, $this->actingAs($this->owner)->putJson(route('admin.daily-statements.check', $file), ['status' => 'checked'])->status());
        $this->assertSame('uploaded', $file->refresh()->status);

        // A role without the statements permission.
        $this->actingAs(User::factory()->admin(SystemRoles::ADMIN_VIEWER)->withTwoFactor()->create())->get(route('admin.daily-statements.index'))->assertForbidden();
    }

    public function test_switched_off_and_newer_accounts_are_not_pending()
    {
        $off = $this->oldAccount();
        $off->forceFill(['status' => 'inactive'])->save();
        $new = $this->activeAccount(); // added on the 29th

        $this->actingAs($this->owner)->get(route('branch.daily-statements.index', ['date' => '2026-12-28']))
            ->assertInertia(fn ($page) => $page->has('rows.data', 2)->where('counts.total', 1)->where('counts.pending', 1)->where('counts.off', 1));
        $this->actingAs($this->owner)->get(route('branch.daily-statements.index', ['date' => '2026-12-29']))
            ->assertInertia(fn ($page) => $page->has('rows.data', 3)->where('counts.pending', 2));

        // A switched-off account can still get its file, and then counts.
        $this->upload(['payment_account_id' => $off->id])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->get(route('branch.daily-statements.index', ['date' => '2026-12-28']))
            ->assertInertia(fn ($page) => $page->where('counts.total', 2)->where('counts.uploaded', 1)->where('counts.off', 0));

        // A deleted account keeps its row only where it has a file.
        $off->forceFill(['status' => 'deleted'])->save();
        $this->actingAs($this->owner)->get(route('branch.daily-statements.index', ['date' => '2026-12-28']))->assertInertia(fn ($page) => $page->has('rows.data', 2));
        $this->actingAs($this->owner)->get(route('branch.daily-statements.index', ['date' => '2026-12-27']))->assertInertia(fn ($page) => $page->has('rows.data', 1));
        $this->upload(['payment_account_id' => $off->id, 'statement_date' => '2026-12-27'])->assertSessionHasErrors('payment_account_id');
        $this->assertSame('active', $new->status->value);
    }
}
