<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('harness_profiles', function (Blueprint $table) {
            $table->string('scope', 20)->default('hybrid')->index()->after('harness');
            $table->uuid('project_id')->nullable()->index()->after('user_id');
            $table->string('bundle_hash', 64)->nullable()->after('files');
        });
    }

    public function down(): void
    {
        Schema::table('harness_profiles', function (Blueprint $table) {
            $table->dropIndex(['scope']);
            $table->dropIndex(['project_id']);
            $table->dropColumn(['scope', 'project_id', 'bundle_hash']);
        });
    }
};
