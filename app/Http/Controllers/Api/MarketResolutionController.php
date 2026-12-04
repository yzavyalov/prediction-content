<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\MarketResolutionRequest;
use App\Jobs\ProcessMarketResolution;
use App\Models\MarketResolutionRun;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use App\Jobs\SendMarketResolutionResult;
use App\Services\Resolution\MarketResolutionCallbackService;

class MarketResolutionController extends Controller
{
    private const LOCK_TIMEOUT = 5;

    public function store(
        MarketResolutionRequest $request
    ): JsonResponse {
        $data = $request->resolutionData();

        $lockName = 'market-resolution:'
            . $data['remote_market_id'];

        $connection = DB::connection();

        /*
         * Serialize incoming resolution requests
         * for the same remote market.
         */

        $lock = $connection->selectOne(
            'SELECT GET_LOCK(?, ?) AS acquired',
            [
                $lockName,
                self::LOCK_TIMEOUT,
            ],
            false
        );

        if ((int) ($lock->acquired ?? 0) !== 1) {
            return response()->json([
                'message' => 'Market resolution is temporarily busy.',
                'request_id' => $data['request_id'],
                'market_id' => $data['remote_market_id'],
            ], 503)->header('Retry-After', '5');
        }

        try {
            $result = $connection->transaction(
                function () use ($data): array {

                    /*
                     * Check request idempotency first.
                     */

                    $existing = MarketResolutionRun::query()
                        ->where(
                            'request_id',
                            $data['request_id']
                        )
                        ->first();

                    if ($existing !== null) {
                        return [
                            'type' => $this->matchesRequest(
                                $existing,
                                $data
                            )
                                ? 'existing'
                                : 'conflict',

                            'run' => $existing,
                        ];
                    }

                    /*
                     * Do not allow multiple active
                     * resolution runs for the same market.
                     */

                    $active = MarketResolutionRun::query()
                        ->where(
                            'remote_market_id',
                            $data['remote_market_id']
                        )
                        ->whereIn(
                            'status',
                            MarketResolutionRun::activeStatuses()
                        )
                        ->first();

                    if ($active !== null) {
                        return [
                            'type' => 'active',
                            'run' => $active,
                        ];
                    }

                    /*
                     * Persist the original market data.
                     */

                    $run = MarketResolutionRun::create([
                        'request_id' => $data['request_id'],

                        'remote_market_id' =>
                            $data['remote_market_id'],

                        'question' => $data['question'],

                        'description' => $data['description'],

                        'outcomes' => $data['outcomes'],

                        'status' =>
                            MarketResolutionRun::STATUS_PENDING,

                        'callback_status' =>
                            MarketResolutionRun::CALLBACK_PENDING,
                    ]);

                    return [
                        'type' => 'created',
                        'run' => $run,
                    ];
                }
            );

        } catch (UniqueConstraintViolationException $e) {
            /*
             * Handle concurrent requests with the same
             * request_id but different remote market IDs.
             */

            $existing = MarketResolutionRun::query()
                ->where(
                    'request_id',
                    $data['request_id']
                )
                ->useWritePdo()
                ->first();

            if ($existing === null) {
                throw $e;
            }

            $result = [
                'type' => $this->matchesRequest(
                    $existing,
                    $data
                )
                    ? 'existing'
                    : 'conflict',

                'run' => $existing,
            ];

        } finally {
            /*
             * Always release the database advisory lock.
             */

            $connection->selectOne(
                'SELECT RELEASE_LOCK(?) AS released',
                [$lockName],
                false
            );
        }

        /** @var MarketResolutionRun $run */
        $run = $result['run'];

        /*
         * The same request_id cannot be reused
         * with different market data.
         */

        if ($result['type'] === 'conflict') {
            return response()->json([
                'message' =>
                    'Request ID already exists with different data.',

                'request_id' => $data['request_id'],

                'market_id' => $data['remote_market_id'],
            ], 409);
        }

        /*
         * Another resolution request for this
         * market is already being processed.
         */

        if ($result['type'] === 'active') {
            return response()->json([
                'message' =>
                    'An active resolution already exists for this market.',

                'request_id' => $data['request_id'],

                'market_id' => $data['remote_market_id'],

                'active_request_id' => $run->request_id,

                'status' => $run->status,
            ], 409);
        }

        /*
         * Return the existing resolution run
         * without creating another Gemini request.
         */

        if ($result['type'] === 'existing') {
            try {
                if (
                    $run->isFinished()
                    && app(MarketResolutionCallbackService::class)
                        ->prepareRedelivery($run)
                ) {
                    SendMarketResolutionResult::dispatch($run->id);
                }
            } catch (Throwable $e) {
                Log::error(
                    'Failed to prepare or dispatch callback redelivery',
                    [
                        'market_resolution_run_id' => $run->id,
                        'request_id' => $run->request_id,
                        'remote_market_id' => $run->remote_market_id,
                        'message' => $e->getMessage(),
                    ]
                );
            }

            $run->refresh();

            return $this->resolutionResponse(
                $run,
                false
            );
        }

        /*
         * Dispatch only after the database
         * transaction has been committed.
         */

        try {
            ProcessMarketResolution::dispatch($run->id);

        } catch (Throwable $e) {
            /*
             * The request has already been persisted.
             *
             * Do not delete it or create another run.
             * The recovery scheduler will dispatch
             * the pending resolution again.
             */

            Log::error(
                'Failed to dispatch market resolution job',
                [
                    'market_resolution_run_id' => $run->id,

                    'request_id' => $run->request_id,

                    'remote_market_id' => $run->remote_market_id,

                    'message' => $e->getMessage(),
                ]
            );
        }

        Log::info(
            'Market resolution request accepted',
            [
                'market_resolution_run_id' => $run->id,

                'request_id' => $run->request_id,

                'remote_market_id' => $run->remote_market_id,
            ]
        );

        return $this->resolutionResponse(
            $run,
            true
        );
    }

    private function matchesRequest(
        MarketResolutionRun $run,
        array $data
    ): bool {
        return
            (int) $run->remote_market_id
            === $data['remote_market_id']

            && $run->question
            === $data['question']

            && $run->description
            === $data['description']

            && $this->normalizeOutcomes(
                $run->outcomes ?? []
            ) === $this->normalizeOutcomes(
                $data['outcomes']
            );
    }

    private function normalizeOutcomes(
        array $outcomes
    ): array {
        $normalized = array_map(
            static fn (array $outcome): array => [
                'id' => (int) $outcome['id'],

                'title' => (string) $outcome['title'],
            ],
            $outcomes
        );

        /*
         * Outcome order does not affect
         * request identity.
         */

        usort(
            $normalized,
            static fn (array $a, array $b): int =>
                $a['id'] <=> $b['id']
        );

        return $normalized;
    }

    private function resolutionResponse(
        MarketResolutionRun $run,
        bool $created
    ): JsonResponse {
        return response()->json([
            'message' => $created
                ? 'Market resolution request accepted.'
                : 'Market resolution request already exists.',

            'request_id' => $run->request_id,

            'market_id' => $run->remote_market_id,

            'resolution_run_id' => $run->id,

            'status' => $run->status,

            'callback_status' => $run->callback_status,

            'created' => $created,

        ], $created ? 202 : 200);
    }
}
