<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('page_contents');
        Schema::dropIfExists('content_revisions');
    }

    public function down(): void
    {
        Schema::create('page_contents', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->text('value_id')->nullable();
            $table->text('value_en')->nullable();
            $table->timestamps();
        });

        Schema::create('content_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });

        DB::table('content_revisions')->insert([
            'id' => 1,
            'revision' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
