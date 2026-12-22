<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An event's payload is relayed byte for byte, and its signature covers those
 * bytes, so it cannot be repaired the way stored headers are. A text column on
 * strict MySQL refuses a body that is not valid UTF-8 (a generic sender posting
 * Latin-1 or binary), which failed the ingest with a 500. LONGBLOB stores any
 * bytes; existing rows keep theirs. SQLite already stores the bytes as given.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isMysql()) {
            return;
        }

        DB::statement('ALTER TABLE webhook_events MODIFY payload LONGBLOB NOT NULL');
    }

    public function down(): void
    {
        if (! $this->isMysql()) {
            return;
        }

        // Fails while any stored payload is not valid UTF-8, as the column did.
        $connection = DB::connection();
        DB::statement(sprintf(
            'ALTER TABLE webhook_events MODIFY payload LONGTEXT CHARACTER SET %s COLLATE %s NOT NULL',
            $connection->getConfig('charset') ?? 'utf8mb4',
            $connection->getConfig('collation') ?? 'utf8mb4_unicode_ci',
        ));
    }

    private function isMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
