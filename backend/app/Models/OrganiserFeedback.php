<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One organiser's verdict on Tikooh after one of their events. */
class OrganiserFeedback extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'organiser_feedback';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'score' => 'integer',
            'asked_at' => 'datetime',
            'answered_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Promoter / passive / detractor, on the 1-5 scale organisers actually
     * answer rather than the 0-10 nobody reads to the end of.
     */
    public function sentiment(): string
    {
        return match (true) {
            $this->score === null => 'unanswered',
            $this->score >= 4 => 'promoter',
            $this->score === 3 => 'passive',
            default => 'detractor',
        };
    }
}
