<?php

namespace App\Http\Requests\Question;

use App\Models\Question;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreQuestionRequest extends FormRequest
{
    use ValidatesQuestionChoices;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => ['required', 'string'],
            'type' => ['required', Rule::in([Question::TYPE_SINGLE_CHOICE, Question::TYPE_MULTIPLE_CHOICE, Question::TYPE_BOOLEAN])],
            'points' => ['nullable', 'numeric', 'min:0.25', 'max:999.99'],
            'choices' => ['required', 'array', 'min:2'],
            'choices.*.content' => ['required', 'string', 'max:255'],
            'choices.*.is_correct' => ['required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->validateChoicesConsistency(
                    $validator,
                    (string) $this->input('type'),
                    $this->input('choices')
                );
            },
        ];
    }
}
