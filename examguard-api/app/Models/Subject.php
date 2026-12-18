<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Subject extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'description',
        'teacher_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (Subject $subject): void {
            if (! empty($subject->code)) {
                return;
            }

            $ascii = Str::ascii($subject->name);
            $letters = preg_replace('/[^A-Za-z]/', '', $ascii) ?? '';
            $prefix = strtoupper(str_pad(substr($letters, 0, 3), 3, 'X'));

            $existingCodes = static::query()
                ->lockForUpdate()
                ->pluck('code');

            $maxNumber = 0;
            foreach ($existingCodes as $existingCode) {
                if (preg_match('/-(\d+)$/', (string) $existingCode, $matches)) {
                    $maxNumber = max($maxNumber, (int) $matches[1]);
                }
            }

            $nextNumber = $maxNumber + 1;
            do {
                $candidate = sprintf('%s-%03d', $prefix, $nextNumber);
                $nextNumber++;
            } while (static::query()->where('code', $candidate)->exists());

            $subject->code = $candidate;
        });
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function exams(): HasMany
    {
        return $this->hasMany(Exam::class);
    }
}
