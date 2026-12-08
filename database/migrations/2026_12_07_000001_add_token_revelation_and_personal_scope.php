<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->text('encrypted_token')->nullable()->after('token_hash');
            $table->string('scope', 20)->default('project')->index()->after('is_global');
        });

        DB::table('api_tokens')->where('is_global', true)->update(['scope' => 'global']);

        Schema::table('memories', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
            $table->index(['scope', 'user_id']);
        });

        Schema::table('captures', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
            $table->string('scope', 20)->default('project')->after('user_id');
            $table->index(['scope', 'user_id']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE memories DROP CONSTRAINT IF EXISTS memories_scope_check');
            DB::statement("ALTER TABLE memories ADD CONSTRAINT memories_scope_check
                CHECK (scope IN ('project', 'global', 'personal'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE memories DROP CONSTRAINT IF EXISTS memories_scope_check');
            DB::table('memories')->where('scope', 'personal')->update(['scope' => 'project']);
            DB::statement("ALTER TABLE memories ADD CONSTRAINT memories_scope_check
                CHECK (scope IN ('project', 'global'))");
        }

        Schema::table('captures', function (Blueprint $table) {
            $table->dropIndex(['scope', 'user_id']);
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn('scope');
        });

        Schema::table('memories', function (Blueprint $table) {
            $table->dropIndex(['scope', 'user_id']);
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('api_tokens', function (Blueprint $table) {
            $table->dropIndex(['scope']);
            $table->dropColumn(['encrypted_token', 'scope']);
        });
    }
};
