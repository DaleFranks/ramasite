<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The code an outside comments service (Disqus and
     * the like) gives out, placed under the posts of blogs that show comments.
     */
    public function up(): void
    {
        Schema::table('analytics_settings', function (Blueprint $table) {
            $table->text('comments_code')->nullable()->after('footer_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('analytics_settings', function (Blueprint $table) {
            $table->dropColumn('comments_code');
        });
    }
};
