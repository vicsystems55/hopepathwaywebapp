<?php

namespace App\Http\Controllers;

use App\Http\Requests\SubmitOwnSupervisionRequest;
use App\Http\Requests\UpdateOwnStaffProfileRequest;
use App\Models\Notification;
use App\Models\StaffRecord;
use App\Models\SupervisionAnswer;
use App\Models\User;
use App\Services\MonthlySupervision;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class StaffSelfServiceController extends Controller
{
    public function profile(Request $request)
    {
        $staffRecord = $this->staffRecord($request);

        return response()->json([
            'data' => $staffRecord->load(['qualifications', 'documents']),
        ]);
    }

    public function updateProfile(UpdateOwnStaffProfileRequest $request)
    {
        $staffRecord = $this->staffRecord($request);
        $staffRecord->update($request->validated());

        return response()->json([
            'message' => 'Profile updated successfully.',
            'data' => $staffRecord->fresh(['qualifications', 'documents']),
        ]);
    }

    public function qualifications(Request $request)
    {
        return response()->json([
            'data' => $this->staffRecord($request)->qualifications()->latest()->get(),
        ]);
    }

    public function supervisions(Request $request)
    {
        $schedules = $this->staffRecord($request)
            ->supervision_schedule()
            ->withCount('answers')
            ->orderByDesc('next_supervision_date')->orderByDesc('id')
            ->paginate(12);

        return $this->supervisionResponse($schedules->toArray());
    }

    public function supervision(Request $request, $schedule, MonthlySupervision $supervisions)
    {
        $schedule = $this->staffRecord($request)
            ->supervision_schedule()
            ->with(['answers.questions'])
            ->findOrFail($schedule);

        return $this->supervisionResponse([
            'data' => $schedule,
            'questions' => $schedule->status === 'active' ? $supervisions->questions() : [],
            'editable' => $schedule->status === 'active',
        ]);
    }

    public function submitSupervision(SubmitOwnSupervisionRequest $request, $schedule, MonthlySupervision $supervisions)
    {
        $staffRecord = $this->staffRecord($request);
        $schedule = DB::transaction(function () use ($request, $staffRecord, $schedule, $supervisions) {
            $schedule = $staffRecord->supervision_schedule()->lockForUpdate()->findOrFail($schedule);
            if ($schedule->status !== 'active') {
                throw new ConflictHttpException('This supervision is closed. Its saved answers cannot be changed.');
            }
            $questions = $supervisions->questions();
            $answers = $request->validated()['answers'];
            $expected = $questions->pluck('id')->map(function ($id) { return (int) $id; })->all();
            $submitted = array_map(function ($answer) { return (int) $answer['supervision_question_id']; }, $answers);
            sort($expected);
            sort($submitted);
            if (!$expected || $expected !== $submitted) {
                throw ValidationException::withMessages([
                    'answers' => 'Answer every question in this supervision. If the question list changed, reopen the session and review it before submitting.',
                ]);
            }
            foreach ($answers as $answer) {
                SupervisionAnswer::updateOrCreate([
                    'supervision_question_id' => $answer['supervision_question_id'],
                    'staff_supervision_schedule_id' => $schedule->id,
                ], [
                    'answer' => $answer['answer'],
                    'status' => 'active',
                ]);
            }

            $schedule->update(['status' => 'completed']);
            return $schedule;
        });

        // A failed optional notification must not turn a saved submission into an error/retry.
        try {
            $adminId = User::where('role', User::ROLE_ADMIN)->value('id');
            if ($adminId) {
                Notification::create([
                    'user_id' => $adminId,
                    'subject' => 'Supervision Completed',
                    'msg' => $staffRecord->fullname . ' completed a supervision session.',
                ]);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $this->supervisionResponse([
            'message' => 'Supervision submitted successfully.',
            'data' => $schedule->fresh(['answers.questions']),
            'questions' => [],
            'editable' => false,
        ]);
    }

    public function training(Request $request)
    {
        $training = $this->staffRecord($request)
            ->staff_trainings()
            ->with('trainingProgramme')
            ->latest()
            ->paginate(12);

        return response()->json($training);
    }

    private function staffRecord(Request $request): StaffRecord
    {
        if (!Schema::hasColumn('staff_records', 'user_id')) {
            throw new HttpResponseException(response()->json([
                'message' => 'Staff account linking has not been enabled on this database yet.',
                'code' => 'STAFF_LINKING_NOT_MIGRATED',
            ], 503));
        }

        $staffRecord = $request->user()->staffRecord;

        if (!$staffRecord) {
            throw new HttpResponseException(response()->json([
                'message' => 'This staff account has not been linked to a staff record.',
                'code' => 'STAFF_RECORD_NOT_LINKED',
            ], 409));
        }

        return $staffRecord;
    }

    private function supervisionResponse(array $data)
    {
        return response()->json($data, 200, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
