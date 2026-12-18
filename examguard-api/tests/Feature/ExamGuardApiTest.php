<?php

namespace Tests\Feature;

use App\Models\Choice;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExamGuardApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_starts_empty_and_admin_bootstrap_locks_after_first_admin(): void
    {
        $this->assertDatabaseCount('users', 0);

        $this->getJson('/api/auth/admin-available')
            ->assertOk()
            ->assertExactJson(['admin_available' => true]);

        $firstAdmin = $this->postJson('/api/auth/register', [
            'name' => 'Super Admin',
            'email' => 'admin@examguard.test',
            'password' => 'secret1234',
            'role' => 'admin',
        ]);

        $firstAdmin->assertCreated()
            ->assertJsonPath('user.role', 'admin')
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role']]);

        $this->getJson('/api/auth/admin-available')
            ->assertOk()
            ->assertExactJson(['admin_available' => false]);

        $secondAdmin = $this->postJson('/api/auth/register', [
            'name' => 'Rogue Admin',
            'email' => 'rogue@examguard.test',
            'password' => 'secret1234',
            'role' => 'admin',
        ]);

        $secondAdmin->assertForbidden();
    }

    public function test_matricule_is_required_only_for_students_and_token_auth_lifecycle_works(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Student Without Matricule',
            'email' => 'student1@examguard.test',
            'password' => 'secret1234',
            'role' => 'student',
        ])->assertStatus(422)->assertJsonValidationErrors('matricule');

        $teacherRes = $this->postJson('/api/auth/register', [
            'name' => 'Prof Dupont',
            'email' => 'teacher@examguard.test',
            'password' => 'secret1234',
            'role' => 'teacher',
        ])->assertCreated();

        $teacherToken = $teacherRes->json('token');

        $this->withToken($teacherToken)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('email', 'teacher@examguard.test');

        $this->withToken($teacherToken)
            ->postJson('/api/auth/logout')
            ->assertOk();

        // Ensure the revoked token no longer authenticates
        $this->app['auth']->forgetGuards();
        $this->withToken($teacherToken)
            ->getJson('/api/user')
            ->assertUnauthorized();

        $loginRes = $this->postJson('/api/auth/login', [
            'email' => 'teacher@examguard.test',
            'password' => 'secret1234',
        ])->assertOk();

        $this->assertNotEmpty($loginRes->json('token'));
    }

    public function test_role_middleware_enforces_strict_access_boundaries(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student', 'matricule' => 'ETU-001']);

        $adminToken = $admin->createToken('test')->plainTextToken;
        $teacherToken = $teacher->createToken('test')->plainTextToken;
        $studentToken = $student->createToken('test')->plainTextToken;

        $this->withToken($teacherToken)->getJson('/api/admin/dashboard')->assertForbidden();
        $this->withToken($studentToken)->getJson('/api/admin/dashboard')->assertForbidden();
        $this->withToken($studentToken)->getJson('/api/subjects')->assertForbidden();
        $this->withToken($teacherToken)->getJson('/api/student/exams')->assertForbidden();

        $this->withToken($adminToken)->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('stats.users_by_role.admin', 1)
            ->assertJsonPath('stats.users_by_role.teacher', 1)
            ->assertJsonPath('stats.users_by_role.student', 1)
            ->assertJsonCount(2, 'users')
            ->assertJsonCount(1, 'teachers')
            ->assertJsonCount(1, 'students')
            ->assertJsonMissing(['email' => $admin->email]);
    }

    public function test_admin_dashboard_lists_only_teachers_and_students_with_composition_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $composingStudent = User::factory()->create([
            'role' => 'student',
            'matricule' => 'ETU-101',
        ]);
        $absentStudent = User::factory()->create([
            'role' => 'student',
            'matricule' => 'ETU-102',
        ]);

        $subject = Subject::create(['name' => 'Mathématiques', 'teacher_id' => $teacher->id]);
        $exam = Exam::create([
            'subject_id' => $subject->id,
            'title' => 'Examen de mathématiques',
            'duration_minutes' => 60,
            'status' => Exam::STATUS_PUBLISHED,
        ]);
        ExamAttempt::create([
            'exam_id' => $exam->id,
            'student_id' => $composingStudent->id,
            'started_at' => now(),
            'status' => ExamAttempt::STATUS_IN_PROGRESS,
        ]);

        $adminToken = $admin->createToken('test')->plainTextToken;
        $this->withToken($adminToken)
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonCount(1, 'teachers')
            ->assertJsonPath('teachers.0.id', $teacher->id)
            ->assertJsonCount(2, 'students')
            ->assertJsonFragment(['id' => $composingStudent->id, 'is_composing' => true])
            ->assertJsonFragment(['id' => $absentStudent->id, 'is_composing' => false])
            ->assertJsonMissing(['email' => $admin->email]);

        $this->withToken($adminToken)
            ->getJson('/api/admin/users?role=admin')
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_subject_auto_code_generation_and_teacher_ownership(): void
    {
        $teacherA = User::factory()->create(['role' => 'teacher']);
        $teacherB = User::factory()->create(['role' => 'teacher']);

        $tokenA = $teacherA->createToken('test')->plainTextToken;
        $tokenB = $teacherB->createToken('test')->plainTextToken;

        $sub1 = $this->withToken($tokenA)
            ->postJson('/api/subjects', ['name' => 'Informatique'])
            ->assertCreated()
            ->assertJsonPath('code', 'INF-001');

        $this->withToken($tokenA)
            ->postJson('/api/subjects', ['name' => 'Mathématiques'])
            ->assertCreated()
            ->assertJsonPath('code', 'MAT-002');

        $this->withToken($tokenB)
            ->postJson('/api/subjects', ['name' => 'Électronique'])
            ->assertCreated()
            ->assertJsonPath('code', 'ELE-003');

        // Teacher B cannot access or delete Teacher A's subject
        $subjectAId = $sub1->json('id');
        $this->withToken($tokenB)->getJson("/api/subjects/{$subjectAId}")->assertForbidden();
        $this->withToken($tokenB)->deleteJson("/api/subjects/{$subjectAId}")->assertForbidden();
    }

    public function test_full_exam_workflow_anti_cheat_isolation_and_grading(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student', 'matricule' => 'MAT-2026-01']);

        $teacherToken = $teacher->createToken('teacher')->plainTextToken;
        $studentToken = $student->createToken('student')->plainTextToken;

        $subject = Subject::create(['name' => 'Algorithmique', 'teacher_id' => $teacher->id]);

        $examRes = $this->withToken($teacherToken)->postJson('/api/exams', [
            'subject_id' => $subject->id,
            'title' => 'Examen Final Algo',
            'duration_minutes' => 30,
            'questions_per_student' => 2,
            'passing_score' => 3.00,
            'max_tab_switches' => 2,
        ])->assertCreated();

        $examId = $examRes->json('id');

        // Add 3 questions (student will receive 2 randomly frozen)
        $q1 = $this->withToken($teacherToken)->postJson("/api/exams/{$examId}/questions", [
            'content' => 'Complexité recherche binaire ?',
            'type' => 'single_choice',
            'points' => 2.00,
            'choices' => [
                ['content' => 'O(log n)', 'is_correct' => true],
                ['content' => 'O(n^2)', 'is_correct' => false],
            ],
        ])->assertCreated();

        $q2 = $this->withToken($teacherToken)->postJson("/api/exams/{$examId}/questions", [
            'content' => 'Structures LIFO ou FIFO ?',
            'type' => 'multiple_choice',
            'points' => 4.00,
            'choices' => [
                ['content' => 'Pile (LIFO)', 'is_correct' => true],
                ['content' => 'File (FIFO)', 'is_correct' => true],
                ['content' => 'Graphe', 'is_correct' => false],
            ],
        ])->assertCreated();

        $q3 = $this->withToken($teacherToken)->postJson("/api/exams/{$examId}/questions", [
            'content' => 'Un arbre est connexe et acyclique.',
            'type' => 'boolean',
            'points' => 2.00,
            'choices' => [
                ['content' => 'Vrai', 'is_correct' => true],
                ['content' => 'Faux', 'is_correct' => false],
            ],
        ])->assertCreated();

        // Teacher sees is_correct
        $this->withToken($teacherToken)
            ->getJson("/api/exams/{$examId}")
            ->assertOk()
            ->assertJsonStructure(['questions' => [['choices' => [['is_correct']]]]]);

        // Draft exam cannot be started by student
        $this->withToken($studentToken)->postJson("/api/exams/{$examId}/start")->assertForbidden();

        // Publish exam
        $this->withToken($teacherToken)->postJson("/api/exams/{$examId}/publish")->assertOk();

        // Student lists published exams
        $this->withToken($studentToken)
            ->getJson('/api/student/exams')
            ->assertOk()
            ->assertJsonCount(1);

        // Student starts exam
        $startRes = $this->withToken($studentToken)
            ->postJson("/api/exams/{$examId}/start")
            ->assertCreated();

        $attemptId = $startRes->json('attempt.id');
        $drawnQuestions = $startRes->json('questions');
        $this->assertCount(2, $drawnQuestions);

        // Ensure is_correct NEVER leaks to student
        foreach ($drawnQuestions as $q) {
            foreach ($q['choices'] as $choice) {
                $this->assertArrayNotHasKey('is_correct', $choice);
            }
        }

        // Resuming returns the exact same frozen questions
        $resumeRes = $this->withToken($studentToken)
            ->postJson("/api/exams/{$examId}/start")
            ->assertOk();
        $this->assertEquals(
            array_column($drawnQuestions, 'id'),
            array_column($resumeRes->json('questions'), 'id')
        );

        // Log 1 incident -> penalty 1.00, still in_progress (max_tab_switches = 2)
        $this->withToken($studentToken)
            ->postJson("/api/attempts/{$attemptId}/log-incident")
            ->assertOk()
            ->assertJsonPath('tab_switch_count', 1)
            ->assertJsonPath('status', 'in_progress');

        // Build 100% correct answers for the 2 drawn questions
        $answers = [];
        $expectedRaw = 0.0;
        foreach ($drawnQuestions as $q) {
            $correctIds = Choice::where('question_id', $q['id'])
                ->where('is_correct', true)
                ->pluck('id')
                ->all();
            $answers[] = [
                'question_id' => $q['id'],
                'choice_ids' => $correctIds,
            ];
            $expectedRaw += (float) $q['points'];
        }

        $submitRes = $this->withToken($studentToken)
            ->postJson("/api/attempts/{$attemptId}/submit", ['answers' => $answers])
            ->assertOk();

        $expectedFinal = max(0.0, $expectedRaw - 1.0);
        $this->assertEquals($expectedRaw, $submitRes->json('raw_score'));
        $this->assertEquals(1.0, $submitRes->json('penalty_points'));
        $this->assertEquals($expectedFinal, $submitRes->json('final_score'));

        // Cannot re-start after submission
        $this->withToken($studentToken)
            ->postJson("/api/exams/{$examId}/start")
            ->assertForbidden();

        // Teacher can inspect results & incidents
        $this->withToken($teacherToken)
            ->getJson("/api/exams/{$examId}/results")
            ->assertOk()
            ->assertJsonPath('attempts.0.tab_switch_count', 1)
            ->assertJsonPath('attempts.0.status', 'submitted');
    }

    public function test_anti_cheat_flags_attempt_when_exceeding_max_tab_switches_and_enforces_timer_grace(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student', 'matricule' => 'ETU-999']);
        $student2 = User::factory()->create(['role' => 'student', 'matricule' => 'ETU-998']);

        $subject = Subject::create(['name' => 'Réseaux', 'teacher_id' => $teacher->id]);
        $exam = Exam::create([
            'subject_id' => $subject->id,
            'title' => 'Contrôle Réseaux',
            'duration_minutes' => 10,
            'max_tab_switches' => 1,
            'status' => Exam::STATUS_PUBLISHED,
        ]);

        $question = Question::create([
            'exam_id' => $exam->id,
            'content' => 'Port HTTP ?',
            'type' => 'single_choice',
            'points' => 1.00,
        ]);
        $c1 = Choice::create(['question_id' => $question->id, 'content' => '80', 'is_correct' => true]);
        Choice::create(['question_id' => $question->id, 'content' => '22', 'is_correct' => false]);

        $token1 = $student->createToken('s1')->plainTextToken;
        $attemptId1 = $this->withToken($token1)->postJson("/api/exams/{$exam->id}/start")->json('attempt.id');

        // 1st switch: allowed (<= 1)
        $this->withToken($token1)->postJson("/api/attempts/{$attemptId1}/log-incident")
            ->assertOk()
            ->assertJsonPath('status', 'in_progress');

        // 2nd switch: exceeds max_tab_switches (2 > 1) -> flagged!
        $this->withToken($token1)->postJson("/api/attempts/{$attemptId1}/log-incident")
            ->assertOk()
            ->assertJsonPath('tab_switch_count', 2)
            ->assertJsonPath('status', 'flagged');

        // Floor at 0.00 when penalty (2.00) > raw score (1.00)
        $this->withToken($token1)->postJson("/api/attempts/{$attemptId1}/submit", [
            'answers' => [['question_id' => $question->id, 'choice_ids' => [$c1->id]]],
        ])->assertOk()
            ->assertJsonPath('final_score', 0)
            ->assertJsonPath('attempt.status', 'flagged');

        // Student 2: verify 15s grace period & rejection after deadline
        $token2 = $student2->createToken('s2')->plainTextToken;
        $attemptId2 = $this->withToken($token2)->postJson("/api/exams/{$exam->id}/start")->json('attempt.id');

        $attempt2 = ExamAttempt::findOrFail($attemptId2);
        Carbon::setTestNow($attempt2->started_at->copy()->addMinutes(10)->addSeconds(20));

        $this->withToken($token2)->postJson("/api/attempts/{$attemptId2}/submit", [
            'answers' => [['question_id' => $question->id, 'choice_ids' => [$c1->id]]],
        ])->assertForbidden();

        Carbon::setTestNow();
    }

    public function test_pdf_exam_upload_scan_secure_access_answers_and_submit_with_penalty(): void
    {
        Storage::fake('local');

        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student', 'matricule' => 'PDF-001']);
        $otherStudent = User::factory()->create(['role' => 'student', 'matricule' => 'PDF-002']);

        $teacherToken = $teacher->createToken('teacher')->plainTextToken;
        $studentToken = $student->createToken('student')->plainTextToken;
        $otherToken = $otherStudent->createToken('other')->plainTextToken;

        $subject = Subject::create(['name' => 'Droit', 'teacher_id' => $teacher->id]);

        $pdfContent = "%PDF-1.4\n"
            ."1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            ."2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
            ."3 0 obj << /Type /Page /Parent 2 0 R /Contents 4 0 R >> endobj\n"
            ."4 0 obj << /Length 120 >> stream\n"
            ."BT /F1 12 Tf (Question 1) Tj (Question 2) Tj (Question 3) Tj ET\n"
            ."endstream endobj\n"
            ."trailer << /Root 1 0 R >>\n%%EOF";

        $subjectPdfPath = tempnam(sys_get_temp_dir(), 'examguard_subject_');
        file_put_contents($subjectPdfPath, $pdfContent);
        $subjectPdf = new UploadedFile($subjectPdfPath, 'sujet-examen.pdf', 'application/pdf', null, true);

        $keyPdfPath = tempnam(sys_get_temp_dir(), 'examguard_key_');
        file_put_contents($keyPdfPath, $pdfContent);
        $keyPdf = new UploadedFile($keyPdfPath, 'corrige.pdf', 'application/pdf', null, true);

        $examRes = $this->withToken($teacherToken)->post('/api/exams', [
            'subject_id' => $subject->id,
            'title' => 'Épreuve PDF Droit',
            'duration_minutes' => 30,
            'passing_score' => 10,
            'max_tab_switches' => 2,
            'subject_pdf' => $subjectPdf,
            'answer_key_pdf' => $keyPdf,
        ], ['Accept' => 'application/json']);

        $examRes->assertCreated()
            ->assertJsonPath('mode', 'pdf')
            ->assertJsonPath('subject_page_count', 1)
            ->assertJsonPath('detected_questions_count', 3)
            ->assertJsonPath('subject_pdf_name', 'sujet-examen.pdf')
            ->assertJsonPath('answer_key_pdf_name', 'corrige.pdf')
            ->assertJsonCount(3, 'answer_slots_json')
            ->assertJsonStructure(['answer_slots_json' => [['index', 'label', 'suggested_lines', 'prompt_hint']]]);

        $examId = $examRes->json('id');

        // Replace PDF via dedicated endpoint
        $newPdfPath = tempnam(sys_get_temp_dir(), 'examguard_subject2_');
        file_put_contents($newPdfPath, $pdfContent);
        $newPdf = new UploadedFile($newPdfPath, 'sujet-v2.pdf', 'application/pdf', null, true);
        $this->withToken($teacherToken)->post("/api/exams/{$examId}/pdf", [
            'subject_pdf' => $newPdf,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('exam.subject_pdf_name', 'sujet-v2.pdf')
            ->assertJsonPath('scan.detected_questions_count', 3);

        $this->withToken($teacherToken)->postJson("/api/exams/{$examId}/publish")->assertOk();

        // Student sees slots but never the answer key
        $list = $this->withToken($studentToken)->getJson('/api/student/exams')->assertOk();
        $list->assertJsonPath('0.mode', 'pdf')
            ->assertJsonPath('0.detected_questions_count', 3)
            ->assertJsonCount(3, '0.answer_slots_json');
        $this->assertStringNotContainsString('answer_key_pdf', $list->getContent());

        // Subject PDF is forbidden before starting, and for a non-participant
        $this->withToken($studentToken)->get("/api/exams/{$examId}/subject-pdf")->assertForbidden();

        $startRes = $this->withToken($studentToken)->postJson("/api/exams/{$examId}/start")->assertCreated();
        $startRes->assertJsonPath('exam.mode', 'pdf')
            ->assertJsonPath('pdf_available', true)
            ->assertJsonCount(3, 'answer_slots');
        $this->assertStringNotContainsString('answer_key_pdf', $startRes->getContent());

        $attemptId = $startRes->json('attempt.id');

        $this->withToken($otherToken)->get("/api/exams/{$examId}/subject-pdf")->assertForbidden();

        $pdfRes = $this->withToken($studentToken)->get("/api/exams/{$examId}/subject-pdf");
        $pdfRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));

        // Save intermediate answers then apply anti-cheat penalty and submit
        $this->withToken($studentToken)->postJson("/api/attempts/{$attemptId}/save-pdf-answers", [
            'pdf_answers_json' => ['1' => 'Réponse un', '2' => 'Réponse deux'],
        ])->assertOk()
            ->assertJsonPath('pdf_answers_json.1', 'Réponse un')
            ->assertJsonPath('pdf_answers_json.2', 'Réponse deux');

        $this->withToken($studentToken)->postJson("/api/attempts/{$attemptId}/log-incident")->assertOk();

        $submitRes = $this->withToken($studentToken)->postJson("/api/attempts/{$attemptId}/submit", [
            'answers' => [],
            'pdf_answers_json' => ['1' => 'Réponse un', '2' => 'Réponse deux', '3' => 'Réponse trois'],
        ])->assertOk();

        $submitRes->assertJsonPath('penalty_points', 1)
            ->assertJsonPath('final_score', 0)
            ->assertJsonPath('pdf_answers_json.3', 'Réponse trois')
            ->assertJsonPath('attempt.status', 'submitted');

        $attempt = ExamAttempt::findOrFail($attemptId);
        $this->assertEquals('Réponse trois', $attempt->pdf_answers_json['3'] ?? null);
        $this->assertEquals(1.0, (float) $attempt->penalty_points);

        // Saving answers after submission is refused
        $this->withToken($studentToken)->postJson("/api/attempts/{$attemptId}/save-pdf-answers", [
            'pdf_answers_json' => ['1' => 'Trop tard'],
        ])->assertForbidden();

        @unlink($subjectPdfPath);
        @unlink($keyPdfPath);
        @unlink($newPdfPath);
    }
}
