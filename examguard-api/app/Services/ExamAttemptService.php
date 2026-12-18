<?php

namespace App\Services;

use App\Models\AttemptQuestion;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\StudentAnswer;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ExamAttemptService
{
    public function startOrResume(Exam $exam, User $student): array
    {
        if ($exam->status !== Exam::STATUS_PUBLISHED) {
            $this->abortJson(Response::HTTP_FORBIDDEN, 'Cet examen n\'est pas disponible.');
        }

        if ($exam->starts_at && now()->lt($exam->starts_at)) {
            $this->abortJson(Response::HTTP_FORBIDDEN, 'Cet examen n\'a pas encore commencé.');
        }

        if ($exam->ends_at && now()->gt($exam->ends_at)) {
            $this->abortJson(Response::HTTP_FORBIDDEN, 'La période de cet examen est terminée.');
        }

        $existingAttempt = ExamAttempt::where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->first();

        if ($existingAttempt) {
            if (in_array($existingAttempt->status, [ExamAttempt::STATUS_SUBMITTED, ExamAttempt::STATUS_FLAGGED], true)) {
                $this->abortJson(Response::HTTP_FORBIDDEN, 'Vous avez déjà passé cet examen ou votre tentative a été signalée.');
            }

            $expiresAt = $existingAttempt->started_at->copy()->addMinutes($exam->duration_minutes);
            $remainingSeconds = max(0, (int) now()->diffInSeconds($expiresAt, false));

            return [
                'created' => false,
                'attempt' => $existingAttempt,
                'remaining_seconds' => $remainingSeconds,
                'questions' => $this->loadAttemptQuestions($existingAttempt),
                'answer_slots' => $exam->answer_slots_json ?? [],
                'pdf_available' => $this->hasSubjectPdf($exam),
            ];
        }

        if ($exam->mode === Exam::MODE_PDF) {
            if (! $this->hasSubjectPdf($exam)) {
                $this->abortJson(Response::HTTP_UNPROCESSABLE_ENTITY, 'Le PDF de cette épreuve n\'est pas encore disponible.');
            }
        } elseif (! $exam->questions()->exists()) {
            $this->abortJson(Response::HTTP_UNPROCESSABLE_ENTITY, 'Cet examen ne contient aucune question.');
        }

        $attempt = DB::transaction(function () use ($exam, $student): ExamAttempt {
            $attempt = ExamAttempt::create([
                'exam_id' => $exam->id,
                'student_id' => $student->id,
                'started_at' => now(),
                'tab_switch_count' => 0,
                'penalty_points' => 0.00,
                'status' => ExamAttempt::STATUS_IN_PROGRESS,
            ]);

            if ($exam->mode !== Exam::MODE_PDF) {
                $questionQuery = $exam->questions()->inRandomOrder();
                if ($exam->questions_per_student !== null) {
                    $questionQuery->limit($exam->questions_per_student);
                }

                $selectedQuestions = $questionQuery->get();
                $now = now();
                $rows = [];

                foreach ($selectedQuestions->values() as $index => $question) {
                    $rows[] = [
                        'attempt_id' => $attempt->id,
                        'question_id' => $question->id,
                        'question_order' => $index + 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    AttemptQuestion::insert($rows);
                }
            }

            return $attempt;
        });

        return [
            'created' => true,
            'attempt' => $attempt,
            'remaining_seconds' => $exam->duration_minutes * 60,
            'questions' => $exam->mode === Exam::MODE_PDF ? collect() : $this->loadAttemptQuestions($attempt),
            'answer_slots' => $exam->answer_slots_json ?? [],
            'pdf_available' => $this->hasSubjectPdf($exam),
        ];
    }

    public function logIncident(ExamAttempt $attempt, User $student): ExamAttempt
    {
        if ($attempt->student_id !== $student->id) {
            $this->abortJson(Response::HTTP_FORBIDDEN, 'Cette tentative ne vous appartient pas.');
        }

        return DB::transaction(function () use ($attempt): ExamAttempt {
            /** @var ExamAttempt $lockedAttempt */
            $lockedAttempt = ExamAttempt::whereKey($attempt->id)
                ->with('exam')
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->status !== ExamAttempt::STATUS_IN_PROGRESS) {
                $this->abortJson(Response::HTTP_FORBIDDEN, 'Impossible de signaler un incident sur une tentative terminée.');
            }

            return $lockedAttempt->registerIncident();
        });
    }

    public function savePdfAnswers(ExamAttempt $attempt, User $student, array $answers): ExamAttempt
    {
        if ($attempt->student_id !== $student->id) {
            $this->abortJson(Response::HTTP_FORBIDDEN, 'Cette copie ne vous appartient pas.');
        }

        $attempt->loadMissing('exam');

        if ($attempt->status !== ExamAttempt::STATUS_IN_PROGRESS) {
            $this->abortJson(Response::HTTP_FORBIDDEN, 'Cette tentative n\'est plus active.');
        }

        if ($attempt->exam && $attempt->exam->mode !== Exam::MODE_PDF) {
            $this->abortJson(Response::HTTP_UNPROCESSABLE_ENTITY, 'Cet examen n\'utilise pas de copie PDF.');
        }

        $attempt->pdf_answers_json = $this->normalizePdfAnswers($answers, $attempt->exam);
        $attempt->save();

        return $attempt;
    }

    public function submit(ExamAttempt $attempt, User $student, array $answers, ?array $pdfAnswers = null): array
    {
        if ($attempt->student_id !== $student->id) {
            $this->abortJson(Response::HTTP_FORBIDDEN, 'Cette copie ne vous appartient pas.');
        }

        return DB::transaction(function () use ($attempt, $answers, $pdfAnswers): array {
            /** @var ExamAttempt $lockedAttempt */
            $lockedAttempt = ExamAttempt::whereKey($attempt->id)
                ->with('exam')
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->submitted_at !== null || ! in_array($lockedAttempt->status, [ExamAttempt::STATUS_IN_PROGRESS, ExamAttempt::STATUS_FLAGGED], true)) {
                $this->abortJson(Response::HTTP_FORBIDDEN, 'Cette copie a déjà été soumise.');
            }

            $deadline = $lockedAttempt->started_at
                ->copy()
                ->addMinutes($lockedAttempt->exam->duration_minutes)
                ->addSeconds(15);

            if (now()->gt($deadline)) {
                $this->abortJson(Response::HTTP_FORBIDDEN, 'Le temps imparti pour cet examen est expiré.');
            }

            $isPdfMode = $lockedAttempt->exam && $lockedAttempt->exam->mode === Exam::MODE_PDF;
            $rawScore = 0.0;
            $breakdown = [];

            if ($isPdfMode) {
                if ($pdfAnswers !== null) {
                    $lockedAttempt->pdf_answers_json = $this->normalizePdfAnswers($pdfAnswers, $lockedAttempt->exam);
                }
            } else {
                $allowedQuestionIds = $lockedAttempt->attemptQuestions()
                    ->pluck('question_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $submittedByQuestion = [];
                foreach ($answers as $answer) {
                    $questionId = (int) $answer['question_id'];
                    if (! in_array($questionId, $allowedQuestionIds, true)) {
                        $this->abortJson(Response::HTTP_UNPROCESSABLE_ENTITY, 'Une question soumise n\'appartient pas à cette copie.');
                    }

                    $submittedByQuestion[$questionId] = array_values(array_unique(
                        array_map('intval', $answer['choice_ids'] ?? [])
                    ));
                }

                $questions = $lockedAttempt->questions()->with('choices')->get();
                $questionsById = $questions->keyBy('id');
                $now = now();
                $answerRows = [];

                foreach ($submittedByQuestion as $questionId => $choiceIds) {
                    $validChoiceIds = $questionsById[$questionId]->choices
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    if (array_diff($choiceIds, $validChoiceIds) !== []) {
                        $this->abortJson(Response::HTTP_UNPROCESSABLE_ENTITY, 'Un choix soumis n\'appartient pas à la question correspondante.');
                    }

                    foreach ($choiceIds as $choiceId) {
                        $answerRows[] = [
                            'attempt_id' => $lockedAttempt->id,
                            'question_id' => $questionId,
                            'choice_id' => $choiceId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                $lockedAttempt->studentAnswers()->delete();
                if ($answerRows !== []) {
                    StudentAnswer::insert($answerRows);
                }

                foreach ($questions as $question) {
                    $correctChoiceIds = $question->choices
                        ->where('is_correct', true)
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->sort()
                        ->values()
                        ->all();

                    $selectedChoiceIds = collect($submittedByQuestion[$question->id] ?? [])
                        ->sort()
                        ->values()
                        ->all();

                    $isCorrect = $correctChoiceIds !== [] && $selectedChoiceIds === $correctChoiceIds;
                    $pointsEarned = $isCorrect ? (float) $question->points : 0.0;
                    $rawScore += $pointsEarned;

                    $breakdown[] = [
                        'question_id' => $question->id,
                        'content' => $question->content,
                        'type' => $question->type,
                        'points' => (float) $question->points,
                        'points_earned' => $pointsEarned,
                        'is_correct' => $isCorrect,
                        'selected_choice_ids' => $selectedChoiceIds,
                    ];
                }
            }

            $penaltyPoints = (float) $lockedAttempt->penalty_points;
            $finalScore = max(0.0, round($rawScore - $penaltyPoints, 2));

            $lockedAttempt->score = number_format($finalScore, 2, '.', '');
            $lockedAttempt->submitted_at = now();
            $lockedAttempt->status = $lockedAttempt->status === ExamAttempt::STATUS_FLAGGED
                ? ExamAttempt::STATUS_FLAGGED
                : ExamAttempt::STATUS_SUBMITTED;
            $lockedAttempt->save();

            return [
                'attempt' => $lockedAttempt->fresh(['exam.subject']),
                'raw_score' => round($rawScore, 2),
                'penalty_points' => round($penaltyPoints, 2),
                'final_score' => $finalScore,
                'passed' => $finalScore >= (float) $lockedAttempt->exam->passing_score,
                'questions' => $breakdown,
                'pdf_answers_json' => $lockedAttempt->pdf_answers_json ?? [],
                'mode' => $lockedAttempt->exam->mode,
            ];
        });
    }

    /**
     * @return array<string, string>
     */
    private function normalizePdfAnswers(array $answers, ?Exam $exam): array
    {
        $slots = $exam?->answer_slots_json;
        $allowed = [];
        if (is_array($slots)) {
            foreach ($slots as $slot) {
                if (is_array($slot) && isset($slot['index'])) {
                    $allowed[] = (int) $slot['index'];
                }
            }
        }

        $normalized = [];
        foreach ($answers as $slotIndex => $value) {
            if (! is_string($value) && ! is_numeric($value) && $value !== null) {
                continue;
            }

            $index = (int) $slotIndex;
            if ($allowed !== [] && ! in_array($index, $allowed, true)) {
                continue;
            }

            $normalized[(string) $index] = (string) ($value ?? '');
        }

        ksort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function hasSubjectPdf(Exam $exam): bool
    {
        return ! empty($exam->subject_pdf_path);
    }

    private function loadAttemptQuestions(ExamAttempt $attempt): Collection
    {
        return $attempt->questions()
            ->with('choices')
            ->get()
            ->map(function ($question) {
                return [
                    'id' => $question->id,
                    'exam_id' => $question->exam_id,
                    'content' => $question->content,
                    'type' => $question->type,
                    'points' => $question->points,
                    'question_order' => $question->pivot->question_order,
                    'choices' => $question->choices,
                ];
            });
    }

    private function abortJson(int $status, string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], $status));
    }
}
