<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_variant_queue', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('run_id')->unique()->constrained('mobile_variant_runs')->cascadeOnDelete();
            $table->timestamp('checked_at')->nullable()->index();
            $table->string('notice')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_variant_queue');
    }
};
