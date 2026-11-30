<?php

declare(strict_types=1);

namespace Asignua\FilamentScheduledReports\Tests\Feature;

use Asignua\FilamentScheduledReports\Enums\RunStatus;
use Asignua\FilamentScheduledReports\Filament\Resources\ScheduledReports\ScheduledReportResource;
use Asignua\FilamentScheduledReports\Mail\ReportMail;
use Asignua\FilamentScheduledReports\Models\ScheduledReport;
use Asignua\FilamentScheduledReports\Support\Owners;
use Asignua\FilamentScheduledReports\Support\Scheduler;
use Asignua\FilamentScheduledReports\Support\Unsubscribe;
use Asignua\FilamentScheduledReports\Tests\TestCase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Workbench\App\Filament\Resources\Orders\Pages\ListOrders;
use Workbench\App\Models\User;

/**
 * The owner and user recipients are stored as strings, so integer, UUID and ULID user keys all work.
 * The suite runs twice (integer keys, and UUID keys with FILAMENT_SCHEDULED_REPORTS_TEST_USER_KEY=uuid),
 * so every test here holds for both.
 */
class UuidKeysTest extends TestCase
{
    public function test_the_workbench_runs_with_the_chosen_key_type(): void
    {
        $key = auth()->id();

        if (User::usesUuidKeys()) {
            $this->assertIsString($key);
            $this->assertTrue(Str::isUuid((string) $key));
        } else {
            $this->assertIsInt($key);
        }

        $this->assertContains(Schema::getColumnType((string) config('filament-scheduled-reports.tables.reports', 'scheduled_reports'), 'owner_id'), ['string', 'varchar', 'text']);
    }

    public function test_scheduling_stores_the_owner_and_a_colleague_by_their_keys(): void
    {
        $colleague = User::factory()->create();

        Livewire::test(ListOrders::class)
            ->callAction('scheduleReport', [
                'name' => 'Daily orders',
                'frequency' => 'daily',
                'time' => '09:00',
                'timezone' => 'Europe/Kyiv',
                'recipients' => [(string) auth()->id(), (string) $colleague->getKey()],
                'export' => ['columns' => ['name', 'amount']],
            ])
            ->assertHasNoActionErrors();

        $report = ScheduledReport::query()->firstOrFail();

        $this->assertSame((string) auth()->id(), $report->owner_id);
        $this->assertSame([
            ['type' => 'user', 'id' => (string) auth()->id()],
            ['type' => 'user', 'id' => (string) $colleague->getKey()],
        ], $report->recipients);
        $this->assertTrue(ScheduledReportResource::getEloquentQuery()->whereKey($report->id)->exists());
    }

    public function test_the_owner_and_a_colleague_are_found_and_mailed(): void
    {
        Mail::fake();
        $this->seedOrders();
        $colleague = User::factory()->create();
        $report = $this->makeReport(['recipients' => [
            ['type' => 'user', 'id' => (string) auth()->id()],
            ['type' => 'user', 'id' => (string) $colleague->getKey()],
        ]]);

        $this->assertSame((string) $colleague->getKey(), (string) Owners::find('web', (string) $colleague->getKey())?->getAuthIdentifier());
        $this->assertSame(1, Scheduler::dispatchDue());

        $run = $report->runs()->latest('id')->firstOrFail();

        $this->assertSame(RunStatus::Success, $run->status);
        $this->assertSame(2, $run->recipients_count);
        Mail::assertQueued(ReportMail::class, fn (ReportMail $mail): bool => $mail->hasTo($colleague->email));
    }

    public function test_a_colleague_unsubscribes_by_their_key(): void
    {
        $colleague = User::factory()->create();
        $report = $this->makeReport(['recipients' => [
            ['type' => 'user', 'id' => (string) auth()->id()],
            ['type' => 'user', 'id' => (string) $colleague->getKey()],
        ]]);

        $this->post(Unsubscribe::url($report, 'u-'.$colleague->getKey()))->assertOk();

        $this->assertSame([['type' => 'user', 'id' => (string) auth()->id()]], $report->refresh()->recipients);
    }
}
