<?php

namespace App\Jobs;

use App\Models\Delivery;
use App\Security\DestinationGuard;
use App\Support\Backoff;
use App\Support\DeliverySigner;
use App\Support\HeaderFilter;
use App\Support\NonRetryableDeliveryFailure;
use App\Support\RetryAfter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class DeliverEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** First 2048 bytes of a response body are stored. */
    private const EXCERPT_BYTES = 2048;

    /** Bytes kept past the excerpt so a multi-byte character at the cut can be recognised. */
    private const UTF8_TAIL_BYTES = 3;

    /** Statuses whose `Retry-After` header is honoured when scheduling the next attempt. */
    private const RETRY_AFTER_STATUSES = [429, 503];

    public int $tries;

    /**
     * Worker timeout for one attempt. Derived from the outbound HTTP timeout so
     * raising DELIVERY_TIMEOUT_SECONDS past the worker's default (60s) does not
     * get the process killed mid-request with no attempt row written.
     */
    public int $timeout;

    public function __construct(public Delivery $delivery)
    {
        $this->tries = $delivery->max_attempts;
        $this->timeout = self::staleClaimSeconds();

        // Only dispatch to the queue after the surrounding DB transaction commits,
        // so a worker never picks up a delivery whose rows are not yet persisted.
        $this->afterCommit = true;
    }

    public function handle(): void
    {
        $delivery = $this->delivery->fresh();

        if ($delivery === null || $delivery->isTerminal()) {
            return;
        }

        if (! $delivery->claimForAttempt(self::staleClaimSeconds())) {
            // Another job holds this delivery mid-request (a duplicate dispatch,
            // or the queue re-handed a job whose worker is still running). That
            // job owns the retry chain, so this copy exits without sending.
            Log::info('delivery.skipped_in_flight', ['delivery_id' => $delivery->id]);

            return;
        }

        try {
            $this->attempt($delivery);
        } catch (Throwable $e) {
            $this->releaseClaim($delivery, $this->retryDelayAfterError());

            throw $e;
        }
    }

    /**
     * Seconds the queue waits before retrying a job whose attempt threw (a
     * database error, say), indexed by attempt: the same exponential schedule
     * as a failed response, without jitter so the delivery's next_attempt_at
     * can show the exact time. Without it the queue retried at once, and a
     * short outage used up the whole attempt budget within seconds.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        $backoff = app(Backoff::class);

        return array_map(
            fn (int $attempt): int => $backoff->base($attempt),
            range(1, max(1, $this->tries - 1)),
        );
    }

    /** The backoff() entry the queue will use for the current attempt. */
    private function retryDelayAfterError(): int
    {
        $delays = $this->backoff();

        return $delays[min(max(0, $this->attempts() - 1), count($delays) - 1)];
    }

    /**
     * Send one attempt for a claimed delivery, record it, and move the delivery
     * to its next state: delivered, dead, or failed with a retry scheduled.
     */
    private function attempt(Delivery $delivery): void
    {
        $result = $this->send($delivery);

        $delivery->attempts()->create([
            'attempt_number' => $delivery->attempt_count,
            'response_status' => $result['status'],
            'response_headers' => $result['headers'],
            'response_body_excerpt' => $result['body'],
            'error' => $result['error'],
            'duration_ms' => $result['duration_ms'],
        ]);

        Log::info('delivery.attempted', [
            'delivery_id' => $delivery->id,
            'attempt' => $delivery->attempt_count,
            'status' => $result['status'],
            'retry_after' => $result['retry_after'],
        ]);

        if ($result['delivered']) {
            $delivery->forceFill(['status' => Delivery::STATUS_DELIVERED, 'next_attempt_at' => null])->save();
            Log::info('delivery.delivered', ['delivery_id' => $delivery->id]);

            return;
        }

        if (! $result['retryable'] || $this->attempts() >= $delivery->max_attempts) {
            $delivery->forceFill(['status' => Delivery::STATUS_DEAD, 'next_attempt_at' => null])->save();
            Log::warning('delivery.dead', [
                'delivery_id' => $delivery->id,
                'attempts' => $delivery->attempt_count,
                'reason' => $result['retryable'] ? 'attempts_exhausted' : 'non_retryable',
            ]);

            return;
        }

        $delay = app(Backoff::class)->delay($this->attempts(), $result['retry_after']);
        $delivery->forceFill([
            'status' => Delivery::STATUS_FAILED,
            'next_attempt_at' => now()->addSeconds($delay),
        ])->save();

        $this->release($delay);
    }

    /**
     * Perform one outbound attempt. Never throws for HTTP-level failures; a
     * connection error or timeout is captured and returned so the attempt is
     * always recorded before the job retries. `retryable` is false when the
     * failure is a NonRetryableDeliveryFailure, such as a blocked destination.
     *
     * @return array{delivered: bool, retryable: bool, status: int|null, headers: array<string, string>|null, body: string|null, error: string|null, duration_ms: int, retry_after: int|null}
     */
    private function send(Delivery $delivery): array
    {
        $event = $delivery->event;
        $destination = $delivery->destination()->withTrashed()->first();
        // Control characters (a line break in a name saved by a crafted post)
        // are not allowed in a header value; left in, the HTTP client throws
        // before sending and every delivery from the source dies unrecorded.
        $sourceName = trim((string) preg_replace(
            '/[\x00-\x1F\x7F]+/',
            ' ',
            $event->source()->withTrashed()->first()?->name ?? '',
        ));
        $contentType = $event->content_type ?: 'application/json';

        $timestamp = now()->getTimestamp();
        $signature = app(DeliverySigner::class)->sign($destination->signing_secret, $timestamp, $event->payload);

        $start = hrtime(true);

        try {
            // Throws a ConnectionException subclass for a blocked or unresolvable
            // host, so it is recorded as a failed attempt like any refused connect.
            $guard = app(DestinationGuard::class);
            $pinToVettedAddresses = $guard->vet($destination->url);

            // Keep only the leading bytes of the response body as curl receives
            // it. Left to the client, the whole body would be buffered and then
            // read into memory, so a destination answering with a very large
            // body could exhaust the worker's memory limit and kill it mid-attempt.
            $received = '';
            $streamed = false;
            $keepLeadingBytes = static function ($handle, string $chunk) use (&$received, &$streamed): int {
                $streamed = true;
                $room = self::EXCERPT_BYTES + self::UTF8_TAIL_BYTES - strlen($received);

                if ($room > 0) {
                    $received .= substr($chunk, 0, $room);
                }

                // Acknowledge every byte so curl completes the transfer normally.
                return strlen($chunk);
            };
            // No proxy from the environment either, unless opted in: a proxy would resolve
            // the destination itself and the pin above would not apply to it.
            $curl = ($pinToVettedAddresses['curl'] ?? [])
                + $guard->proxyCurlOptions()
                + [CURLOPT_WRITEFUNCTION => $keepLeadingBytes];

            $response = Http::withHeaders([
                'X-Relay-Event-Id' => $event->id,
                'X-Relay-Delivery-Id' => $delivery->id,
                'X-Relay-Source' => $sourceName,
                'X-Relay-Timestamp' => (string) $timestamp,
                'X-Relay-Signature' => $signature,
                'User-Agent' => 'hook-relay/1.0',
            ])
                ->withBody($event->payload, $contentType)
                ->withOptions(['allow_redirects' => false, 'curl' => $curl])
                ->timeout(config('hook_relay.delivery_timeout_seconds'))
                ->post($destination->url);

            return [
                'delivered' => $response->successful(),
                'retryable' => true,
                'status' => $response->status(),
                'headers' => $this->flattenHeaders($response->headers()),
                'body' => $this->excerpt($streamed ? $received : $response->body()),
                'error' => null,
                'duration_ms' => $this->elapsedMs($start),
                'retry_after' => in_array($response->status(), self::RETRY_AFTER_STATUSES, true)
                    ? app(RetryAfter::class)->seconds($response->header('Retry-After'), now())
                    : null,
            ];
        } catch (ConnectionException $e) {
            return [
                'delivered' => false,
                'retryable' => ! $e instanceof NonRetryableDeliveryFailure,
                'status' => null,
                'headers' => null,
                'body' => null,
                'error' => Str::limit($e->getMessage(), 240),
                'duration_ms' => $this->elapsedMs($start),
                'retry_after' => null,
            ];
        }
    }

    /**
     * Hand back the `delivering` claim after an attempt threw before the
     * delivery reached its next state. The queue retries the job after
     * backoff(), and a claim left in place would make that retry skip the
     * delivery as in flight and finish, leaving it stuck in `delivering` with
     * no job behind it.
     */
    private function releaseClaim(Delivery $delivery, int $retryInSeconds): void
    {
        $released = Delivery::query()
            ->whereKey($delivery->getKey())
            ->where('status', Delivery::STATUS_DELIVERING)
            ->update([
                'status' => Delivery::STATUS_FAILED,
                'next_attempt_at' => now()->addSeconds($retryInSeconds),
                'updated_at' => now(),
            ]);

        if ($released === 1) {
            Log::warning('delivery.attempt_errored', ['delivery_id' => $delivery->id]);
        }
    }

    public function failed(?Throwable $e): void
    {
        $delivery = $this->delivery->fresh();

        if ($delivery !== null && ! $delivery->isTerminal()) {
            $delivery->forceFill(['status' => Delivery::STATUS_DEAD, 'next_attempt_at' => null])->save();
            Log::warning('delivery.dead', ['delivery_id' => $delivery->id, 'reason' => 'job_failed']);
        }
    }

    /**
     * How long an attempt may run before its `delivering` claim is considered
     * abandoned: the HTTP timeout plus headroom, which is also the job timeout,
     * so a claim can only go stale once its worker has been stopped.
     */
    public static function staleClaimSeconds(): int
    {
        // 15s of headroom beyond the HTTP timeout for signing, recording and bookkeeping.
        return (int) config('hook_relay.delivery_timeout_seconds') + 15;
    }

    private function elapsedMs(float $start): int
    {
        return (int) round((hrtime(true) - $start) / 1e6);
    }

    /**
     * Lowercased, comma-joined headers, passed through HeaderFilter, which also
     * makes them safe to encode as JSON when a destination sends non-UTF-8 bytes.
     *
     * @param  array<string, array<int, string>>  $headers
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        return app(HeaderFilter::class)->filter($headers);
    }

    /**
     * The leading bytes of the body, cut on a character boundary. A body that is
     * not valid UTF-8 (binary, or a legacy charset) has its invalid sequences
     * replaced, since MySQL in strict mode refuses to store them in a utf8mb4
     * column and the attempt row would fail to save.
     */
    private function excerpt(string $body): string
    {
        return mb_scrub(mb_strcut($body, 0, self::EXCERPT_BYTES, 'UTF-8'), 'UTF-8');
    }
}
