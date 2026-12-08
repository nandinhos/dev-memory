<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('skills', function (Blueprint $table) {
            $table->string('scope')->default('global')->index();
            $table->json('projects')->nullable();
            $table->json('classification')->nullable();
            $table->json('harness_compat')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('embedding_model', 50)->nullable();
            $table->string('embedding_hash', 64)->nullable();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasVector = DB::select("SELECT 1 FROM pg_extension WHERE extname = 'vector'");

            if (! empty($hasVector)) {
                DB::statement('ALTER TABLE skills ADD COLUMN IF NOT EXISTS embedding vector(768)');
                DB::statement('CREATE INDEX IF NOT EXISTS skills_embedding_idx ON skills USING ivfflat (embedding vector_cosine_ops) WITH (lists = 100)');
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS skills_embedding_idx');
            DB::statement('ALTER TABLE skills DROP COLUMN IF EXISTS embedding');
        }

        Schema::table('skills', function (Blueprint $table) {
            $table->dropColumn(['scope', 'projects', 'classification', 'harness_compat', 'published_at', 'embedding_model', 'embedding_hash']);
        });
    }
};
