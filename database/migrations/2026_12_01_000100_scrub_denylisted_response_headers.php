<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes credential-bearing headers that earlier versions stored on delivery
 * attempts before response headers went through HeaderFilter. The denylist is
 * copied here rather than read from HeaderFilter so this migration keeps doing
 * the same thing if that list changes later.
 */
return new class extends Migration
{
    private const DENYLIST = [
        'authorization',
        'cookie',
        'set-cookie',
        'proxy-authorization',
        'proxy-authenticate',
    ];

    public function up(): void
    {
        DB::table('delivery_attempts')
            ->whereNotNull('response_headers')
            ->where(function ($query) {
                // Cheap pre-filter; the exact key check happens in PHP below.
                $query->where('response_headers', 'like', '%cookie%')
                    ->orWhere('response_headers', 'like', '%authori%')
                    ->orWhere('response_headers', 'like', '%authenticate%');
            })
            ->select(['id', 'response_headers'])
            ->chunkById(500, function ($attempts) {
                foreach ($attempts as $attempt) {
                    $headers = json_decode($attempt->response_headers, true);

                    if (! is_array($headers)) {
                        continue;
                    }

                    $kept = array_filter(
                        $headers,
                        fn ($name) => ! in_array(strtolower((string) $name), self::DENYLIST, true),
                        ARRAY_FILTER_USE_KEY,
                    );

                    if (count($kept) !== count($headers)) {
                        DB::table('delivery_attempts')
                            ->where('id', $attempt->id)
                            ->update(['response_headers' => json_encode($kept)]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Removed header values cannot be restored.
    }
};
