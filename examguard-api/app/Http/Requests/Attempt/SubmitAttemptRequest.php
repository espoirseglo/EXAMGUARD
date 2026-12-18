<?php

namespace App\Http\Requests\Attempt;

use Illuminate\Foundation\Http\FormRequest;

class SubmitAttemptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $answers = $this->input('answers');

        if (! is_array($answers)) {
            return;
        }

        $normalized = array_map(function ($answer) {
            if (! is_array($answer)) {
                return $answer;
            }

            if (! array_key_exists('choice_ids', $answer) && array_key_exists('choice_id', $answer)) {
                $answer['choice_ids'] = $answer['choice_id'] !== null ? [$answer['choice_id']] : [];
            }

            return $answer;
        }, $answers);

        $this->merge(['answers' => $normalized]);
    }

    public function rules(): array
    {
        return [
            'answers' => ['nullable', 'array'],
            'answers.*.question_id' => ['required', 'integer', 'exists:questions,id'],
            'answers.*.choice_ids' => ['present', 'array'],
            'answers.*.choice_ids.*' => ['integer', 'exists:choices,id'],
            'pdf_answers_json' => ['nullable', 'array'],
        ];
    }
}
