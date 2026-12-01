<?php

namespace Tests\Feature;

use App\Models\StaffRecord;
use App\Models\StaffSupervisionSchedule;
use App\Models\SupervisionAnswer;
use App\Models\SupervisionQuestion;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonthlySupervisionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'monthly_supervision_test',
            'database.connections.monthly_supervision_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
        ]);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('role')->default('staff');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('staff_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('fullname');
            $table->string('staff_id');
            $table->timestamps();
        });
        Schema::create('staff_supervision_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('staff_record_id');
            $table->string('next_supervision_date');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('supervision_questions', function (Blueprint $table) {
            $table->id();
            $table->text('question');
            $table->string('question_type')->nullable();
            foreach (['a', 'b', 'd', 'e'] as $option) {
                $table->text('option_' . $option)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('supervision_answers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('staff_supervision_schedule_id');
            $table->unsignedBigInteger('supervision_question_id');
            $table->text('answer');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('subject');
            $table->string('msg');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('monthly_supervision_test');
        parent::tearDown();
    }

    public function test_generation_requires_authenticated_admin_with_supervision_permission(): void
    {
        $staff = $this->staff();
        $uri = $this->generationUri($staff);
        $this->postJson($uri, ['month' => '2026-12'])->assertUnauthorized();
        $this->signIn('staff');
        config(['access.roles.staff' => ['supervision.manage']]);
        $this->postJson($uri, ['month' => '2026-12'])->assertForbidden();
        $this->signIn('admin');
        config(['access.roles.admin' => []]);
        $this->postJson($uri, ['month' => '2026-12'])->assertForbidden();
        $this->assertSame(0, StaffSupervisionSchedule::count());
    }

    public function test_generation_validates_month_staff_and_question_bank_before_writing(): void
    {
        $this->signIn('admin');
        $staff = $this->staff();
        foreach (['', '2026-13', '2026-2', '2026-12-01', '0000-12'] as $month) {
            $this->postJson($this->generationUri($staff), ['month' => $month])->assertUnprocessable();
        }
        SupervisionQuestion::create(['question' => " \t\n "]);
        $this->postJson($this->generationUri($staff), ['month' => '2026-12'])
            ->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->postJson('/api/admin/staff-records/999/supervisions', ['month' => '2026-12'])->assertNotFound();
        $this->assertSame(0, StaffSupervisionSchedule::count());
        $this->assertSame(0, SupervisionAnswer::count());
    }

    public function test_generation_is_idempotent_across_month_boundaries_and_staff(): void
    {
        $this->signIn('admin');
        $staff = $this->staff();
        $other = $this->staff();
        $this->questions();
        $november = $this->schedule($staff, '2026-11-30 23:59:59');
        $january = $this->schedule($staff, '2027-01-01 00:00:00');
        $response = $this->postJson($this->generationUri($staff), ['month' => '2026-12'])
            ->assertCreated()->assertJsonPath('created', true)->assertJsonPath('questions_count', 2)
            ->assertJsonPath('data.staff_record_id', $staff->id)->assertJsonPath('data.next_supervision_date', '2026-12-01')
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.answers_count', 0);
        $id = $response->json('data.id');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->postJson($this->generationUri($staff), ['month' => '2026-12'])
            ->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $id);
        $this->postJson($this->generationUri($other), ['month' => '2026-12'])->assertCreated();
        $this->assertSame(4, StaffSupervisionSchedule::count());
        $this->assertSame(0, SupervisionAnswer::count());
        $this->assertSame('active', $november->fresh()->status);
        $this->assertSame('active', $january->fresh()->status);
    }

    public function test_existing_completed_month_and_duplicate_legacy_schedules_are_never_reset(): void
    {
        $this->signIn('admin');
        $staff = $this->staff();
        $older = $this->schedule($staff, '2026-12-01 12:00:00');
        $completed = $this->schedule($staff, '2026-12-31 23:59:59', 'completed');
        $answer = SupervisionAnswer::create([
            'staff_supervision_schedule_id' => $completed->id, 'supervision_question_id' => 91,
            'answer' => 'Synthetic historical response with missing question',
        ]);
        $before = $answer->fresh()->toArray();
        // Reusing a historical month also works when the current question bank is empty.
        $this->postJson($this->generationUri($staff), ['month' => '2026-12'])
            ->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $completed->id)
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.answers_count', 1);
        $this->assertSame(2, StaffSupervisionSchedule::count());
        $this->assertSame('active', $older->fresh()->status);
        $this->assertSame($before, $answer->fresh()->toArray());
    }

    public function test_staff_can_load_unanswered_questions_only_for_their_own_session(): void
    {
        $user = $this->signIn('staff');
        $staff = $this->staff($user);
        $other = $this->staff();
        $questions = $this->questions();
        SupervisionQuestion::create(['question' => ' ']);
        $schedule = $this->schedule($staff, '2026-12-01');
        $foreign = $this->schedule($other, '2026-12-01');
        $this->getJson('/api/staff/supervisions/' . $schedule->id)->assertOk()
            ->assertJsonPath('data.id', $schedule->id)->assertJsonPath('editable', true)
            ->assertJsonCount(0, 'data.answers')->assertJsonCount(2, 'questions')
            ->assertJsonPath('questions.0.id', $questions[0]->id)
            ->assertJsonPath('questions.1.question', 'Synthetic second question');
        $this->getJson('/api/staff/supervisions/' . $foreign->id)->assertNotFound();
        $this->postJson('/api/staff/supervisions/' . $foreign->id . '/answers', $this->responses($questions))->assertNotFound();
        $this->assertSame(0, SupervisionAnswer::count());
    }

    public function test_staff_list_starts_with_newest_sessions_and_paginates_history(): void
    {
        $user = $this->signIn('staff');
        $staff = $this->staff($user);
        for ($month = 1; $month <= 12; $month++) {
            $this->schedule($staff, sprintf('2025-%02d-01', $month));
        }
        $december = $this->schedule($staff, '2026-12-01');
        $this->getJson('/api/staff/supervisions')->assertOk()->assertJsonPath('data.0.id', $december->id)
            ->assertJsonPath('total', 13)->assertJsonPath('last_page', 2)->assertJsonCount(12, 'data');
        $this->getJson('/api/staff/supervisions?page=2')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_submitting_requires_every_current_question_and_preserves_zero_answer(): void
    {
        $this->signIn('admin');
        $user = $this->signIn('staff');
        $staff = $this->staff($user);
        $questions = $this->questions();
        $blankQuestion = SupervisionQuestion::create(['question' => " \n "]);
        $schedule = $this->schedule($staff, '2026-12-01');
        $uri = '/api/staff/supervisions/' . $schedule->id . '/answers';
        $payload = $this->responses($questions);
        $this->postJson($uri, ['answers' => [$payload['answers'][0]]])->assertUnprocessable();
        $this->postJson($uri, ['answers' => [$payload['answers'][0], $payload['answers'][0]]])->assertUnprocessable();
        $this->postJson($uri, ['answers' => array_merge($payload['answers'], [
            ['supervision_question_id' => $blankQuestion->id, 'answer' => 'Unexpected blank question'],
        ])])->assertUnprocessable();
        $blank = $payload;
        $blank['answers'][0]['answer'] = '  ';
        $this->postJson($uri, $blank)->assertUnprocessable();
        $this->assertSame(0, SupervisionAnswer::count());
        $this->assertSame('active', $schedule->fresh()->status);

        $this->postJson($uri, $payload)->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('editable', false)->assertJsonPath('questions', [])->assertJsonCount(2, 'data.answers');
        $this->assertSame('0', SupervisionAnswer::where('supervision_question_id', $questions[0]->id)->value('answer'));
        $this->assertSame(1, DB::table('notifications')->count());
        $before = SupervisionAnswer::orderBy('id')->get()->toArray();
        $this->postJson($uri, $payload)->assertStatus(409);
        $this->assertSame($before, SupervisionAnswer::orderBy('id')->get()->toArray());
        $this->assertSame(1, DB::table('notifications')->count());
        $this->getJson('/api/staff/supervisions/' . $schedule->id)->assertOk()
            ->assertJsonPath('editable', false)->assertJsonPath('questions', [])->assertJsonCount(2, 'data.answers');
    }

    public function test_changed_bank_is_revalidated_and_missing_notification_storage_does_not_undo_submission(): void
    {
        $this->signIn('admin');
        $user = $this->signIn('staff');
        $staff = $this->staff($user);
        $questions = $this->questions();
        $schedule = $this->schedule($staff, '2026-12-01');
        $uri = '/api/staff/supervisions/' . $schedule->id . '/answers';
        $payload = $this->responses($questions);
        $extra = SupervisionQuestion::create(['question' => 'Synthetic additional question']);
        $this->postJson($uri, $payload)->assertUnprocessable();
        $this->assertSame(0, SupervisionAnswer::count());
        $payload['answers'][] = ['supervision_question_id' => $extra->id, 'answer' => 'Synthetic additional response'];
        Schema::drop('notifications');
        $this->postJson($uri, $payload)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame(3, SupervisionAnswer::count());
    }

    public function test_closed_session_rejects_changes_and_unlinked_staff_cannot_load_other_records(): void
    {
        $user = $this->signIn('staff');
        $staff = $this->staff($user);
        $questions = $this->questions();
        $schedule = $this->schedule($staff, '2026-12-01', 'inactive');
        $this->getJson('/api/staff/supervisions/' . $schedule->id)->assertOk()
            ->assertJsonPath('editable', false)->assertJsonPath('questions', []);
        $this->postJson('/api/staff/supervisions/' . $schedule->id . '/answers', $this->responses($questions))->assertStatus(409);
        $this->signIn('staff');
        $this->getJson('/api/staff/supervisions')->assertStatus(409)->assertJsonPath('code', 'STAFF_RECORD_NOT_LINKED');
    }

    public function test_cli_reuses_linked_staff_sessions_and_refuses_ambiguous_or_unlinked_logins(): void
    {
        $user = $this->signIn('staff');
        $staff = $this->staff($user);
        $this->questions();
        $this->artisan('supervision:generate', ['email' => strtoupper($user->email), '--month' => '2026-12'])
            ->expectsOutput('Supervision generated.')->assertExitCode(0);
        $this->artisan('supervision:generate', ['email' => $user->email, '--month' => '2026-12'])
            ->expectsOutput('Existing monthly supervision retained.')->assertExitCode(0);
        $this->assertSame(1, $staff->supervision_schedule()->count());
        $this->artisan('supervision:generate', ['email' => 'missing@example.test', '--month' => '2026-12'])->assertExitCode(1);
        $unlinked = $this->signIn('staff');
        $this->artisan('supervision:generate', ['email' => $unlinked->email, '--month' => '2026-12'])->assertExitCode(1);
        $this->staff($user);
        $this->artisan('supervision:generate', ['email' => $user->email, '--month' => '2027-01'])->assertExitCode(1);
        $this->assertSame(1, StaffSupervisionSchedule::count());
    }

    private function signIn(string $role): User
    {
        $number = User::count() + 1;
        $user = User::create(['name' => 'Synthetic user', 'email' => 'user' . $number . '@example.test', 'role' => $role, 'is_active' => true]);
        Sanctum::actingAs($user);
        return $user;
    }

    private function staff(User $user = null): StaffRecord
    {
        return StaffRecord::create(['fullname' => 'Synthetic staff', 'staff_id' => 'TEST-' . (StaffRecord::count() + 1), 'user_id' => $user ? $user->id : null]);
    }

    private function schedule(StaffRecord $staff, string $date, string $status = 'active'): StaffSupervisionSchedule
    {
        return $staff->supervision_schedule()->create(['next_supervision_date' => $date, 'status' => $status]);
    }

    private function questions(): array
    {
        return [SupervisionQuestion::create(['question' => 'Synthetic first question']), SupervisionQuestion::create(['question' => 'Synthetic second question'])];
    }

    private function responses(array $questions): array
    {
        return ['answers' => [
            ['supervision_question_id' => $questions[0]->id, 'answer' => '0'],
            ['supervision_question_id' => $questions[1]->id, 'answer' => 'Synthetic second response'],
        ]];
    }

    private function generationUri(StaffRecord $staff): string
    {
        return '/api/admin/staff-records/' . $staff->id . '/supervisions';
    }
}
