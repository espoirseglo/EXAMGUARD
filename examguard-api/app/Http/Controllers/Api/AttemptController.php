<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attempt\SubmitAttemptRequest;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Services\ExamAttemptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AttemptController extends Controller
{
    public function exams(Request $request): JsonResponse
    {
        $student = $request->user();

        $exams = Exam::query()
            ->where('status', Exam::STATUS_PUBLISHED)
            ->with([
                'subject:id,name,code',
                'documents',
                'attempts' => fn ($q) => $q->where('student_id', $student->id)
                    ->select([
                        'id',
                        'exam_id',
                        'student_id',
                        'started_at',
                        'submitted_at',
                        'score',
                        'tab_switch_count',
                        'penalty_points',
                        'status',
                        'pdf_answers_json',
                    ]),
            ])
            ->withCount('questions')
            ->latest()
            ->get()
            ->map(function (Exam $exam): array {
                $attempt = $exam->attempts->first();
                $composed = $attempt && in_array($attempt->status, [ExamAttempt::STATUS_SUBMITTED, ExamAttempt::STATUS_FLAGGED], true);

                return [
                    'id' => $exam->id,
                    'title' => $exam->title,
                    'description' => $exam->description,
                    'duration_minutes' => $exam->duration_minutes,
                    'questions_per_student' => $exam->questions_per_student,
                    'questions_count' => $exam->questions_count,
                    'passing_score' => $exam->passing_score,
                    'max_tab_switches' => $exam->max_tab_switches,
                    'status' => $exam->status,
                    'mode' => $exam->mode,
                    'subject_pdf_name' => $exam->subject_pdf_name,
                    'subject_page_count' => $exam->subject_page_count,
                    'detected_questions_count' => $exam->detected_questions_count,
                    'answer_slots_json' => $exam->answer_slots_json ?? [],
                    'has_subject_pdf' => ! empty($exam->subject_pdf_path),
                    'starts_at' => $exam->starts_at,
                    'ends_at' => $exam->ends_at,
                    'subject' => $exam->subject,
                    'documents' => $composed ? $exam->documents : [],
                    'attempt' => $attempt,
                ];
            });

        return response()->json($exams);
    }

    public function start(Request $request, Exam $exam, ExamAttemptService $attemptService): JsonResponse
    {
        $result = $attemptService->startOrResume($exam, $request->user());

        return response()->json([
            'attempt' => $result['attempt'],
            'exam' => $this->studentExamPayload($exam),
            'remaining_seconds' => $result['remaining_seconds'],
            'questions' => $result['questions'],
            'answer_slots' => $result['answer_slots'],
            'pdf_available' => $result['pdf_available'],
        ], $result['created'] ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function logIncident(Request $request, ExamAttempt $attempt, ExamAttemptService $attemptService): JsonResponse
    {
        $updatedAttempt = $attemptService->logIncident($attempt, $request->user());

        return response()->json([
            'attempt_id' => $updatedAttempt->id,
            'tab_switch_count' => $updatedAttempt->tab_switch_count,
            'penalty_points' => $updatedAttempt->penalty_points,
            'status' => $updatedAttempt->status,
            'max_tab_switches' => $updatedAttempt->exam->max_tab_switches,
        ]);
    }

    public function savePdfAnswers(Request $request, ExamAttempt $attempt, ExamAttemptService $attemptService): JsonResponse
    {
        $validated = $request->validate([
            'pdf_answers_json' => ['nullable', 'array'],
            'answers' => ['nullable', 'array'],
        ]);

        $answers = $validated['pdf_answers_json'] ?? $validated['answers'] ?? [];
        $updatedAttempt = $attemptService->savePdfAnswers($attempt, $request->user(), $answers);

        return response()->json([
            'attempt_id' => $updatedAttempt->id,
            'pdf_answers_json' => $updatedAttempt->pdf_answers_json ?? [],
            'message' => 'Réponses PDF enregistrées.',
        ]);
    }

    public function submit(SubmitAttemptRequest $request, ExamAttempt $attempt, ExamAttemptService $attemptService): JsonResponse
    {
        $result = $attemptService->submit(
            $attempt,
            $request->user(),
            $request->validated('answers') ?? [],
            $request->validated('pdf_answers_json')
        );

        return response()->json($result);
    }

    /**
     * Build the exam payload visible to a student (never expose the answer key).
     */
    private function studentExamPayload(Exam $exam): array
    {
        $data = $exam->load('subject:id,name,code')->toArray();
        unset($data['answer_key_pdf_name'], $data['answer_key_pdf_path'], $data['subject_pdf_path']);

        return $data;
    }
}
