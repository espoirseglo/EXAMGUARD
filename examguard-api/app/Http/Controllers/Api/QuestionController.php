<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthorizesExamResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Question\StoreQuestionRequest;
use App\Http\Requests\Question\UpdateQuestionRequest;
use App\Models\Exam;
use App\Models\Question;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class QuestionController extends Controller
{
    use AuthorizesExamResources;

    public function index(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        $questions = $exam->questions()->with('choices')->get();
        $questions->each(fn (Question $question) => $question->choices->each->makeVisible('is_correct'));

        return response()->json($questions);
    }

    public function store(StoreQuestionRequest $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);
        $validated = $request->validated();

        $question = DB::transaction(function () use ($exam, $validated): Question {
            $question = $exam->questions()->create([
                'content' => $validated['content'],
                'type' => $validated['type'],
                'points' => $validated['points'] ?? 1.00,
            ]);

            $question->choices()->createMany($validated['choices']);

            return $question->load('choices');
        });

        $question->choices->each->makeVisible('is_correct');

        return response()->json($question, Response::HTTP_CREATED);
    }

    public function update(UpdateQuestionRequest $request, Question $question): JsonResponse
    {
        $question->loadMissing('exam');
        $this->ensureExamAccess($request->user(), $question->exam);

        $validated = $request->validated();

        $updated = DB::transaction(function () use ($question, $validated): Question {
            $question->update([
                'content' => $validated['content'] ?? $question->content,
                'type' => $validated['type'] ?? $question->type,
                'points' => $validated['points'] ?? $question->points,
            ]);

            if (array_key_exists('choices', $validated)) {
                $question->choices()->delete();
                $question->choices()->createMany($validated['choices']);
            }

            return $question->fresh('choices');
        });

        $updated->choices->each->makeVisible('is_correct');

        return response()->json($updated);
    }

    public function destroy(Request $request, Question $question): JsonResponse
    {
        $question->loadMissing('exam');
        $this->ensureExamAccess($request->user(), $question->exam);

        $question->delete();

        return response()->json([
            'message' => 'Question supprimée avec succès.',
        ]);
    }
}
