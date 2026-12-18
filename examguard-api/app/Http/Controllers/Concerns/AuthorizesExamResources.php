<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Exam;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

trait AuthorizesExamResources
{
    protected function ensureSubjectAccess(User $user, Subject $subject): void
    {
        if ($user->isAdmin()) {
            return;
        }

        if ($subject->teacher_id !== $user->id) {
            throw new HttpResponseException(
                response()->json(['message' => 'Accès refusé à cette matière.'], Response::HTTP_FORBIDDEN)
            );
        }
    }

    protected function ensureExamAccess(User $user, Exam $exam): void
    {
        $exam->loadMissing('subject');
        $this->ensureSubjectAccess($user, $exam->subject);
    }

    protected function exposeCorrectChoices(Exam $exam): Exam
    {
        $exam->loadMissing('questions.choices');

        foreach ($exam->questions as $question) {
            $question->choices->each->makeVisible('is_correct');
        }

        return $exam;
    }
}
