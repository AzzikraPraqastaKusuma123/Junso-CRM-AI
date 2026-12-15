<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NOT pribadi untuk satu orang atau beberapa orang yang dicentang,
 * sembunyikan NOT dari daftar sendiri, dan pesan yang diteruskan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_tasks', function (Blueprint $table): void {
            // Pribadi: hanya pembuat dan penerima yang dicentang yang bisa melihat.
            $table->boolean('is_private')->default(false)->after('assigned_to')->index();
        });

        Schema::create('daily_task_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('daily_task_id')->constrained('daily_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['daily_task_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('daily_task_reads', function (Blueprint $table): void {
            // Disembunyikan dari daftar orang ini saja, NOT tetap ada untuk yang lain.
            $table->timestamp('hidden_at')->nullable()->after('last_read_message_id');
        });

        Schema::table('daily_task_messages', function (Blueprint $table): void {
            // Contoh: "Budi, dari NOT Promo 12.12".
            $table->string('forwarded_from', 200)->nullable()->after('message');
        });

        // NOT lama yang ditujukan ke satu orang menjadi NOT pribadi untuk pembuat dan penerimanya.
        $now = now();
        DB::table('daily_tasks')->whereNotNull('assigned_to')->orderBy('id')->chunkById(500, function ($rows) use ($now): void {
            DB::table('daily_task_recipients')->insertOrIgnore($rows->map(fn ($t): array => [
                'daily_task_id' => $t->id,
                'user_id' => $t->assigned_to,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
            DB::table('daily_tasks')->whereIn('id', $rows->pluck('id'))->update(['is_private' => true]);
        });
    }

    public function down(): void
    {
        Schema::table('daily_task_messages', fn (Blueprint $table) => $table->dropColumn('forwarded_from'));
        Schema::table('daily_task_reads', fn (Blueprint $table) => $table->dropColumn('hidden_at'));
        Schema::dropIfExists('daily_task_recipients');
        Schema::table('daily_tasks', function (Blueprint $table): void {
            $table->dropIndex(['is_private']);
            $table->dropColumn('is_private');
        });
    }
};
