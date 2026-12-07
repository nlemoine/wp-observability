<?php

/**
 * The HTTP suite's fake OTLP receiver, a router script for `php -S` with several workers (PHP_CLI_SERVER_WORKERS): it
 * stores every request it receives, serves them back by trace id, and can hold its answer to the requests of a trace.
 * It validates nothing.
 *
 * - POST /v1/traces, /v1/logs, /v1/metrics: stored with the source "package"; the same under /collector with the source
 *   "collector". A body sent with `Content-Encoding: gzip` is stored decoded, its size the bytes received. Its trace ids
 *   are those of its "traceId" keys; a body without any, a metrics body, takes those of its `wpobs.trace_id`
 *   attributes, which the site writes on its resource and the Collector keeps when it forwards. Once no hold
 *   applies to one of the request's trace ids, it is answered with the first answer queued for one of its trace ids and
 *   its signal, taken once whichever worker answers, else with the default answer set for them, else 200 {}.
 * - Any method on /anything, or a path under it (httpbin's name): the site's outgoing call, stored with the source "site",
 *   its method, path, query and headers, and filed under the trace id of its traceparent header, none without one; the
 *   case finds a call without one by the token in its query. Answered 200 {} at once, held or not.
 * - GET /requests?trace_id=…: the stored requests carrying that trace id, in order of arrival, each with the time it was
 *   answered and the status it was answered with (both null while it waits); with an empty trace_id, those carrying
 *   none; without trace_id, every stored request.
 * - DELETE /requests: forgets every request, every hold and every answer queued or set.
 * - PUT /hold?trace_id=… and DELETE /hold?trace_id=…: a hold is an instruction for the requests of one trace; it ends
 *   by itself after HOLD_SECONDS.
 * - POST /responses?trace_id=…&signal=…: queues an answer, `{"status": …, "headers": {name: [values]}, "body": "…"}`;
 *   PUT /default-response with the same query and body sets the answer given once the queue is empty;
 *   DELETE /responses?trace_id=… forgets both, for every signal of the trace.
 * - GET /ping: pong.
 *
 * One file per request in DIRECTORY (a tmpfs), written aside then renamed so that a reader in another worker never
 * sees half of one; times come from hrtime(), one monotonic clock for every worker. A queued answer is a file too,
 * taken by renaming it: one worker only can. The script runs on two servers of one container (compose.yaml): the OTLP
 * requests go to one, the reads and holds to the other, so that a worker holding an answer never has a read queued
 * behind it.
 */

declare(strict_types=1);

const DIRECTORY = '/tmp/receiver';
const HOLD_SECONDS = 15;
/** The resource attribute the suite's site writes under its metrics flag: the trace id of the request that measured. */
const TRACE_ID_ATTRIBUTE = 'wpobs.trace_id';

/** Writes $data as JSON to $file, aside first: rename() is atomic. */
function wpobs_write(string $file, mixed $data): void
{
    $aside = $file . '.' . \getmypid() . '.tmp';
    \file_put_contents($aside, \json_encode($data, \JSON_THROW_ON_ERROR));
    \rename($aside, $file);
}

function wpobs_read(string $file): mixed
{
    $contents = @\file_get_contents($file);

    return $contents === false ? null : \json_decode($contents, true);
}

function wpobs_answer(int $status, mixed $data): void
{
    \http_response_code($status);
    \header('Content-Type: application/json');
    echo \json_encode($data, \JSON_THROW_ON_ERROR);
}

/**
 * Every trace id of a decoded OTLP body, lowercased: found by walking the body for a "traceId" key, so that the three
 * signals' shapes need no knowledge here.
 *
 * @return list<string>
 */
function wpobs_trace_ids(mixed $node): array
{
    if (!\is_array($node)) {
        return [];
    }
    $ids = [];
    foreach ($node as $key => $value) {
        if ($key === 'traceId' && \is_string($value) && $value !== '') {
            $ids[] = \strtolower($value);
        } elseif (\is_array($value)) {
            $ids = [...$ids, ...wpobs_trace_ids($value)];
        }
    }

    return \array_values(\array_unique($ids));
}

/**
 * Every string value of a TRACE_ID_ATTRIBUTE attribute of a decoded OTLP body, lowercased: the trace ids of a body that
 * carries no "traceId" key, a metrics body, which the suite's site marks with the trace id of its request.
 *
 * @return list<string>
 */
