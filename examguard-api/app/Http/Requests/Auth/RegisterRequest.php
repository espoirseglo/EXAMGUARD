<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('role')) {
            $this->merge(['role' => User::ROLE_STUDENT]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_TEACHER, User::ROLE_STUDENT])],
            'matricule' => [
                Rule::requiredIf(fn () => $this->input('role') === User::ROLE_STUDENT),
                'nullable',
                'string',
                'max:100',
                'unique:users,matricule',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'matricule.required_if' => 'Le matricule est obligatoire pour un compte étudiant.',
        ];
    }
}
