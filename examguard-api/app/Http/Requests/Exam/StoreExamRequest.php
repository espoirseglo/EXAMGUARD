<?php

namespace App\Http\Requests\Exam;

use App\Models\Exam;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'questions_per_student' => ['nullable', 'integer', 'min:1'],
            'passing_score' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'max_tab_switches' => ['nullable', 'integer', 'min:0', 'max:100'],
            'status' => ['nullable', Rule::in([Exam::STATUS_DRAFT, Exam::STATUS_PUBLISHED, Exam::STATUS_CLOSED])],
            'mode' => ['nullable', Rule::in([Exam::MODE_QUESTIONS, Exam::MODE_PDF])],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'document' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'subject_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'answer_key_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ];
    }

    public function messages(): array
    {
        return [
            'subject_pdf.mimes' => 'Le PDF de l\'épreuve doit être au format PDF.',
            'subject_pdf.max' => 'Le PDF de l\'épreuve ne doit pas dépasser 20 Mo.',
            'answer_key_pdf.mimes' => 'Le PDF des réponses doit être au format PDF.',
            'answer_key_pdf.max' => 'Le PDF des réponses ne doit pas dépasser 20 Mo.',
        ];
    }
}