function wpobs_attribute_trace_ids(mixed $node): array
{
    if (!\is_array($node)) {
        return [];
    }
    if (($node['key'] ?? null) === TRACE_ID_ATTRIBUTE && \is_string($node['value']['stringValue'] ?? null) && $node['value']['stringValue'] !== '') {
        return [\strtolower($node['value']['stringValue'])];
    }
    $ids = [];
    foreach ($node as $value) {
        if (\is_array($value)) {
            $ids = [...$ids, ...wpobs_attribute_trace_ids($value)];
        }
    }

    return \array_values(\array_unique($ids));
}

/** Whether a hold that has not ended applies to one of $traceIds. */
function wpobs_is_held(array $traceIds): bool
{
    foreach ($traceIds as $traceId) {
        $hold = wpobs_read(DIRECTORY . '/hold-' . $traceId . '.json');
        if (\is_array($hold) && \hrtime(true) < $hold['expires_at']) {
            return true;
        }
    }

    return false;
}

/**
 * The answer to a request of $signal carrying $traceIds: the oldest one queued for one of them, taken by renaming its
 * file so that no other worker gives it too, else the default answer set for one of them, else null.
 *
 * @param list<string> $traceIds
 * @return ?array{status: int, headers: array<string, list<string>>, body: string}
 */
function wpobs_take_response(array $traceIds, string $signal): ?array
{
    foreach ($traceIds as $traceId) {
        $queued = \glob(DIRECTORY . '/response-' . $traceId . '-' . $signal . '-*.json') ?: [];
        \sort($queued);
        foreach ($queued as $file) {
            $taken = $file . '.' . \getmypid() . '.taken';
            if (@\rename($file, $taken)) {
                $response = wpobs_read($taken);
                @\unlink($taken);

                return $response;
            }
        }
    }
    foreach ($traceIds as $traceId) {
        $response = wpobs_read(DIRECTORY . '/default-response-' . $traceId . '-' . $signal . '.json');
        if (\is_array($response)) {
            return $response;
        }
    }

    return null;
}

/** The answer a test queues or sets, read from the request's JSON body; null when it is not one. */
function wpobs_read_response(): ?array
{
    $response = \json_decode((string) \file_get_contents('php://input'), true);
    if (!\is_array($response) || !\is_int($response['status'] ?? null) || !\is_array($response['headers'] ?? []) || !\is_string($response['body'] ?? '')) {
        return null;
    }

    return ['status' => $response['status'], 'headers' => $response['headers'] ?? [], 'body' => $response['body'] ?? ''];
}

if (!\is_dir(DIRECTORY)) {
    @\mkdir(DIRECTORY, 0777, true);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) \parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH);
$traceId = \strtolower((string) ($_GET['trace_id'] ?? ''));

if ($path === '/ping') {
    echo 'pong';

    return;
}

if ($method === 'POST' && \preg_match('#^(/collector)?/v1/(traces|logs|metrics)$#', $path, $matches) === 1) {
    $receivedAt = \hrtime(true);
    $received = (string) \file_get_contents('php://input');
    $body = \strtolower(\trim((string) ($_SERVER['HTTP_CONTENT_ENCODING'] ?? ''))) === 'gzip' ? (string) @\gzdecode($received) : $received;
    $decoded = \json_decode($body, true);
    $traceIds = wpobs_trace_ids($decoded);
    if ($traceIds === []) {
        $traceIds = wpobs_attribute_trace_ids($decoded);
    }
    $name = \sprintf('%s/%020d-%s', DIRECTORY, $receivedAt, \bin2hex(\random_bytes(4)));
    wpobs_write($name . '.json', [
        'source' => $matches[1] === '' ? 'package' : 'collector',
        'signal' => $matches[2],
        'headers' => \array_change_key_case(\getallheaders()),
        'size' => \strlen($received),
        'trace_ids' => $traceIds,
        'received_at' => $receivedAt,
        'body' => $decoded,
    ]);
    // The hold: the request is stored, its answer waits.
    while (wpobs_is_held($traceIds)) {
        \usleep(5_000);
    }
    $response = wpobs_take_response($traceIds, $matches[2]) ?? ['status' => 200, 'headers' => [], 'body' => '{}'];
    wpobs_write($name . '.answered', ['answered_at' => \hrtime(true), 'status' => $response['status']]);
    \http_response_code($response['status']);
    \header('Content-Type: application/json');
    foreach ($response['headers'] as $header => $values) {
        foreach ((array) $values as $index => $value) {
            \header($header . ': ' . $value, $index === 0);
        }
    }
    echo $response['body'];

    return;
}

