<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_variant_deletion_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_key')->unique();
            $table->string('source_product_id', 64)->index();
            $table->string('source_variant_id', 64);
            $table->unsignedBigInteger('stock_master_id')->nullable();
            $table->string('status', 32);
            $table->string('phase', 32);
            $table->json('state');
            $table->timestamps();
        });

        Schema::create('mobile_variant_deletion_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('run_id')->constrained('mobile_variant_deletion_runs')->cascadeOnDelete();
            $table->string('account_key', 64);
            $table->timestamp('attempted_at');
            $table->string('outcome', 32)->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'account_key']);
        });

        Schema::table('mobile_variant_guards', function (Blueprint $table): void {
            $table->foreignUuid('delete_run_id')->nullable()->constrained('mobile_variant_deletion_runs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mobile_variant_guards', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('delete_run_id');
        });
        Schema::dropIfExists('mobile_variant_deletion_attempts');
        Schema::dropIfExists('mobile_variant_deletion_runs');
    }
};
