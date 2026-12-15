<?php

namespace KaevCMS\Modules\Voting\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use KaevCMS\Modules\Voting\Contracts\VotingProvider;
use KaevCMS\Modules\Voting\Data\VoteEventPage;
use KaevCMS\Modules\Voting\Data\VoteInvitation;
use KaevCMS\Modules\Voting\Services\VoteEventDecoder;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class KTreonProvider implements VotingProvider
{
    private const API = 'https://ktreon.com/api/v1/projects/';

    private const MAX_RESPONSE_BYTES = 16384;

    public function code(): string
    {
        return 'ktreon';
    }

    public function name(): string
    {
        return 'KTreon';
    }

    public static function validProjectId(string $projectId): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $projectId) === 1
            && $projectId !== '00000000-0000-0000-0000-000000000000';
    }

    public static function validKey(#[\SensitiveParameter] string $key): bool
    {
        return preg_match('/\Akti_[A-Za-z0-9_-]{43}\z/D', $key) === 1;
    }

    public function check(string $projectId, #[\SensitiveParameter] string $key): string
    {
        // Same strict reader as synchronization, without writing the cursor or events.
        return $this->readEvents($projectId, $key, '0', 1)->result;
    }

    public function readEvents(string $projectId, #[\SensitiveParameter] string $key, string $cursor, int $limit = 100): VoteEventPage
    {
        if (! self::validProjectId($projectId) || ! self::validKey($key)
            || ! VoteEventDecoder::validCursor($cursor) || $limit < 1 || $limit > 100) {
            return new VoteEventPage('not_configured');
        }

        try {
            $deadline = hrtime(true) + 10_000_000_000;
            $response = Http::withToken($key)->acceptJson()
                ->connectTimeout(3)->timeout(8)
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'read_timeout' => 3])
                ->get(self::API.$projectId.'/vote-events', ['cursor' => $cursor, 'limit' => $limit]);

            try {
                if ($response->status() === 429) {
                    $retry = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT);

                    return new VoteEventPage('rate_limited', retryAfter: max(60, min(3600, $retry === false ? 60 : $retry)));
                }
                if ($response->status() !== 200) {
                    return new VoteEventPage(in_array($response->status(), [401, 403], true) ? 'unauthorized' : 'unavailable');
                }

                return (new VoteEventDecoder)->decode($this->readJson($response, $deadline, 131072, false), $projectId, $cursor, $limit);
            } finally {
                $response->toPsrResponse()->getBody()->close();
            }
        } catch (\JsonException) {
            return new VoteEventPage('invalid_response');
        } catch (Throwable) {
            return new VoteEventPage('unavailable');
        }
    }

    public function invite(string $projectId, #[\SensitiveParameter] string $key, string $requestId, string $playerRef): VoteInvitation
    {
        if (! self::validProjectId($projectId) || ! self::validKey($key)
            || ! self::validProjectId($requestId) || preg_match('/\A[A-Za-z0-9_-]{8,128}\z/D', $playerRef) !== 1) {
            return new VoteInvitation('not_configured');
        }

        $started = hrtime(true);
        $trace = ['stage' => 'request', 'status' => null, 'bytes' => 0];
        try {
            $response = Http::withToken($key)->acceptJson()->asJson()
                ->withHeaders(['Idempotency-Key' => $requestId])
                ->connectTimeout(3)->timeout(8)
                ->withOptions([
                    'allow_redirects' => false,
                    'stream' => true,
                    'read_timeout' => 3,
                    // Preserve the status even if the transport fails before returning a Laravel response.
                    'on_headers' => static function (ResponseInterface $response) use (&$trace): void {
                        $trace['stage'] = 'response_headers';
                        $trace['status'] = $response->getStatusCode();
                    },
                ])
                ->post(self::API.$projectId.'/vote-intents', ['player_ref' => $playerRef]);

            try {
                $result = $this->decodeInvitation($response, $started + 10_000_000_000, $trace);
            } finally {
                // A close failure must not hide an earlier read/decode exception.
                try {
                    $response->toPsrResponse()->getBody()->close();
                } catch (Throwable $e) {
                    $this->logFailure(['stage' => 'close'] + $trace, $started, 'close_failed', $e);
                }
            }
        } catch (Throwable $e) {
            // An uncertain POST must be retried with the original idempotency key.
            $reason = $e instanceof \JsonException ? 'invalid_response' : 'unavailable';
            $this->logFailure($trace, $started, $reason, $e);

            return new VoteInvitation($reason);
        }

        if (in_array($result->result, ['unavailable', 'invalid_response', 'unauthorized'], true)) {
            $this->logFailure($trace, $started, $result->result);
        }

        return $result;
    }

    /** @param array<string, int|string|null> $trace */
    private function decodeInvitation(Response $response, int|float $deadline, array &$trace): VoteInvitation
    {
        $trace['stage'] = 'http_status';
        $status = $trace['status'] = $response->status();
        if ($status === 429) {
            $retry = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT);

            return new VoteInvitation('rate_limited', retryAfter: max(60, min(3600, $retry === false ? 60 : $retry)));
        }
        if (! in_array($status, [200, 201, 409], true)) {
            return new VoteInvitation(in_array($status, [401, 403], true) ? 'unauthorized' : 'unavailable');
        }

        $data = $this->readJson($response, $deadline, trace: $trace);
        if ($status === 409) {
            if (is_array($data) && ($data['error'] ?? null) === 'intent_unavailable') {
                return new VoteInvitation('expired');
            }
            if (is_array($data)) {
                $trace['stage'] = ($data['error'] ?? null) === 'idempotency_conflict' ? 'idempotency_conflict' : 'conflict';
            }

            return new VoteInvitation('unavailable');
        }

        if (! is_array($data)) {
            return new VoteInvitation('invalid_response');
        }
        $trace['stage'] = 'intent_id';
        if (! is_string($data['intent_id'] ?? null) || ! self::validProjectId($data['intent_id'])) {
            return new VoteInvitation('invalid_response');
        }
        $trace['stage'] = 'vote_url';
        if (! is_string($data['vote_url'] ?? null)
            || preg_match('#\Ahttps://ktreon\.com/vote/kvi_[A-Za-z0-9_-]{43}\z#D', $data['vote_url']) !== 1) {
            return new VoteInvitation('invalid_response');
        }
        $trace['stage'] = 'expires_at';
        $expiry = VoteEventDecoder::utcDate($data['expires_at'] ?? null);
        if ($expiry === null) {
            return new VoteInvitation('invalid_response');
        }
        $expiresAt = CarbonImmutable::parse($expiry, 'UTC');
        $trace['stage'] = 'expiry_window';
        if ($expiresAt->isPast() || $expiresAt->greaterThan(CarbonImmutable::now('UTC')->addMinutes(11))) {
            return new VoteInvitation('invalid_response');
        }

        $trace['stage'] = 'invitation';

        return new VoteInvitation('ok', $data['intent_id'], $data['vote_url'], $expiresAt);
    }

    /** @param array<string, int|string|null> $trace */
    private function logFailure(array $trace, int|float $started, string $reason, ?Throwable $error = null): void
    {
        // Never pass a request, response, raw header, identifier or exception object to the logger.
        try {
            Log::warning('KTreon vote-intents failure', [
                'result' => $reason,
                'stage' => $trace['stage'],
                'http_status' => $trace['status'],
                'declared_bytes' => $trace['length'] ?? null,
                'received_bytes' => $trace['bytes'],
                'elapsed_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                'exception_class' => $error === null ? null : explode('@', $error::class, 2)[0],
                'previous_class' => $error?->getPrevious() === null ? null : explode('@', $error->getPrevious()::class, 2)[0],
                'json_error' => $error instanceof \JsonException ? $error->getCode() : null,
            ]);
        } catch (Throwable) {
            // Logging must not alter invitation or retry semantics.
        }
    }

    /** @param array<string, int|string|null> $trace */
    private function readJson(Response $response, int|float $deadline, int $maxBytes = self::MAX_RESPONSE_BYTES, bool $associative = true, array &$trace = []): mixed
    {
        $trace['stage'] = 'content_type';
        $contentType = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));
        if ($contentType !== 'application/json') {
            return null;
        }

        $trace['stage'] = 'content_length';
        $rawLength = trim($response->header('Content-Length'));
        $length = null;
        if ($rawLength !== '') {
            if (! ctype_digit($rawLength)) {
                return null;
            }
            $length = $trace['length'] = (int) $rawLength;
            if ($length > $maxBytes) {
                return null;
            }
        }

        $trace['stage'] = 'stream_open';
        $stream = $response->toPsrResponse()->getBody();
        $body = '';
        $trace['bytes'] = 0;
        while (true) {
            if (hrtime(true) > $deadline) {
                $trace['stage'] = 'deadline';

                return null;
            }
            $trace['stage'] = 'stream_eof';
            if ($stream->eof()) {
                break;
            }
            // Read one extra byte at the limit to distinguish EOF from an oversized body.
            $trace['stage'] = 'stream_read';
            $chunk = $stream->read(min(4096, $maxBytes + 1 - $trace['bytes']));
            $trace['bytes'] += strlen($chunk);
            if ($trace['bytes'] > $maxBytes) {
                $trace['stage'] = 'size_limit';

                return null;
            }
            $trace['stage'] = 'stream_eof';
            if ($chunk === '' && ! $stream->eof()) {
                $trace['stage'] = 'empty_read';

                return null;
            }
            $body .= $chunk;
        }
        if ($length !== null && $trace['bytes'] !== $length) {
            $trace['stage'] = 'length_mismatch';

            return null;
        }

        $trace['stage'] = 'json';

        return json_decode($body, $associative, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
