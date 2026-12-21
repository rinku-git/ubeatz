<?php

use App\Enums\ImportRunStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('import_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->default(ImportRunStatus::Queued->value);
            $table->string('root');
            $table->boolean('delete_source')->default(false);
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('total_songs')->default(0);
            $table->unsignedInteger('processed_songs')->default(0);
            $table->unsignedInteger('failed_songs')->default(0);
            $table->unsignedInteger('lyrics_songs')->default(0);
            $table->json('failed_song_ids')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_runs');
    }
};
