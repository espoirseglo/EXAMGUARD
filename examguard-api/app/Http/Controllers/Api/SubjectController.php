<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthorizesExamResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subject\StoreSubjectRequest;
use App\Http\Requests\Subject\UpdateSubjectRequest;
use App\Models\Subject;
use App\Services\SubjectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SubjectController extends Controller
{
    use AuthorizesExamResources;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Subject::query()
            ->with('teacher:id,name,email')
            ->withCount('exams')
            ->latest();

        if (! $user->isAdmin()) {
            $query->where('teacher_id', $user->id);
        }

        return response()->json($query->get());
    }

    public function store(StoreSubjectRequest $request, SubjectService $subjectService): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $teacherId = $user->isAdmin()
            ? $validated['teacher_id']
            : $user->id;

        $subject = $subjectService->create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'teacher_id' => $teacherId,
        ]);

        return response()->json($subject->load('teacher:id,name,email'), Response::HTTP_CREATED);
    }

    public function show(Request $request, Subject $subject): JsonResponse
    {
        $this->ensureSubjectAccess($request->user(), $subject);

        return response()->json(
            $subject->load(['teacher:id,name,email', 'exams'])
        );
    }

    public function update(UpdateSubjectRequest $request, Subject $subject): JsonResponse
    {
        $user = $request->user();
        $this->ensureSubjectAccess($user, $subject);

        $validated = $request->validated();

        if (! $user->isAdmin()) {
            unset($validated['teacher_id']);
        }

        $subject->update($validated);

        return response()->json($subject->fresh('teacher:id,name,email'));
    }

    public function destroy(Request $request, Subject $subject): JsonResponse
    {
        $this->ensureSubjectAccess($request->user(), $subject);

        $subject->delete();

        return response()->json([
            'message' => 'Matière supprimée avec succès.',
        ]);
    }
}
