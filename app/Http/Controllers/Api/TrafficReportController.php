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

    /** 回执保留天数：只要活过一个重试窗口就够。 */
    private const RECEIPT_TTL_DAYS = 7;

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
            /*
             * 幂等键。agent 是「本地 spool + 失败重试」的：面板收下了但响应在
             * 路上丢了，agent 会把同一批字节再发一次——没有这个键就是重复计费。
             * 老 agent 不带，仍然照常计量（向后兼容），只是没有重放保护。
             */
            'report_id' => ['nullable', 'string', 'max:64'],
        ]);

        $reportId = trim((string) ($data['report_id'] ?? ''));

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
        $duplicate = false;

        /*
         * The bucket is the operator's calendar day, not the UTC one, so a
         * report at 01:00 local time does not land on yesterday. Rows written
         * before this change carry the UTC date, so history has a one-day seam
         * wherever the two dates differed.
         */
        $recordedOn = now()->setTimezone(config('app.display_timezone'))->toDateString();

        DB::transaction(function () use ($data, $known, $node, $recordedOn, $reportId, &$accepted, &$bytes, &$acceptedUuids, &$duplicate) {
            /*
             * 回执和计量必须在同一个事务里：先插回执再计量，事务失败时回执一起
             * 回滚——否则会留下一张"已收下"的回执，而这批数据其实没记进去，
             * agent 重试时就会被当成重复而丢弃，流量静默丢失。
             */
            if ($reportId !== '') {
                $inserted = DB::table('traffic_report_receipts')->insertOrIgnore([
                    'node_id' => $node->id,
                    'report_id' => $reportId,
                    'bytes' => 0,
                    'accounts' => 0,
                    'created_at' => now(),
                ]);

                if ($inserted === 0) {
                    $duplicate = true;

                    return;
                }
            }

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

            if ($reportId !== '') {
                DB::table('traffic_report_receipts')
                    ->where('node_id', $node->id)
                    ->where('report_id', $reportId)
                    ->update(['bytes' => $bytes, 'accounts' => $accepted]);
            }

            /*
             * 节点的已用流量计数器。`nodes.traffic_cap_gb` 之前一直没人读，
             * 运营者以为设了上限就会停，其实照跑。有了这个计数器，订阅接口才能
             * 在 O(1) 里判断要不要把这个节点发出去。
             */
            if ($bytes > 0) {
                Node::query()->whereKey($node->id)->increment('traffic_used_bytes', $bytes);
            }
        });

        if ($duplicate) {
            return response()->json([
                'accepted' => 0,
                'bytes' => 0,
                'rejected' => 0,
                'report_id' => $reportId,
                // 明确告诉 agent"这批已经收过了"，它就不必再重试。
                'duplicate' => true,
            ]);
        }

        $this->pruneOldReceipts();

        return response()->json([
            'accepted' => $accepted,
            'bytes' => $bytes,
            // Counted in unique uuids on both sides: a node that repeats a uuid
            // within one batch used to make this figure negative.
            'rejected' => max(0, $uuids->count() - count($acceptedUuids)),
            'report_id' => $reportId !== '' ? $reportId : (string) Str::uuid(),
        ]);
    }

    /**
     * 回执只需要活过一个重试窗口。
     *
     * 概率清理而不是每次上报都删：一次 DELETE 扫索引对高频率上报的节点是纯浪费，
     * 1% 的概率已经足够把表压在一个很小的规模上。
     */
    private function pruneOldReceipts(): void
    {
        if (random_int(1, 100) !== 1) {
            return;
        }

        DB::table('traffic_report_receipts')
            ->where('created_at', '<', now()->subDays(self::RECEIPT_TTL_DAYS))
            ->delete();
    }
}