if ($path === '/anything' || \str_starts_with($path, '/anything/')) {
    $receivedAt = \hrtime(true);
    $headers = \array_change_key_case(\getallheaders());
    $traceparent = \strtolower(\trim((string) ($headers['traceparent'] ?? '')));
    $name = \sprintf('%s/%020d-%s', DIRECTORY, $receivedAt, \bin2hex(\random_bytes(4)));
    wpobs_write($name . '.json', [
        'source' => 'site',
        'signal' => null,
        'method' => $method,
        'path' => $path,
        'query' => $_GET,
        'headers' => $headers,
        'size' => \strlen((string) \file_get_contents('php://input')),
        'trace_ids' => \preg_match('/^[0-9a-f]{2}-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}$/', $traceparent, $matches) === 1 ? [$matches[1]] : [],
        'received_at' => $receivedAt,
        'body' => null,
    ]);
    wpobs_write($name . '.answered', ['answered_at' => \hrtime(true), 'status' => 200]);
    wpobs_answer(200, new \stdClass());

    return;
}

if ($path === '/requests' && $method === 'GET') {
    $requests = [];
    foreach (\glob(DIRECTORY . '/*.json') ?: [] as $file) {
        // A stored request's name: its arrival, then random bytes; holds and answers have names of their own.
        if (\preg_match('/^\d{20}-[0-9a-f]{8}\.json$/', \basename($file)) !== 1) {
            continue;
        }
        $request = wpobs_read($file);
        if (!\is_array($request)) {
            continue;
        }
        // An empty trace_id asks for the requests carrying none: the suite counts them without reading every body.
        if (isset($_GET['trace_id']) && ($traceId === '' ? $request['trace_ids'] !== [] : !\in_array($traceId, $request['trace_ids'], true))) {
            continue;
        }
        $answered = wpobs_read(\substr($file, 0, -5) . '.answered');
        $request['answered_at'] = \is_array($answered) ? $answered['answered_at'] : null;
        $request['status'] = \is_array($answered) ? $answered['status'] : null;
        $requests[] = $request;
    }
    \usort($requests, static fn (array $first, array $second): int => $first['received_at'] <=> $second['received_at']);
    wpobs_answer(200, $requests);

    return;
}

if ($path === '/requests' && $method === 'DELETE') {
    foreach (\glob(DIRECTORY . '/*') ?: [] as $file) {
        @\unlink($file);
    }
    wpobs_answer(200, new \stdClass());

    return;
}

if (($path === '/responses' && ($method === 'POST' || $method === 'DELETE')) || ($path === '/default-response' && $method === 'PUT')) {
    $signal = (string) ($_GET['signal'] ?? '');
    if (\preg_match('/^[0-9a-f]{32}$/', $traceId) !== 1 || ($method !== 'DELETE' && !\in_array($signal, ['traces', 'logs', 'metrics'], true))) {
        wpobs_answer(400, ['error' => 'trace_id must be 32 lowercase hexadecimal characters, signal traces, logs or metrics']);

        return;
    }
    if ($method === 'DELETE') {
        foreach ([...(\glob(DIRECTORY . '/response-' . $traceId . '-*') ?: []), ...(\glob(DIRECTORY . '/default-response-' . $traceId . '-*') ?: [])] as $file) {
            @\unlink($file);
        }
        wpobs_answer(200, new \stdClass());

        return;
    }
    $response = wpobs_read_response();
    if ($response === null) {
        wpobs_answer(400, ['error' => 'the body must be {"status": int, "headers": {name: [values]}, "body": string}']);

        return;
    }
    wpobs_write($method === 'POST'
        ? \sprintf('%s/response-%s-%s-%020d-%s.json', DIRECTORY, $traceId, $signal, \hrtime(true), \bin2hex(\random_bytes(4)))
        : \sprintf('%s/default-response-%s-%s.json', DIRECTORY, $traceId, $signal), $response);
    wpobs_answer(200, new \stdClass());

    return;
}

if ($path === '/hold' && ($method === 'PUT' || $method === 'DELETE')) {
    if (\preg_match('/^[0-9a-f]{32}$/', $traceId) !== 1) {
        wpobs_answer(400, ['error' => 'trace_id must be 32 lowercase hexadecimal characters']);

        return;
    }
    $file = DIRECTORY . '/hold-' . $traceId . '.json';
    if ($method === 'PUT') {
        wpobs_write($file, ['expires_at' => \hrtime(true) + HOLD_SECONDS * 1_000_000_000]);
    } else {
        @\unlink($file);
    }
    wpobs_answer(200, new \stdClass());

    return;
}

wpobs_answer(404, ['error' => 'no route', 'method' => $method, 'path' => $path]);
