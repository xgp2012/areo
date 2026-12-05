<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Node;
use App\Models\TrafficLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Node agents push per-user usage here.
 *
 * Payload:
 *   { "users": [ { "uuid": "...", "upload": 123, "download": 456 } ] }
 *
 * Upload/download are deltas in bytes. The node authenticates with its
 * `password` column as a bearer token; a successful report accumulates the
 * delta onto the user's running total and appends it to today's traffic log.
 */
class TrafficReportController extends Controller
{
    /**
     * A node may not claim more than 1 TB for one account in a single report.
     *
     * Without a ceiling `upload + download` overflowed PHP's integer range and
     * became a float, which MySQL rejected as "Out of range value for column
     * 'traffic_used'" — a 500 that rolled back the whole batch, so every other
     * account in the same report lost its usage too.
     */
    private const MAX_BYTES_PER_ACCOUNT = 1024 ** 4;

    /** Bounds the validation rules and the uuid lookup in one request. */
    private const MAX_ACCOUNTS_PER_REPORT = 1000;

    public function __invoke(Request $request, Node $node): JsonResponse
    {
        if (! $node->is_active) {
            return response()->json(['message' => '节点已停用。'], 403);
        }

        $token = $request->bearerToken() ?? $request->input('token');

        if (! is_string($token) || ! $node->password || ! hash_equals($node->password, $token)) {
            return response()->json(['message' => '节点密钥无效。'], 401);
        }

        $data = $request->validate([
            'users' => ['required', 'array', 'max:'.self::MAX_ACCOUNTS_PER_REPORT],
            'users.*.uuid' => ['required', 'string', 'max:64'],
            'users.*.upload' => ['required', 'integer', 'min:0', 'max:'.self::MAX_BYTES_PER_ACCOUNT],
            'users.*.download' => ['required', 'integer', 'min:0', 'max:'.self::MAX_BYTES_PER_ACCOUNT],
        ]);

        $uuids = collect($data['users'])->pluck('uuid')->unique();

        // Chunked: an unbounded whereIn bound one parameter per uuid, and 20k of
        // them took 33 seconds on a single-process server.
        $known = collect();

        foreach ($uuids->chunk(500) as $chunk) {
            $known = $known->merge(User::query()->whereIn('uuid', $chunk->all())->pluck('id', 'uuid'));
        }

        $accepted = 0;
        $bytes = 0;
        $acceptedUuids = [];

        /*
         * The bucket is the operator's calendar day, not the UTC one, so a
         * report at 01:00 local time does not land on yesterday. Rows written
         * before this change carry the UTC date, so history has a one-day seam
         * wherever the two dates differed.
         */
        $recordedOn = now()->setTimezone(config('app.display_timezone'))->toDateString();

        DB::transaction(function () use ($data, $known, $node, $recordedOn, &$accepted, &$bytes, &$acceptedUuids) {
            foreach ($data['users'] as $row) {
                $userId = $known[$row['uuid']] ?? null;

                if ($userId === null) {
                    continue;
                }

                $upload = (int) $row['upload'];
                $download = (int) $row['download'];
                $delta = $upload + $download;

                if ($delta === 0) {
                    continue;
                }

                User::query()->whereKey($userId)->increment('traffic_used', $delta);

                TrafficLog::query()->create([
                    'user_id' => $userId,
                    'node_id' => $node->id,
                    'upload' => $upload,
                    'download' => $download,
                    'recorded_on' => $recordedOn,
                ]);

                $accepted++;
                $bytes += $delta;
                $acceptedUuids[$row['uuid']] = true;
            }
        });

        return response()->json([
            'accepted' => $accepted,
            'bytes' => $bytes,
            // Counted in unique uuids on both sides: a node that repeats a uuid
            // within one batch used to make this figure negative.
            'rejected' => max(0, $uuids->count() - count($acceptedUuids)),
            'report_id' => (string) Str::uuid(),
        ]);
    }
}
