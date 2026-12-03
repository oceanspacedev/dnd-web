<?php

namespace Tests\Feature;

use App\Console\Commands\SendKpiRemindersCommand;
use App\Http\Controllers\Api\V1\ReminderController;
use App\Mail\KpiReminderMail;
use App\Models\EmployeeReview;
use App\Models\Kpi;
use App\Models\KpiDetail;
use App\Models\KpiReminderLog;
use App\Models\KpiReminderSetting;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class KpiReminderCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        config()->set('kpi-reminders.cache_store', 'array');

        $this->createSchema();
        Date::setTestNow('2026-09-15 08:00:00');
    }

    protected function tearDown(): void
    {
        Date::setTestNow();

        parent::tearDown();
    }

    public function test_creation_targets_real_supervisors_and_ignores_future_kpis(): void
    {
        $supervisor = $this->createUser('Atasan');
        $subordinate = $this->createUser('Bawahan', $supervisor->id);

        Kpi::create([
            'user_id' => $subordinate->id,
            'date' => '2026-10-01 00:00:00',
        ]);

        $setting = new KpiReminderSetting(['type' => 'pembuatan_kpi']);

        $this->assertSame(
            [$supervisor->id],
            $this->targetIds($setting),
        );

        Kpi::create([
            'user_id' => $subordinate->id,
            'date' => '2026-09-01 00:00:00',
        ]);

        $this->assertSame([], $this->targetIds($setting));
    }

    public function test_filling_targets_only_incomplete_current_month_parent_details(): void
    {
        $completedNonUser = $this->createUser('NON selesai');
        $incompleteNonUser = $this->createUser('NON belum selesai');
        $pendingResultUser = $this->createUser('RESULT belum selesai');
        $futurePendingUser = $this->createUser('RESULT bulan depan');
        $extraTaskOnlyUser = $this->createUser('Extra task');

        $this->createKpiDetail($completedNonUser, '2026-09-01', 'NON', null, 1);
        $this->createKpiDetail($incompleteNonUser, '2026-09-01', 'NON', null, 0);
        $this->createKpiDetail($pendingResultUser, '2026-09-01', 'RESULT', null, null);
        $this->createKpiDetail($futurePendingUser, '2026-10-01', 'RESULT', null, null);
        $this->createKpiDetail($extraTaskOnlyUser, '2026-09-01', 'NON', null, null, true);

        $setting = new KpiReminderSetting(['type' => 'pengisian_kpi']);

        $this->assertEqualsCanonicalizing(
            [$incompleteNonUser->id, $pendingResultUser->id],
            $this->targetIds($setting),
        );
    }

    public function test_failed_email_log_does_not_block_same_day_retry(): void
    {
        Mail::fake();

        $user = $this->createUser('Penerima Email', null, 'user@example.test');
        $this->createKpiDetail($user, '2026-09-01', 'RESULT', null, null);
        $setting = $this->createSetting(sendEmail: true);

        KpiReminderLog::create([
            'kpi_reminder_setting_id' => $setting->id,
            'user_id' => $user->id,
            'channel' => 'email',
            'recipient' => $user->email,
            'status' => 'failed',
            'error_message' => 'SMTP sementara tidak tersedia',
            'sent_at' => Date::now(),
        ]);

        $this->artisan('kpi:send-reminders', ['--setting-id' => $setting->id])
            ->assertSuccessful();

        Mail::assertSent(KpiReminderMail::class, 1);
        $this->assertDatabaseHas('kpi_reminder_logs', [
            'kpi_reminder_setting_id' => $setting->id,
            'user_id' => $user->id,
            'channel' => 'email',
            'status' => 'sent',
        ]);
    }

    public function test_log_filters_and_resource_use_current_schema_columns(): void
    {
        $user = $this->createUser('Penerima Log', email: 'recipient@example.test');
        $setting = $this->createSetting(sendEmail: true);

        $admin = new User([
            'nama_lengkap' => 'Admin Reminder',
            'approval_id' => null,
            'email' => 'admin-test@example.test',
            'no_hp' => null,
        ]);
        $admin->setAttribute('id', -1);
        $admin->setRelation('role', new class
        {
            public string $name = 'ADMIN';
        });
        Auth::login($admin);

        $matchingLog = KpiReminderLog::create([
            'kpi_reminder_setting_id' => $setting->id,
            'user_id' => $user->id,
            'channel' => 'email',
            'recipient' => $user->email,
            'status' => 'sent',
            'sent_at' => Date::parse('2026-09-15 08:00:00'),
        ]);

        KpiReminderLog::create([
            'kpi_reminder_setting_id' => $setting->id,
            'user_id' => $user->id,
            'channel' => 'email',
            'recipient' => 'other@example.test',
            'status' => 'sent',
            'sent_at' => Date::parse('2026-10-15 08:00:00'),
        ]);

        $request = Request::create('/api/v1/reminders/logs', 'GET', [
            'periode' => '2026-09',
            'search' => 'recipient@example.test',
        ]);
        $payload = (new ReminderController)->logs($request)->getData(true);

        Auth::logout();

        $this->assertSame(1, $payload['meta']['total']);
        $this->assertSame($matchingLog->id, $payload['data'][0]['id']);
        $this->assertSame('recipient@example.test', $payload['data'][0]['destination']);
        $this->assertSame('2026-09', $payload['data'][0]['periode']);
    }

    public function test_command_returns_failure_when_whatsapp_delivery_fails(): void
    {
        config()->set('services.whatsapp.api_key');

        $user = $this->createUser('Penerima WA', null, null, '081234567890');
        $this->createKpiDetail($user, '2026-09-01', 'RESULT', null, null);
        $setting = $this->createSetting(sendWhatsApp: true);

        $this->artisan('kpi:send-reminders', ['--setting-id' => $setting->id])
            ->assertExitCode(Command::FAILURE);

        $this->assertDatabaseHas('kpi_reminder_logs', [
            'kpi_reminder_setting_id' => $setting->id,
            'user_id' => $user->id,
            'channel' => 'whatsapp',
            'status' => 'failed',
        ]);
    }

    public function test_command_reports_an_enabled_channel_with_no_recipient_as_failure(): void
    {
        $user = $this->createUser('Penerima Tanpa Email');
        $this->createKpiDetail($user, '2026-09-01', 'RESULT', null, null);
        $setting = $this->createSetting(sendEmail: true);

        $this->artisan('kpi:send-reminders', ['--setting-id' => $setting->id])
            ->assertExitCode(Command::FAILURE);

        $this->assertDatabaseHas('kpi_reminder_logs', [
            'kpi_reminder_setting_id' => $setting->id,
            'user_id' => $user->id,
            'channel' => 'email',
            'recipient' => '-',
            'status' => 'failed',
            'error_message' => 'Alamat email user belum tersedia.',
        ]);
    }

    public function test_explicit_inactive_setting_returns_failure(): void
    {
        $setting = $this->createSetting(sendEmail: true);
        $setting->update(['is_active' => false]);

        $this->artisan('kpi:send-reminders', ['--setting-id' => $setting->id])
            ->assertExitCode(Command::FAILURE);
    }

    public function test_early_month_filling_deadline_targets_previous_month_kpi(): void
    {
        Date::setTestNow('2026-10-02 08:00:00');

        $userWithSeptemberKpi = $this->createUser('Staff September', phone: '081234567890');
        $userWithOctoberKpi = $this->createUser('Staff Oktober', phone: '081234567891');

        $this->createKpiDetail($userWithSeptemberKpi, '2026-09-01', 'RESULT', null, null);
        $this->createKpiDetail($userWithOctoberKpi, '2026-10-01', 'RESULT', null, null);

        $setting = KpiReminderSetting::create([
            'title' => 'Pengingat Pengisian KPI',
            'type' => 'pengisian_kpi',
            'deadline_day' => 5,
            'reminder_days_before' => [3, 2, 1, 0],
            'send_overdue_reminder' => false,
            'send_email' => false,
            'send_whatsapp' => true,
            'email_subject' => 'Pengingat KPI',
            'email_body' => 'Halo {nama}',
            'whatsapp_template' => 'Halo {nama}, periode {periode}, tenggat {tenggat}',
            'is_active' => true,
        ]);

        $command = resolve(SendKpiRemindersCommand::class);
        $resolved = $command->resolveDeadlineAndPeriod($setting, Date::parse('2026-10-02 00:00:00'));

        $this->assertSame('2026-10-05', $resolved['deadlineDate']->toDateString());
        $this->assertSame('2026-09-01 00:00:00', $resolved['periodStart']->toDateTimeString());
        $this->assertSame('2026-10-01 00:00:00', $resolved['periodEnd']->toDateTimeString());
        $this->assertSame('September 2026', $resolved['periodeLabel']);
        $this->assertSame(3, $resolved['daysDiff']);

        $targets = $this->targetIdsForPeriod($setting, $resolved['periodStart'], $resolved['periodEnd']);
        $this->assertSame([$userWithSeptemberKpi->id], $targets);
    }

    public function test_early_month_creation_deadline_targets_current_month_kpi(): void
    {
        Date::setTestNow('2026-10-02 08:00:00');

        $setting = KpiReminderSetting::create([
            'title' => 'Pengingat Pembuatan KPI',
            'type' => 'pembuatan_kpi',
            'deadline_day' => 5,
            'reminder_days_before' => [3, 2, 1, 0],
            'send_overdue_reminder' => false,
            'send_email' => false,
            'send_whatsapp' => true,
            'email_subject' => 'Pengingat KPI',
            'is_active' => true,
        ]);

        $command = resolve(SendKpiRemindersCommand::class);
        $resolved = $command->resolveDeadlineAndPeriod($setting, Date::parse('2026-10-02 00:00:00'));

        $this->assertSame('2026-10-05', $resolved['deadlineDate']->toDateString());
        $this->assertSame('2026-10-01 00:00:00', $resolved['periodStart']->toDateTimeString());
        $this->assertSame('2026-11-01 00:00:00', $resolved['periodEnd']->toDateTimeString());
        $this->assertSame('Oktober 2026', $resolved['periodeLabel']);
        $this->assertSame(3, $resolved['daysDiff']);
    }

    public function test_review_reminder_targets_supervisors_with_unreviewed_direct_subordinates(): void
    {
        $fullyReviewed = $this->createUser('Atasan Lengkap');
        $reviewedSub = $this->createUser('Sudah Dinilai', $fullyReviewed->id);

        $partial = $this->createUser('Atasan Sebagian');
        $this->createUser('Zaki Belum Dinilai', $partial->id);
        $reviewedOtherPeriod = $this->createUser('Andi Dinilai Bulan Lain', $partial->id);
        $partialReviewed = $this->createUser('Budi Sudah Dinilai', $partial->id);
        $deletedSub = $this->createUser('Bawahan Dihapus', $partial->id);
        $deletedSub->delete();

        $noSubordinates = $this->createUser('Tanpa Bawahan');

        $this->createReview($reviewedSub, '2026-09');
        $this->createReview($partialReviewed, '2026-09');
        $this->createReview($reviewedOtherPeriod, '2026-08');

        $setting = new KpiReminderSetting(['type' => 'penilaian']);
        $method = new ReflectionMethod(SendKpiRemindersCommand::class, 'identifyTargetUsers');
        $targets = $method->invoke(
            resolve(SendKpiRemindersCommand::class),
            $setting,
            Date::parse('2026-09-01 00:00:00'),
            Date::parse('2026-10-01 00:00:00'),
        );

        $this->assertSame([$partial->id], collect($targets)->pluck('id')->all());
        $this->assertNotContains($noSubordinates->id, collect($targets)->pluck('id')->all());
        $this->assertSame(
            ['Andi Dinilai Bulan Lain', 'Zaki Belum Dinilai'],
            $targets[0]->getRelation('pendingReviewSubordinates')->pluck('nama_lengkap')->all(),
        );
    }

    public function test_review_reminder_email_lists_unreviewed_subordinates_and_links_to_reviews(): void
    {
        Mail::fake();
        config()->set('app.url', 'https://dnd.test');

        $supervisor = $this->createUser('Atasan Penilai', null, 'atasan@example.test');
        $this->createUser('Citra', $supervisor->id);
        $this->createUser('Dodi', $supervisor->id);

        $setting = KpiReminderSetting::create([
            'title' => 'Pengingat Penilaian',
            'type' => 'penilaian',
            'deadline_day' => 25,
            'reminder_days_before' => [0],
            'send_overdue_reminder' => false,
            'send_email' => true,
            'send_whatsapp' => false,
            'email_subject' => 'Penilaian {periode}',
            'email_body' => null,
            'is_active' => true,
        ]);

        $this->artisan('kpi:send-reminders', ['--setting-id' => $setting->id])
            ->assertSuccessful();

        Mail::assertSent(KpiReminderMail::class, function (KpiReminderMail $mail): bool {
            return $mail->hasTo('atasan@example.test')
                && $mail->subjectText === 'Penilaian September 2026'
                && str_contains($mail->bodyText, "1. Citra\n2. Dodi")
                && str_contains($mail->bodyText, 'untuk 2 anggota tim')
                && str_contains($mail->bodyText, 'https://dnd.test/admin/employee-reviews');
        });
        Mail::assertSent(KpiReminderMail::class, 1);
    }

    public function test_early_month_review_deadline_targets_previous_month(): void
    {
        $setting = new KpiReminderSetting([
            'type' => 'penilaian',
            'deadline_day' => 5,
            'reminder_days_before' => [3],
        ]);

        $resolved = resolve(SendKpiRemindersCommand::class)
            ->resolveDeadlineAndPeriod($setting, Date::parse('2026-10-02 00:00:00'));

        $this->assertSame('2026-10-05', $resolved['deadlineDate']->toDateString());
        $this->assertSame('2026-09', $resolved['periodStart']->format('Y-m'));
        $this->assertSame('September 2026', $resolved['periodeLabel']);
    }

    private function createReview(User $user, string $periode): EmployeeReview
    {
        return EmployeeReview::create([
            'user_id' => $user->id,
            'periode' => $periode,
        ]);
    }

    private function targetIdsForPeriod(KpiReminderSetting $setting, $periodStart, $periodEnd): array
    {
        $method = new ReflectionMethod(SendKpiRemindersCommand::class, 'identifyTargetUsers');
        $targets = $method->invoke(
            resolve(SendKpiRemindersCommand::class),
            $setting,
            $periodStart,
            $periodEnd,
        );

        return collect($targets)->pluck('id')->sort()->values()->all();
    }

    private function targetIds(KpiReminderSetting $setting): array
    {
        $method = new ReflectionMethod(SendKpiRemindersCommand::class, 'identifyTargetUsers');
        $targets = $method->invoke(
            resolve(SendKpiRemindersCommand::class),
            $setting,
            Date::parse('2026-09-01 00:00:00'),
            Date::parse('2026-10-01 00:00:00'),
        );

        return collect($targets)->pluck('id')->sort()->values()->all();
    }

    private function createUser(
        string $name,
        ?int $approvalId = null,
        ?string $email = null,
        ?string $phone = null,
    ): User {
        return User::create([
            'nama_lengkap' => $name,
            'approval_id' => $approvalId,
            'email' => $email,
            'no_hp' => $phone,
        ]);
    }

    private function createKpiDetail(
        User $user,
        string $date,
        string $countType,
        ?float $actual,
        ?float $result,
        bool $isExtraTask = false,
    ): KpiDetail {
        $kpi = Kpi::create([
            'user_id' => $user->id,
            'date' => $date.' 00:00:00',
        ]);

        return KpiDetail::create([
            'kpi_id' => $kpi->id,
            'count_type' => $countType,
            'value_actual' => $actual,
            'value_result' => $result,
            'is_extra_task' => $isExtraTask,
        ]);
    }

    private function createSetting(bool $sendEmail = false, bool $sendWhatsApp = false): KpiReminderSetting
    {
        return KpiReminderSetting::create([
            'title' => 'Pengingat test',
            'type' => 'pengisian_kpi',
            'deadline_day' => 25,
            'reminder_days_before' => [0],
            'send_overdue_reminder' => true,
            'send_email' => $sendEmail,
            'send_whatsapp' => $sendWhatsApp,
            'email_subject' => 'Pengingat KPI',
            'email_body' => 'Halo {nama}',
            'whatsapp_template' => 'Halo {nama}',
            'is_active' => true,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('approval_id')->nullable();
            $table->string('nama_lengkap')->nullable();
            $table->string('email')->nullable();
            $table->string('no_hp')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('kpis', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->dateTime('date');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('kpi_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kpi_id');
            $table->string('count_type');
            $table->double('value_actual')->nullable();
            $table->double('value_result')->nullable();
            $table->boolean('is_extra_task')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('periode');
            $table->tinyInteger('responsiveness')->default(0);
            $table->tinyInteger('problem_solver')->default(0);
            $table->tinyInteger('helpfulness')->default(0);
            $table->tinyInteger('initiative')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('kpi_reminder_settings', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('type');
            $table->unsignedTinyInteger('deadline_day');
            $table->json('reminder_days_before')->nullable();
            $table->boolean('send_overdue_reminder');
            $table->boolean('send_email');
            $table->boolean('send_whatsapp');
            $table->string('email_subject');
            $table->text('email_body')->nullable();
            $table->text('whatsapp_template')->nullable();
            $table->boolean('is_active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('kpi_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kpi_reminder_setting_id');
            $table->unsignedBigInteger('user_id');
            $table->string('channel');
            $table->string('recipient');
            $table->string('status');
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();
        });
    }
}
