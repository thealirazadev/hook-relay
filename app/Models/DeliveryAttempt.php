<?php

namespace App\Models;

use App\Support\HeaderFilter;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryAttempt extends Model
{
    use HasFactory, HasUlids;

    /** Attempt rows are immutable audit records. */
    public const UPDATED_AT = null;

    protected $fillable = [
        'delivery_id',
        'attempt_number',
        'response_status',
        'response_headers',
        'response_body_excerpt',
        'error',
        'duration_ms',
    ];

    protected $casts = [
        'response_headers' => 'array',
        'attempt_number' => 'integer',
        'response_status' => 'integer',
        'duration_ms' => 'integer',
    ];

    /**
     * Response headers come from the destination and can carry session cookies
     * or auth challenges. They pass through the same denylist as inbound request
     * headers here, at the storage boundary, so no writer can persist them.
     */
    protected static function booted(): void
    {
        static::saving(function (DeliveryAttempt $attempt) {
            if (is_array($attempt->response_headers)) {
                $attempt->response_headers = app(HeaderFilter::class)->filter($attempt->response_headers);
            }
        });
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }
}
