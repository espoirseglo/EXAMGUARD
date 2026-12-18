<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Requests\Subject\StoreSubjectRequest;
use App\Http\Requests\Subject\UpdateSubjectRequest;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Subject;
use App\Models\User;
use App\Services\SubjectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AdminController extends Controller
{
    public function dashboard(): JsonResponse
    {
        $roleCounts = User::query()
            ->select('role', DB::raw('COUNT(*) as total'))
            ->groupBy('role')
            ->pluck('total', 'role');

        $teachers = User::query()
            ->where('role', User::ROLE_TEACHER)
            ->latest()
            ->get();
        $students = User::query()
            ->where('role', User::ROLE_STUDENT)
            ->latest()
            ->get();
        $composingStudentIds = ExamAttempt::query()
            ->where('status', ExamAttempt::STATUS_IN_PROGRESS)
            ->distinct()
            ->pluck('student_id');
        $students->each(function (User $student) use ($composingStudentIds): void {
            $student->setAttribute('is_composing', $composingStudentIds->contains($student->id));
        });
        $subjects = Subject::query()
            ->with('teacher:id,name,email')
            ->withCount('exams')
            ->latest()
            ->get();

        $flaggedAttempts = ExamAttempt::query()
            ->where('status', ExamAttempt::STATUS_FLAGGED)
            ->with([
                'student:id,name,email,matricule',
                'exam:id,subject_id,title,max_tab_switches',
                'exam.subject:id,name,code',
            ])
            ->latest()
            ->get();

        return response()->json([
            'stats' => [
                'users_by_role' => [
                    'admin' => (int) ($roleCounts[User::ROLE_ADMIN] ?? 0),
                    'teacher' => (int) ($roleCounts[User::ROLE_TEACHER] ?? 0),
                    'student' => (int) ($roleCounts[User::ROLE_STUDENT] ?? 0),
                    'total' => $teachers->count() + $students->count(),
                ],
                'subjects_count' => $subjects->count(),
                'exams_count' => Exam::count(),
                'flagged_attempts_count' => $flaggedAttempts->count(),
            ],
            'users' => $teachers->concat($students)->values(),
            'teachers' => $teachers,
            'students' => $students,
            'subjects' => $subjects,
            'flagged_attempts' => $flaggedAttempts,
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $query = User::query()
            ->whereIn('role', [User::ROLE_TEACHER, User::ROLE_STUDENT])
            ->latest();

        if ($request->filled('role')) {
            $query->where('role', $request->string('role')->toString());
        }

        return response()->json($query->get());
    }

    public function storeUser(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = DB::transaction(function () use ($validated): array {
            if ($validated['role'] === User::ROLE_ADMIN && User::where('role', User::ROLE_ADMIN)->lockForUpdate()->exists()) {
                return [
                    'error' => response()->json([
                        'message' => 'Le compte administrateur est déjà configuré et verrouillé.',
                    ], Response::HTTP_FORBIDDEN),
                ];
            }

            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'role' => $validated['role'],
                'matricule' => $validated['role'] === User::ROLE_STUDENT ? $validated['matricule'] : null,
            ]);

            return ['user' => $user];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return response()->json($result['user'], Response::HTTP_CREATED);
    }

    public function updateUser(UpdateUserRequest $request, User $user): JsonResponse
    {
        $validated = $request->validated();

        $result = DB::transaction(function () use ($validated, $user): array {
            $newRole = $validated['role'] ?? $user->role;

            if ($newRole === User::ROLE_ADMIN && $user->role !== User::ROLE_ADMIN) {
                if (User::where('role', User::ROLE_ADMIN)->lockForUpdate()->exists()) {
                    return [
                        'error' => response()->json([
                            'message' => 'Le compte administrateur est déjà configuré et verrouillé.',
                        ], Response::HTTP_FORBIDDEN),
                    ];
                }
            }

            if ($user->role === User::ROLE_ADMIN && $newRole !== User::ROLE_ADMIN) {
                return [
                    'error' => response()->json([
                        'message' => 'Impossible de rétrograder le compte administrateur principal.',
                    ], Response::HTTP_FORBIDDEN),
                ];
            }

            $payload = [
                'name' => $validated['name'] ?? $user->name,
                'email' => $validated['email'] ?? $user->email,
                'role' => $newRole,
                'matricule' => $newRole === User::ROLE_STUDENT
                    ? ($validated['matricule'] ?? $user->matricule)
                    : null,
            ];

            if (! empty($validated['password'])) {
                $payload['password'] = $validated['password'];
            }

            $user->update($payload);

            return ['user' => $user->fresh()];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return response()->json($result['user']);
    }

    public function destroyUser(Request $request, User $user): JsonResponse
    {
        if ($request->user()->id === $user->id) {
            return response()->json([
                'message' => 'Vous ne pouvez pas supprimer votre propre compte administrateur.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($user->role === User::ROLE_ADMIN) {
            return response()->json([
                'message' => 'Le compte administrateur ne peut pas être supprimé.',
            ], Response::HTTP_FORBIDDEN);
        }

        $user->delete();

        return response()->json([
            'message' => 'Utilisateur supprimé avec succès.',
        ]);
    }

    public function subjects(): JsonResponse
    {
        $subjects = Subject::query()
            ->with('teacher:id,name,email')
            ->withCount('exams')
            ->latest()
            ->get();

        return response()->json($subjects);
    }

    public function storeSubject(StoreSubjectRequest $request, SubjectService $subjectService): JsonResponse
    {
        $validated = $request->validated();

        $subject = $subjectService->create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'teacher_id' => $validated['teacher_id'],
        ]);

        return response()->json(
            $subject->load('teacher:id,name,email')->loadCount('exams'),
            Response::HTTP_CREATED
        );
    }

    public function updateSubject(UpdateSubjectRequest $request, Subject $subject): JsonResponse
    {
        $validated = $request->validated();

        $subject->update($validated);

        return response()->json(
            $subject->fresh()->load('teacher:id,name,email')->loadCount('exams')
        );
    }

    public function destroySubject(Subject $subject): JsonResponse
    {
        $subject->delete();

        return response()->json([
            'message' => 'Matière supprimée avec succès.',
        ]);
    }
}
