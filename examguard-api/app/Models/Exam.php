<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Exam extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CLOSED = 'closed';

    public const MODE_QUESTIONS = 'questions';

    public const MODE_PDF = 'pdf';

    protected $fillable = [
        'subject_id',
        'title',
        'description',
        'duration_minutes',
        'questions_per_student',
        'passing_score',
        'max_tab_switches',
        'status',
        'mode',
        'subject_pdf_path',
        'subject_pdf_name',
        'subject_pdf_size',
        'subject_page_count',
        'answer_key_pdf_path',
        'answer_key_pdf_name',
        'detected_questions_count',
        'answer_slots_json',
        'starts_at',
        'ends_at',
    ];

    protected $hidden = [
        'subject_pdf_path',
        'answer_key_pdf_path',
    ];

    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'questions_per_student' => 'integer',
            'passing_score' => 'decimal:2',
            'max_tab_switches' => 'integer',
            'subject_pdf_size' => 'integer',
            'subject_page_count' => 'integer',
            'detected_questions_count' => 'integer',
            'answer_slots_json' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ExamDocument::class);
    }
}
