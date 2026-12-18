<?php

namespace App\Services;

use App\Models\Subject;
use Illuminate\Support\Facades\DB;

class SubjectService
{
    public function create(array $data): Subject
    {
        return DB::transaction(function () use ($data): Subject {
            return Subject::create($data);
        });
    }
}
