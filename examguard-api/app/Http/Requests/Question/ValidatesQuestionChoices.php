<?php

namespace App\Http\Requests\Question;

use App\Models\Question;
use Illuminate\Validation\Validator;

trait ValidatesQuestionChoices
{
    protected function validateChoicesConsistency(Validator $validator, string $type, ?array $choices): void
    {
        if ($choices === null) {
            return;
        }

        $correctCount = collect($choices)
            ->filter(fn (array $choice) => filter_var($choice['is_correct'] ?? false, FILTER_VALIDATE_BOOLEAN))
            ->count();

        if ($correctCount < 1) {
            $validator->errors()->add('choices', 'Au moins un choix doit être marqué comme correct.');
        }

        if (in_array($type, [Question::TYPE_SINGLE_CHOICE, Question::TYPE_BOOLEAN], true) && $correctCount > 1) {
            $validator->errors()->add('choices', 'Ce type de question ne peut avoir qu\'une seule bonne réponse.');
        }

        if ($type === Question::TYPE_BOOLEAN && count($choices) !== 2) {
            $validator->errors()->add('choices', 'Une question booléenne doit comporter exactement 2 choix.');
        }
    }
}
