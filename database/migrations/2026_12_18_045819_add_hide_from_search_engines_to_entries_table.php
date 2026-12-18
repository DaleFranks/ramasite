<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Each page, blog and post can ask search engines not
     * to list it, which also leaves it out of the sitemap. Every existing
     * entry stays listed.
     */
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->boolean('hide_from_search_engines')->default(false)->after('meta_keywords');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->dropColumn('hide_from_search_engines');
        });
    }
};
