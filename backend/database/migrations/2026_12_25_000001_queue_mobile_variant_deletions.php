<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_variant_deletion_runs', function (Blueprint $table) {
            $table->timestamp('queued_at')->nullable()->index();
            $table->timestamp('checked_at')->nullable();
            $table->string('queue_notice')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mobile_variant_deletion_runs', function (Blueprint $table) {
            $table->dropIndex(['queued_at']);
            $table->dropColumn(['queued_at', 'checked_at', 'queue_notice']);
        });
    }
};
