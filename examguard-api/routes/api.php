<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AttemptController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ExamController;
use App\Http\Controllers\Api\QuestionController;
use App\Http\Controllers\Api\SubjectController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Authentication Routes
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function (): void {
    Route::get('/admin-available', [AuthController::class, 'adminAvailable']);
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

/*
|--------------------------------------------------------------------------
| Protected API Routes (Sanctum Token Auth)
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);

    Route::get('/exam-documents/{document}/download', [ExamController::class, 'downloadDocument']);
    Route::get('/exams/{exam}/subject-pdf', [ExamController::class, 'subjectPdf']);

    // Espace Administrateur
    Route::middleware('role:admin')
        ->prefix('admin')
        ->group(function (): void {
            Route::get('/dashboard', [AdminController::class, 'dashboard']);
            Route::get('/users', [AdminController::class, 'users']);
            Route::post('/users', [AdminController::class, 'storeUser']);
            Route::match(['put', 'patch'], '/users/{user}', [AdminController::class, 'updateUser']);
            Route::delete('/users/{user}', [AdminController::class, 'destroyUser']);
            Route::get('/subjects', [AdminController::class, 'subjects']);
            Route::post('/subjects', [AdminController::class, 'storeSubject']);
            Route::match(['put', 'patch'], '/subjects/{subject}', [AdminController::class, 'updateSubject']);
            Route::delete('/subjects/{subject}', [AdminController::class, 'destroySubject']);
        });

    // Espace Enseignant (et Admin)
    Route::middleware('role:teacher,admin')->group(function (): void {
        Route::apiResource('subjects', SubjectController::class);
        Route::apiResource('exams', ExamController::class);

        Route::post('/exams/{exam}/pdf', [ExamController::class, 'uploadPdf']);
        Route::get('/exams/{exam}/documents', [ExamController::class, 'documents']);
        Route::post('/exams/{exam}/documents', [ExamController::class, 'uploadDocument']);
        Route::delete('/exam-documents/{document}', [ExamController::class, 'destroyDocument']);

        Route::post('/exams/{exam}/publish', [ExamController::class, 'publish']);
        Route::post('/exams/{exam}/close', [ExamController::class, 'close']);
        Route::get('/exams/{exam}/results', [ExamController::class, 'results']);

        Route::get('/exams/{exam}/questions', [QuestionController::class, 'index']);
        Route::post('/exams/{exam}/questions', [QuestionController::class, 'store']);
        Route::match(['put', 'patch'], '/questions/{question}', [QuestionController::class, 'update']);
        Route::delete('/questions/{question}', [QuestionController::class, 'destroy']);
    });

    // Espace Étudiant & Moteur Anti-Triche
    Route::middleware('role:student')->group(function (): void {
        Route::get('/student/exams', [AttemptController::class, 'exams']);
        Route::post('/exams/{exam}/start', [AttemptController::class, 'start']);
        Route::post('/attempts/{attempt}/log-incident', [AttemptController::class, 'logIncident']);
        Route::post('/attempts/{attempt}/save-pdf-answers', [AttemptController::class, 'savePdfAnswers']);
        Route::post('/attempts/{attempt}/submit', [AttemptController::class, 'submit']);
    });
});
