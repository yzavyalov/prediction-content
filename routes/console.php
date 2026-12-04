<?php

use App\Jobs\PollGeminiMarketGeneration;
use App\Jobs\ProcessMarketResolution;
use App\Jobs\CheckMarketResolution;
use App\Jobs\SendMarketResolutionResult;
use App\Models\MarketGenerationRun;
use App\Models\MarketResolutionRun;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Market Generation Recovery
|--------------------------------------------------------------------------
*/

Schedule::call(function () {
    MarketGenerationRun::query()
        ->where('status', 'running')
        ->whereIn('gemini_stage', [
            'url_context',
            'google_search',
        ])
        ->whereNotNull('gemini_interaction_id')
        ->where(function ($query) {
            $query
                ->whereNull('gemini_last_checked_at')
                ->orWhere(
                    'gemini_last_checked_at',
                    '<=',
                    now()->subMinutes(3)
                );
        })
        ->orderBy('id')
        ->chunkById(100, function ($runs) {
            foreach ($runs as $run) {
                PollGeminiMarketGeneration::dispatch($run->id);
            }
        });
})
    ->everyMinute()
    ->name('recover-gemini-market-generations')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Market Resolution Recovery
|--------------------------------------------------------------------------
*/

Schedule::call(function () {

    $now = now();

    $recoveryBefore = $now->copy()->subMinutes(3);
    $staleBefore = $now->copy()->subMinutes(5);

    $maxCallbackAttempts = max(
        1,
        (int) config(
            'services.wrangle.resolution_callback_max_attempts',
            10
        )
    );

    /*
    |--------------------------------------------------------------------------
    | Check existing queue jobs
    |--------------------------------------------------------------------------
    |
    | Include pending, delayed and reserved jobs.
    | Do not deserialize queue payloads.
    |
    */

    $jobExists = static function (
        string $queue,
        string $jobClass,
        int $runId
    ): bool {
        $connection = config(
            'queue.connections.database.connection'
        );

        $table = config(
            'queue.connections.database.table',
            'jobs'
        );

        $serializedProperty =
            's:21:"marketResolutionRunId";i:'
            . $runId
            . ';';

        $jobs = DB::connection($connection)
            ->table($table)
            ->where('queue', $queue)
            ->select(['id', 'payload'])
            ->lazyById(200);

        foreach ($jobs as $job) {
            $payload = json_decode(
                $job->payload,
                true
            );

            if (!is_array($payload)) {
                continue;
            }

            if (
                ($payload['data']['commandName'] ?? null)
                !== $jobClass
            ) {
                continue;
            }

            $command = $payload['data']['command'] ?? null;

            if (
                is_string($command)
                && str_contains(
                    $command,
                    $serializedProperty
                )
            ) {
                return true;
            }
        }

        return false;
    };

    /*
    |--------------------------------------------------------------------------
    | Recover pending resolution requests
    |--------------------------------------------------------------------------
    */

    MarketResolutionRun::query()
        ->pending()
        ->whereNull('gemini_interaction_id')
        ->where('created_at', '<=', $recoveryBefore)
        ->chunkById(100, function ($runs) use ($jobExists) {
            foreach ($runs as $run) {
                if ($jobExists(
                    'resolution',
                    ProcessMarketResolution::class,
                    $run->id
                )) {
                    continue;
                }

                ProcessMarketResolution::dispatch($run->id);
            }
        });

    /*
    |--------------------------------------------------------------------------
    | Recover interrupted Gemini submissions
    |--------------------------------------------------------------------------
    |
    | Never submit another paid request automatically
    | when the original submission result is uncertain.
    |
    */

    MarketResolutionRun::query()
        ->where(
            'status',
            MarketResolutionRun::STATUS_PROCESSING
        )
        ->whereNull('gemini_interaction_id')
        ->where('updated_at', '<=', $staleBefore)
        ->chunkById(100, function ($runs) use (
            $staleBefore,
            $now
        ) {
            foreach ($runs as $run) {
                $updated = MarketResolutionRun::query()
                    ->whereKey($run->id)
                    ->where(
                        'status',
                        MarketResolutionRun::STATUS_PROCESSING
                    )
                    ->whereNull('gemini_interaction_id')
                    ->where(
                        'updated_at',
                        '<=',
                        $staleBefore
                    )
                    ->update([
                        'status' =>
                            MarketResolutionRun::STATUS_FAILED,

                        'gemini_stage' => 'failed',

                        'winning_outcome_id' => null,
                        'sources' => '[]',

                        'error_message' =>
                            'Gemini submission interrupted or uncertain. '
                            . 'Automatic resubmission was prevented. '
                            . ($run->error_message ?? ''),

                        'next_check_at' => null,
                        'finished_at' => $now,

                        'callback_status' =>
                            MarketResolutionRun::CALLBACK_PENDING,

                        'callback_next_attempt_at' => $now,
                    ]);

                if ($updated === 1) {
                    Log::warning(
                        'Interrupted market resolution recovered',
                        [
                            'market_resolution_run_id' => $run->id,
                            'remote_market_id' =>
                                $run->remote_market_id,
                        ]
                    );
                }
            }
        });

    /*
    |--------------------------------------------------------------------------
    | Recover missing Gemini polling jobs
    |--------------------------------------------------------------------------
    */

    MarketResolutionRun::query()
        ->dueForPolling()
        ->where(function ($query) use ($recoveryBefore) {
            $query
                ->where(
                    'next_check_at',
                    '<=',
                    $recoveryBefore
                )
                ->orWhere(function ($query) use (
                    $recoveryBefore
                ) {
                    $query
                        ->whereNull('next_check_at')
                        ->where(
                            'updated_at',
                            '<=',
                            $recoveryBefore
                        );
                });
        })
        ->chunkById(100, function ($runs) use ($jobExists) {
            foreach ($runs as $run) {
                if ($jobExists(
                    'resolution-polling',
                    CheckMarketResolution::class,
                    $run->id
                )) {
                    continue;
                }

                CheckMarketResolution::dispatch($run->id);
            }
        });

    /*
    |--------------------------------------------------------------------------
    | Recover interrupted callback deliveries
    |--------------------------------------------------------------------------
    */

    MarketResolutionRun::query()
        ->finished()
        ->where(
            'callback_status',
            MarketResolutionRun::CALLBACK_SENDING
        )
        ->where(function ($query) use ($staleBefore) {
            $query
                ->where(
                    'callback_last_attempted_at',
                    '<=',
                    $staleBefore
                )
                ->orWhere(function ($query) use (
                    $staleBefore
                ) {
                    $query
                        ->whereNull('callback_last_attempted_at')
                        ->where(
                            'updated_at',
                            '<=',
                            $staleBefore
                        );
                });
        })
        ->chunkById(100, function ($runs) use (
            $staleBefore,
            $now,
            $maxCallbackAttempts
        ) {
            foreach ($runs as $run) {
                MarketResolutionRun::query()
                    ->whereKey($run->id)
                    ->where(
                        'callback_status',
                        MarketResolutionRun::CALLBACK_SENDING
                    )
                    ->where(
                        'callback_attempts',
                        $run->callback_attempts
                    )
                    ->where(function ($query) use (
                        $staleBefore
                    ) {
                        $query
                            ->where(
                                'callback_last_attempted_at',
                                '<=',
                                $staleBefore
                            )
                            ->orWhere(function ($query) use (
                                $staleBefore
                            ) {
                                $query
                                    ->whereNull(
                                        'callback_last_attempted_at'
                                    )
                                    ->where(
                                        'updated_at',
                                        '<=',
                                        $staleBefore
                                    );
                            });
                    })
                    ->update([
                        'callback_status' =>
                            MarketResolutionRun::CALLBACK_FAILED,

                        'callback_error_message' =>
                            'Callback delivery interrupted or uncertain.',

                        'callback_next_attempt_at' =>
                            $run->callback_attempts
                            < $maxCallbackAttempts
                                ? $now
                                : null,
                    ]);
            }
        });

    /*
    |--------------------------------------------------------------------------
    | Recover missing callback jobs
    |--------------------------------------------------------------------------
    */

    $callbackUrl = (string) config(
        'services.wrangle.resolution_callback_url'
    );

    $callbackSecret = (string) config(
        'services.wrangle.import_secret'
    );

    if (
        !filter_var($callbackUrl, FILTER_VALIDATE_URL)
        || parse_url($callbackUrl, PHP_URL_SCHEME) !== 'https'
        || trim($callbackSecret) === ''
    ) {
        return;
    }

    MarketResolutionRun::query()
        ->dueForCallback()
        ->where(
            'callback_attempts',
            '<',
            $maxCallbackAttempts
        )
        ->where(function ($query) use ($recoveryBefore) {
            $query
                ->where(
                    'callback_next_attempt_at',
                    '<=',
                    $recoveryBefore
                )
                ->orWhere(function ($query) use (
                    $recoveryBefore
                ) {
                    $query
                        ->whereNull('callback_next_attempt_at')
                        ->where(
                            'updated_at',
                            '<=',
                            $recoveryBefore
                        );
                });
        })
        ->chunkById(100, function ($runs) use ($jobExists) {
            foreach ($runs as $run) {
                if ($jobExists(
                    'resolution-callbacks',
                    SendMarketResolutionResult::class,
                    $run->id
                )) {
                    continue;
                }

                SendMarketResolutionResult::dispatch($run->id);
            }
        });

})
    ->everyMinute()
    ->name('recover-market-resolutions')
    ->withoutOverlapping(10);
