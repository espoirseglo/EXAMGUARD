<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamAttempt extends Model
{
    use HasFactory;

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_FLAGGED = 'flagged';

    protected $fillable = [
        'exam_id',
        'student_id',
        'started_at',
        'submitted_at',
        'score',
        'tab_switch_count',
        'penalty_points',
        'status',
        'pdf_answers_json',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'score' => 'decimal:2',
            'tab_switch_count' => 'integer',
            'penalty_points' => 'decimal:2',
            'pdf_answers_json' => 'array',
        ];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function attemptQuestions(): HasMany
    {
        return $this->hasMany(AttemptQuestion::class, 'attempt_id')->orderBy('question_order');
    }

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'attempt_questions', 'attempt_id', 'question_id')
            ->withPivot('question_order')
            ->orderBy('attempt_questions.question_order');
    }

    public function studentAnswers(): HasMany
    {
        return $this->hasMany(StudentAnswer::class, 'attempt_id');
    }

    /**
     * Record an anti-cheat incident, applying a 1-point penalty and flagging
     * the attempt if tab switches exceed the exam's configured threshold.
     */
    public function registerIncident(): self
    {
        $this->loadMissing('exam');

        $this->tab_switch_count = (int) $this->tab_switch_count + 1;
        $this->penalty_points = number_format((float) $this->penalty_points + 1.00, 2, '.', '');

        if ($this->exam && $this->tab_switch_count > $this->exam->max_tab_switches) {
            $this->status = self::STATUS_FLAGGED;
        }

        $this->save();

        return $this;
    }
}
