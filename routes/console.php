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

// Correct only independently verified publication dates; retain all relations.
Artisan::command('discovery:correct-publication {id} {expected} {published} {--apply}', function () {
    $id = (int) $this->argument('id');
    $expected = \Carbon\CarbonImmutable::parse($this->argument('expected'), 'UTC')->utc();
    $published = \Carbon\CarbonImmutable::parse($this->argument('published'), 'UTC')->utc();
    return DB::transaction(function () use ($id, $expected, $published) {
        $article = \App\Models\SourceArticle::query()->lockForUpdate()->findOrFail($id);
        if (!$article->published_at || !$article->published_at->equalTo($expected)) {
            $this->error('Stored date differs from expected date. Nothing changed.');
            return 1;
        }
        $this->line(json_encode(['id' => $id, 'url' => $article->url, 'old' => $expected->toIso8601String(), 'new' => $published->toIso8601String()], JSON_THROW_ON_ERROR));
        if (!$this->option('apply')) return 0;
        if (\App\Models\DiscoveryRun::query()->whereIn('status', ['pending', 'running'])->exists()) {
            $this->error('Finish or stop active discovery runs before applying.');
            return 1;
        }
        $article->update(['published_at' => $published]);
        Log::notice('Verified article publication corrected', ['id' => $id, 'old' => $expected->toIso8601String(), 'new' => $published->toIso8601String()]);
        return 0;
    });
})->purpose('Dry-run or apply one verified publication date correction');
