<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('repository_url', 500)->nullable()->after('slug');
            $table->string('repository_slug', 255)->nullable()->index()->after('repository_url');
        });

        Schema::table('api_tokens', function (Blueprint $table) {
            $table->boolean('strict_repo_check')->default(false)->after('scope');
            $table->string('handshake_status', 20)->nullable()->index()->after('last_used_at');
            $table->string('last_handshake_repo', 255)->nullable()->after('handshake_status');
            $table->timestamp('coupled_at')->nullable()->after('last_handshake_repo');
        });
    }

    public function down(): void
    {
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->dropIndex(['handshake_status']);
            $table->dropColumn(['strict_repo_check', 'handshake_status', 'last_handshake_repo', 'coupled_at']);
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->dropIndex(['repository_slug']);
            $table->dropColumn(['repository_url', 'repository_slug']);
        });
    }
};
