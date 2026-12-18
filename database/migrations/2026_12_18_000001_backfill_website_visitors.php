<?php

use App\Sqid\VisitorBackfill;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * One-time update for website visitors that came in before this change,
     * for every company (App\Sqid\VisitorBackfill): visitor name, emails and
     * phone on the home's owner record, and the visitor's own home in its
     * look-alike area when that area is still Pending approval. Spends nothing.
     */
    public function up(): void
    {
        app(VisitorBackfill::class)->run();
    }

    public function down(): void
    {
        // Data only: nothing to undo.
    }
};
