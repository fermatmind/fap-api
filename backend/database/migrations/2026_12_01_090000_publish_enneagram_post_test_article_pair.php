<?php

declare(strict_types=1);

use App\Services\Cms\EnneagramArticleRefresh;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (Schema::hasTable('articles')) {
            app(EnneagramArticleRefresh::class)->publishPostTestResults();
        }
    }

    public function down(): void
    {
        // Application rollback retains native public and historical revisions.
    }
};
