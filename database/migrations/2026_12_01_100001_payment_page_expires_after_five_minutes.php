<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New partners' payment page expires after 5 minutes instead of 15 (client
 * request 2026-12-01). Existing partners keep their own value.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE partners ALTER COLUMN session_ttl_minutes SET DEFAULT 5');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE partners ALTER COLUMN session_ttl_minutes SET DEFAULT 15');
    }
};
