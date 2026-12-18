<?php

namespace App\Http\Requests\Question;

use App\Models\Question;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateQuestionRequest extends FormRequest
{
    use ValidatesQuestionChoices;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => ['sometimes', 'required', 'string'],
            'type' => ['sometimes', 'required', Rule::in([Question::TYPE_SINGLE_CHOICE, Question::TYPE_MULTIPLE_CHOICE, Question::TYPE_BOOLEAN])],
            'points' => ['sometimes', 'required', 'numeric', 'min:0.25', 'max:999.99'],
            'choices' => ['sometimes', 'required', 'array', 'min:2'],
            'choices.*.content' => ['required_with:choices', 'string', 'max:255'],
            'choices.*.is_correct' => ['required_with:choices', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var Question|null $question */
                $question = $this->route('question');
                $type = (string) $this->input('type', $question?->type ?? Question::TYPE_SINGLE_CHOICE);
                $choices = $this->has('choices') ? $this->input('choices') : null;

                $this->validateChoicesConsistency($validator, $type, $choices);
            },
        ];
    }
}
