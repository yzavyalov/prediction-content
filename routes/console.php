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

Schedule::call(fn () => app(\App\Services\Generation\PipelineRecoveryService::class)->recover())->everyMinute()->name('pipeline-recovery')->withoutOverlapping(10);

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

// Maintenance only: stop all workers and scheduler before applying.
Artisan::command('pipeline:reset-dedup-queue {--apply} {--offline}', function () {
    $db = DB::connection(config('queue.connections.database.connection'));
    $table = config('queue.connections.database.table', 'jobs');
    $queues = ['event-deduplication', 'event-deduplication-polling'];
    $classes = [\App\Jobs\ProcessEventDeduplicationBatch::class, \App\Jobs\PollEventDeduplicationBatch::class];
    $apply = (bool) $this->option('apply');
    if ($apply && !$this->option('offline')) {
        $this->error('Stop ALL workers and scheduler, then explicitly pass --offline.');
        return 1;
    }
    return $db->transaction(function () use ($db, $table, $queues, $classes, $apply) {
        $query = $db->table($table)->whereIn('queue', $queues)->orderBy('id');
        $rows = ($apply ? $query->lockForUpdate() : $query)->get();
        foreach ($rows as $row) {
            $data = json_decode($row->payload, true)['data'] ?? [];
            if (!in_array($data['commandName'] ?? null, $classes, true)) {
                $this->error('Unexpected job class; no rows deleted.');
                return 1;
            }
        }
        $this->info('Deduplication queue rows: ' . $rows->count());
        $this->info('Reserved rows: ' . $rows->whereNotNull('reserved_at')->count());
        if (!$apply || $rows->isEmpty()) return 0;
        $path = storage_path('app/private/dedup-queue-backup-' . now()->format('Ymd-His') . '-' . \Illuminate\Support\Str::uuid() . '.json');
        \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($path));
        $json = json_encode($rows->all(), JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json, LOCK_EX) !== strlen($json)) {
            throw new \RuntimeException('Queue backup failed; nothing deleted.');
        }
        $deleted = 0;
        foreach ($rows->pluck('id')->chunk(500) as $ids) {
            $deleted += $db->table($table)->whereIn('queue', $queues)->whereIn('id', $ids->all())->delete();
        }
        $this->info('Deleted queue rows: ' . $deleted . '. Backup: ' . basename($path));
        return 0;
    });
})->purpose('Offline reset of reconstructible deduplication jobs only');
