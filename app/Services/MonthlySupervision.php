<?php

namespace App\Services;

use App\Models\StaffRecord;
use App\Models\SupervisionQuestion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MonthlySupervision
{
    public function questions()
    {
        return SupervisionQuestion::orderBy('id')->get([
            'id', 'question', 'question_type', 'option_a', 'option_b', 'option_d', 'option_e',
        ])->filter(function ($question) {
            return trim((string) $question->question) !== '';
        })->values();
    }

    public function generate(StaffRecord $staffRecord, string $month): array
    {
        Validator::make(['month' => $month], [
            'month' => ['required', 'date_format:Y-m', 'regex:/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/'],
        ])->validate();
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $end = $start->addMonth();

        return DB::transaction(function () use ($staffRecord, $month, $start, $end) {
            // Serialize requests for this staff member before checking for an existing month.
            $staff = StaffRecord::whereKey($staffRecord->id)->lockForUpdate()->firstOrFail();
            $schedule = $staff->supervision_schedule()
                ->where('next_supervision_date', '>=', $start->format('Y-m-d'))
                ->where('next_supervision_date', '<', $end->format('Y-m-d'))
                ->orderByDesc('next_supervision_date')->orderByDesc('id')->first();
            $created = false;
            $questions = $this->questions();

            if (!$schedule) {
                if ($questions->isEmpty()) {
                    throw ValidationException::withMessages([
                        'month' => 'Add supervision questions before generating a new session.',
                    ]);
                }
                $schedule = $staff->supervision_schedule()->create([
                    'next_supervision_date' => $start->format('Y-m-d'),
                    'status' => 'active',
                ]);
                $created = true;
            }

            return [
                'created' => $created,
                'month' => $month,
                'questions_count' => $questions->count(),
                'data' => $schedule->loadCount('answers'),
            ];
        });
    }
}
