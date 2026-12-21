<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('knowledge_entries')) {
            return;
        }

        Schema::create('knowledge_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 160);
            $table->text('content');
            // public: boleh dipakai Chat Website dan bot grup WA. internal: hanya AI asisten tim.
            $table->string('audience', 16)->default('public')->index();
            $table->string('category', 60)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_entries');
    }
};
