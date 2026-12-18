<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthorizesExamResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Exam\StoreExamRequest;
use App\Http\Requests\Exam\UpdateExamRequest;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamDocument;
use App\Models\Subject;
use App\Services\PdfExamScannerService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExamController extends Controller
{
    use AuthorizesExamResources;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Exam::query()
            ->with(['subject:id,name,code,teacher_id', 'documents'])
            ->withCount(['questions', 'attempts'])
            ->latest();

        if (! $user->isAdmin()) {
            $query->whereHas('subject', fn ($q) => $q->where('teacher_id', $user->id));
        }

        return response()->json($query->get());
    }

    public function store(StoreExamRequest $request, PdfExamScannerService $scanner): JsonResponse
    {
        $validated = $request->validated();
        $subject = Subject::findOrFail($validated['subject_id']);

        $this->ensureSubjectAccess($request->user(), $subject);

        $hasSubjectPdf = $request->hasFile('subject_pdf');
        $mode = $hasSubjectPdf
            ? Exam::MODE_PDF
            : ($validated['mode'] ?? Exam::MODE_QUESTIONS);

        $exam = Exam::create([
            'subject_id' => $subject->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'duration_minutes' => $validated['duration_minutes'],
            'questions_per_student' => $validated['questions_per_student'] ?? null,
            'passing_score' => $validated['passing_score'] ?? 10.00,
            'max_tab_switches' => $validated['max_tab_switches'] ?? 2,
            'status' => $validated['status'] ?? Exam::STATUS_DRAFT,
            'mode' => $mode,
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
        ]);

        if ($hasSubjectPdf) {
            $this->storeSubjectPdf($exam, $request->file('subject_pdf'), $scanner);
        }

        if ($request->hasFile('answer_key_pdf')) {
            $this->storeAnswerKeyPdf($exam, $request->file('answer_key_pdf'));
        }

        if ($request->hasFile('document')) {
            $this->storeDocument($request, $exam, $request->file('document'));
        }

        $exam = $exam->fresh(['subject:id,name,code,teacher_id', 'documents']);
        $exam->loadCount(['questions', 'attempts']);

        return response()->json($exam, Response::HTTP_CREATED);
    }

    public function uploadPdf(Request $request, Exam $exam, PdfExamScannerService $scanner): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        $request->validate([
            'subject_pdf' => ['required', 'file', 'mimes:pdf', 'max:20480'],
            'answer_key_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ], [
            'subject_pdf.required' => 'Veuillez sélectionner le PDF de l\'épreuve.',
            'subject_pdf.mimes' => 'Le PDF de l\'épreuve doit être au format PDF.',
            'subject_pdf.max' => 'Le PDF de l\'épreuve ne doit pas dépasser 20 Mo.',
            'answer_key_pdf.mimes' => 'Le PDF des réponses doit être au format PDF.',
            'answer_key_pdf.max' => 'Le PDF des réponses ne doit pas dépasser 20 Mo.',
        ]);

        $this->storeSubjectPdf($exam, $request->file('subject_pdf'), $scanner);

        if ($request->hasFile('answer_key_pdf')) {
            $this->storeAnswerKeyPdf($exam, $request->file('answer_key_pdf'));
        }

        $fresh = $exam->fresh(['subject:id,name,code,teacher_id', 'documents']);
        $fresh->loadCount(['questions', 'attempts']);

        return response()->json([
            'message' => 'PDF de l\'épreuve analysé et importé avec succès.',
            'exam' => $fresh,
            'scan' => [
                'page_count' => $fresh->subject_page_count,
                'detected_questions_count' => $fresh->detected_questions_count,
                'answer_slots' => $fresh->answer_slots_json ?? [],
            ],
        ]);
    }

    public function subjectPdf(Request $request, Exam $exam): \Symfony\Component\HttpFoundation\Response
    {
        $user = $request->user();

        if ($user->isStudent()) {
            if ($exam->status !== Exam::STATUS_PUBLISHED) {
                throw new HttpResponseException(
                    response()->json(['message' => 'Cet examen n\'est pas disponible.'], Response::HTTP_FORBIDDEN)
                );
            }

            $hasActiveAttempt = $exam->attempts()
                ->where('student_id', $user->id)
                ->where('status', ExamAttempt::STATUS_IN_PROGRESS)
                ->exists();

            if (! $hasActiveAttempt) {
                throw new HttpResponseException(
                    response()->json(['message' => 'Accès refusé au sujet de cette épreuve.'], Response::HTTP_FORBIDDEN)
                );
            }
        } else {
            $this->ensureExamAccess($user, $exam);
        }

        $disk = Storage::disk('local');

        if (! $exam->subject_pdf_path || ! $disk->exists($exam->subject_pdf_path)) {
            throw new HttpResponseException(
                response()->json(['message' => 'PDF de l\'épreuve introuvable.'], Response::HTTP_NOT_FOUND)
            );
        }

        $filename = $exam->subject_pdf_name ?: 'epreuve.pdf';
        $filename = str_replace(['"', "\r", "\n"], '', $filename);

        return response()->file($disk->path($exam->subject_pdf_path), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    public function documents(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        return response()->json($exam->documents()->latest()->get());
    }

    public function uploadDocument(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        $request->validate([
            'document' => ['required', 'file', 'mimes:pdf', 'max:20480'],
        ], [
            'document.required' => 'Veuillez sélectionner un fichier PDF.',
            'document.mimes' => 'Le fichier importé doit être au format PDF.',
            'document.max' => 'Le fichier PDF ne doit pas dépasser 20 Mo.',
        ]);

        $document = $this->storeDocument($request, $exam, $request->file('document'));

        return response()->json($document, Response::HTTP_CREATED);
    }

    public function downloadDocument(Request $request, ExamDocument $document): StreamedResponse
    {
        $document->loadMissing('exam.subject');
        $user = $request->user();

        if ($user->isStudent()) {
            $hasComposed = $document->exam->attempts()
                ->where('student_id', $user->id)
                ->whereIn('status', [ExamAttempt::STATUS_SUBMITTED, ExamAttempt::STATUS_FLAGGED])
                ->exists();

            if (! $hasComposed) {
                throw new HttpResponseException(
                    response()->json(['message' => 'Accès refusé à ce document.'], Response::HTTP_FORBIDDEN)
                );
            }
        } else {
            $this->ensureExamAccess($user, $document->exam);
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($document->file_path)) {
            throw new HttpResponseException(
                response()->json(['message' => 'Document introuvable.'], Response::HTTP_NOT_FOUND)
            );
        }

        return $disk->download($document->file_path, $document->original_name);
    }

    public function destroyDocument(Request $request, ExamDocument $document): JsonResponse
    {
        $document->loadMissing('exam.subject');
        $this->ensureExamAccess($request->user(), $document->exam);

        Storage::disk('local')->delete($document->file_path);
        $document->delete();

        return response()->json([
            'message' => 'Document supprimé avec succès.',
        ]);
    }

    protected function storeDocument(Request $request, Exam $exam, UploadedFile $file): ExamDocument
    {
        $path = $file->store("exam-documents/{$exam->id}", 'local');

        return $exam->documents()->create([
            'uploaded_by' => $request->user()->id,
            'original_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_size' => $file->getSize() ?: 0,
        ]);
    }

    protected function storeSubjectPdf(Exam $exam, UploadedFile $file, PdfExamScannerService $scanner): void
    {
        $disk = Storage::disk('local');

        if ($exam->subject_pdf_path) {
            $disk->delete($exam->subject_pdf_path);
        }

        $path = $file->store("exam-pdfs/{$exam->id}", 'local');
        $scan = $scanner->scan($disk->path($path));

        $exam->update([
            'mode' => Exam::MODE_PDF,
            'subject_pdf_path' => $path,
            'subject_pdf_name' => $file->getClientOriginalName(),
            'subject_pdf_size' => $file->getSize() ?: 0,
            'subject_page_count' => $scan['page_count'],
            'detected_questions_count' => $scan['detected_questions_count'],
            'answer_slots_json' => $scan['answer_slots'],
        ]);
    }

    protected function storeAnswerKeyPdf(Exam $exam, UploadedFile $file): void
    {
        $disk = Storage::disk('local');

        if ($exam->answer_key_pdf_path) {
            $disk->delete($exam->answer_key_pdf_path);
        }

        $path = $file->store("exam-pdfs/{$exam->id}", 'local');

        $exam->update([
            'answer_key_pdf_path' => $path,
            'answer_key_pdf_name' => $file->getClientOriginalName(),
        ]);
    }

    public function show(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        $exam->load(['subject:id,name,code,teacher_id', 'questions.choices', 'documents']);
        $this->exposeCorrectChoices($exam);

        return response()->json($exam);
    }

    public function update(UpdateExamRequest $request, Exam $exam): JsonResponse
    {
        $user = $request->user();
        $this->ensureExamAccess($user, $exam);

        $validated = $request->validated();

        if (isset($validated['subject_id']) && (int) $validated['subject_id'] !== $exam->subject_id) {
            $newSubject = Subject::findOrFail($validated['subject_id']);
            $this->ensureSubjectAccess($user, $newSubject);
        }

        $exam->update($validated);

        return response()->json($exam->fresh('subject:id,name,code,teacher_id'));
    }

    public function destroy(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        $disk = Storage::disk('local');
        foreach ($exam->documents as $document) {
            $disk->delete($document->file_path);
        }
        if ($exam->subject_pdf_path) {
            $disk->delete($exam->subject_pdf_path);
        }
        if ($exam->answer_key_pdf_path) {
            $disk->delete($exam->answer_key_pdf_path);
        }

        $exam->delete();

        return response()->json([
            'message' => 'Examen supprimé avec succès.',
        ]);
    }

    public function publish(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        if ($exam->mode === Exam::MODE_PDF && ! $exam->subject_pdf_path) {
            return response()->json([
                'message' => 'Importez le PDF de l\'épreuve avant de publier.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $exam->update(['status' => Exam::STATUS_PUBLISHED]);

        return response()->json([
            'message' => 'Examen publié avec succès.',
            'exam' => $exam->fresh(),
        ]);
    }

    public function close(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        $exam->update(['status' => Exam::STATUS_CLOSED]);

        return response()->json([
            'message' => 'Examen clôturé avec succès.',
            'exam' => $exam->fresh(),
        ]);
    }

    public function results(Request $request, Exam $exam): JsonResponse
    {
        $this->ensureExamAccess($request->user(), $exam);

        $attempts = $exam->attempts()
            ->with('student:id,name,email,matricule')
            ->orderByDesc('started_at')
            ->get([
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
            ]);

        return response()->json([
            'exam' => $exam->only(['id', 'title', 'passing_score', 'max_tab_switches', 'status', 'mode']),
            'attempts' => $attempts,
        ]);
    }
}
