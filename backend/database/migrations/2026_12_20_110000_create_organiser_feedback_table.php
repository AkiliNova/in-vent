<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What organisers think of Tikooh, asked once per event after it ends.
 *
 * The platform already asks attendees how an event went; it has never asked
 * the people paying it 10% how the platform went. Thirteen of sixteen
 * organisers have never sold a ticket and nobody knows why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organiser_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            // Who answered, when the link was opened by a signed-in organiser.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->unsignedTinyInteger('score')->nullable()->comment('1-5, how the platform did');
            $table->text('comment')->nullable();
            // The recap figures as they stood when asked, so a later answer is
            // still readable against the event it was about.
            $table->json('snapshot')->nullable();

            $table->timestamp('asked_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();

            // One ask per event.
            $table->unique(['tenant_id', 'event_id'], 'organiser_feedback_event_unique');
            $table->index(['score', 'answered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organiser_feedback');
    }
};
