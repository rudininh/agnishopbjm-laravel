<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_variant_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_key')->unique();
            $table->string('request_hash', 64);
            $table->string('source_product_id', 64)->index();
            $table->string('source_variant_id', 64)->nullable();
            $table->unsignedBigInteger('stock_master_id')->nullable();
            $table->string('operation', 16);
            $table->string('status', 32);
            $table->string('phase', 32);
            $table->json('state');
            $table->timestamps();
        });

        Schema::create('mobile_variant_guards', function (Blueprint $table): void {
            $table->string('source_product_id', 64)->primary();
            $table->foreignUuid('run_id')->nullable()->constrained('mobile_variant_runs')->nullOnDelete();
        });

        Schema::create('mobile_variant_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('run_id')->constrained('mobile_variant_runs')->cascadeOnDelete();
            $table->string('account_key', 64);
            $table->string('mutation_kind', 64);
            $table->unsignedInteger('sequence');
            $table->timestamp('attempted_at');
            $table->string('outcome', 32)->nullable();
            $table->json('result')->nullable();
            $table->unique(['run_id', 'account_key', 'mutation_kind', 'sequence'], 'mobile_variant_attempt_identity');
        });

        Schema::create('mobile_variant_assets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_key')->index();
            $table->string('disk_path');
            $table->string('mime', 100);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedBigInteger('byte_count');
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_variant_assets');
        Schema::dropIfExists('mobile_variant_attempts');
        Schema::dropIfExists('mobile_variant_guards');
        Schema::dropIfExists('mobile_variant_runs');
    }
};
