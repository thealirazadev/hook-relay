<?php

use Illuminate\Support\Facades\Schema;

/**
 * @return list<list<string>>
 */
function indexedColumns(string $table): array
{
    return array_map(fn (array $index) => $index['columns'], Schema::getIndexes($table));
}

it('indexes the columns the browse screens sort and filter on', function () {
    expect(indexedColumns('webhook_events'))->toContain(['received_at']);

    expect(indexedColumns('deliveries'))
        ->toContain(['webhook_event_id', 'status'])
        ->toContain(['status', 'updated_at'])
        ->toContain(['updated_at'])
        ->not->toContain(['status']);

    expect(indexedColumns('delivery_attempts'))->toContain(['delivery_id', 'attempt_number']);
});
