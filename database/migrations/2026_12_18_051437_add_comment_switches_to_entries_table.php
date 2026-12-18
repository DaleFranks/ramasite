<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. A blog can show comments under its posts (off until
     * switched on), and a post can leave them out (each post allows them
     * unless switched off).
     */
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->boolean('show_comments')->default(false)->after('posts_columns');
            $table->boolean('allow_comments')->default(true)->after('show_publish_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->dropColumn(['show_comments', 'allow_comments']);
        });
    }
};
