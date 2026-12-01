<?php

namespace App\Console\Commands;

use App\Models\StaffRecord;
use App\Models\User;
use App\Services\MonthlySupervision;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class GenerateSupervision extends Command
{
    protected $signature = 'supervision:generate {email : Existing linked staff login email} {--month= : Supervision month in YYYY-MM format; defaults to the current UK month}';

    protected $description = 'Generate or reuse one staff supervision for a month without replacing existing answers';

    public function handle(MonthlySupervision $supervisions): int
    {
        $email = strtolower(trim($this->argument('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Provide a valid existing staff login email.');
            return 1;
        }
        if (!Schema::hasColumn('staff_records', 'user_id')) {
            $this->error('Staff account linking has not been enabled on this database.');
            return 1;
        }

        $users = User::whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        if ($users->count() !== 1 || $users->first()->role !== User::ROLE_STAFF) {
            $this->error('The email must identify exactly one existing staff login. No records changed.');
            return 1;
        }
        $staff = StaffRecord::where('user_id', $users->first()->id)->limit(2)->get();
        if ($staff->count() !== 1) {
            $this->error('The staff login must be linked to exactly one staff record. No records changed.');
            return 1;
        }

        try {
            $result = $supervisions->generate($staff->first(), $this->option('month') ?: now('Europe/London')->format('Y-m'));
            $this->info($result['created'] ? 'Supervision generated.' : 'Existing monthly supervision retained.');
            $this->line(sprintf('Staff record #%d; session #%d; month %s; status %s; %d saved answers.',
                $staff->first()->id, $result['data']->id, $result['month'], $result['data']->status, $result['data']->answers_count));
            return 0;
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $errors) {
                foreach ($errors as $message) {
                    $this->error($message);
                }
            }
            return 1;
        }
    }
}
