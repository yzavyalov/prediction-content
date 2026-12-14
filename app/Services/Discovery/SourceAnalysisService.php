<?php

namespace App\Services\Discovery;

use App\Models\DiscoverySourceAnalysis;
use App\Models\DiscoveryRun;
use App\Models\GenerationRun;
use App\Models\SourceDiscoveryStrategy;
use App\Models\GeminiBackgroundRequest;
use App\Services\AI\GeminiBackgroundCoordinator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

class SourceAnalysisService
{
    private const STAGE_SINGLE = 'source_discovery';

    private const STAGE_URL_CONTEXT = 'url_context';

    private const STAGE_RESEARCH = 'source_research';

    private const STAGE_ANALYSIS = 'source_analysis';

    private const STAGE_FOLLOWUP_RESEARCH = 'source_followup_research';

    private const STAGE_FOLLOWUP_ANALYSIS = 'source_followup_analysis';

    private const LOCK_SECONDS = 660;

    public function __construct(
        private GeminiBackgroundCoordinator $gemini,
        private SourceAnalysisPromptBuilder $prompt,
        private SourceStrategyValidationService $validator,
        private SourceStrategyPersistenceService $persistence,
        private SourceStrategyVerificationRunner $verification,
    ) {
    }

    public function findRequest(
        int $id
    ): ?GeminiBackgroundRequest {
        return $this->requestFor($id, self::STAGE_SINGLE)
            ?? $this->requestFor($id, self::STAGE_FOLLOWUP_ANALYSIS)
            ?? $this->requestFor($id, self::STAGE_FOLLOWUP_RESEARCH)
            ?? $this->requestFor(
            $id,
            self::STAGE_ANALYSIS
        ) ?? $this->requestFor(
            $id,
            self::STAGE_RESEARCH
        ) ?? $this->requestFor(
            $id,
            self::STAGE_URL_CONTEXT
        );
    }

    private function requestFor(
        int $id,
        string $stage
    ): ?GeminiBackgroundRequest {
        return GeminiBackgroundRequest::query()
            ->where('request_type', 'discovery')
            ->where('owner_id', $id)
            ->where('stage', $stage)
            ->first();
    }

    public function process(int $id): void
    {
        $lock = Cache::lock(
            'source-analysis:' . $id,
            self::LOCK_SECONDS
        );

        if (!$lock->get()) {
            return;
        }

        try {
            $this->processLocked($id);
        } finally {
            $lock->release();
        }
    }

    private function processLocked(int $id): void
    {
        $analysis = DiscoverySourceAnalysis::findOrFail($id);

        if (!in_array(
            $analysis->status,
            ['pending', 'running'],
            true
        )) {
            return;
        }

        if (($analysis->result['verification_pending'] ?? false) === true) {
            $this->verifyNextStrategy($analysis);

            return;
        }

        $request = $this->findRequest($id);

        if ($request === null) {
            if (!$this->canSubmit($id)) {
                $this->finish(
                    $analysis,
                    'cancelled'
                );

                return;
            }

            $request = $this->registerResearch(
                $analysis
            );
        }

        $analysis->update([
            'status' => 'running',
            'started_at' => $analysis->started_at ?? now(),
        ]);

        $request = $this->advanceRequest(
            $analysis,
            $request
        );

        $this->syncUsage($analysis);

        if (!$request->isTerminal()) {
            return;
        }

        if ($request->status === 'cancelled') {
            $this->finish(
                $analysis,
                'cancelled',
                $analysis->result,
                $request->error_message
            );

            return;
        }

        // Legacy requests can finish, but never start another Gemini stage.
        $this->handleAnalysis($analysis, $request);
    }

    private function registerResearch(DiscoverySourceAnalysis $analysis): GeminiBackgroundRequest
    {
        return $this->gemini->register(
            'discovery', $analysis->id, self::STAGE_SINGLE,
            config('services.gemini.models.discovery'),
            $this->prompt->build($analysis),
            googleSearch: true, urlContext: false,
            context: ['analysis_id' => $analysis->id],
        );
    }

    private function advanceRequest(
        DiscoverySourceAnalysis $analysis,
        GeminiBackgroundRequest $request
    ): GeminiBackgroundRequest {
        if (in_array(
            $request->status,
            ['pending', 'reserved'],
            true
        )) {
            if (!$this->canSubmit($analysis->id)) {
                $this->gemini->cancelPending(
                    $request->id
                );

                return $request->refresh();
            }

            return $this->gemini->submit(
                $request->id,
                fn (): bool => $this->canSubmit(
                    $analysis->id,
                    true
                )
            );
        }

        if (in_array(
            $request->status,
            ['submitting', 'uncertain'],
            true
        )) {
            return $this->gemini->recover(
                $request->id
            );
        }

        if ($request->status === 'running') {
            return $this->gemini->poll(
                $request->id
            );
        }

        return $request;
    }

    private function handleAnalysis(DiscoverySourceAnalysis $analysis, GeminiBackgroundRequest $request): void
    {
        if (!$this->canSubmit($analysis->id)) {
            $this->finish($analysis, 'cancelled', $analysis->result);
            return;
        }
        if ($request->status !== 'completed') {
            $this->finish($analysis, 'failed', null, $request->error_message ?: 'Source research failed.');
            return;
        }
        try {
            $text = $this->extractText($this->gemini->getResult($request->id));
            $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
            $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !array_is_list($data) || !str_starts_with(ltrim($text), '[')) {
                throw new InvalidArgumentException('Expected a JSON array.');
            }
            $result = $this->validator->validate($analysis->discoveryRun->source, ['strategies' => $data]);
        } catch (JsonException|InvalidArgumentException $e) {
            $this->finish($analysis, 'failed', null, 'Invalid Gemini strategy response: ' . $e->getMessage());
            return;
        }
        $result['analysis_request_id'] = $request->id;
        $result['returned_count'] = count($data);
        $result['returned_strategies'] = $data;
        if ($result['strategies'] === []) {
            $this->finish($analysis, 'failed', $result, 'No valid strategies returned.');
            return;
        }
        DB::transaction(function () use ($analysis, $result): void {
            $row = DiscoverySourceAnalysis::query()->lockForUpdate()->findOrFail($analysis->id);
            if (!in_array($row->status, ['pending', 'running'], true)) return;
            $result['strategy_ids'] = $this->persistence->persist($row->discoveryRun->source, $result['strategies']);
            $result['strategy_verifications'] = [];
            $result['verification_pending'] = true;
            $row->update(['result' => $result]);
        }, 3);
    }

    private function verifyNextStrategy(
        DiscoverySourceAnalysis $analysis
    ): void {
        $result = $analysis->result;
        $result['strategy_verifications'] ??= [];

        if (!$this->canSubmit($analysis->id)) {
            $result['verification_pending'] = false;
            $this->finish($analysis, 'cancelled', $result);

            return;
        }

        $deadline = microtime(true) + 20;
        foreach ($result['strategy_ids'] ?? [] as $id) {
            if (array_key_exists($id, $result['strategy_verifications'])) {
                continue;
            }

            $strategy = SourceDiscoveryStrategy::query()
                ->where('source_id', $analysis->discoveryRun->source_id)
                ->find($id);

            if ($strategy === null) {
                $checked = [
                    'strategy_id' => $id,
                    'skipped' => true,
                    'reason' => 'strategy_missing',
                    'verification' => null,
                ];
            } elseif (($strategy->verification_results['discovery_run_id'] ?? null)
                === $analysis->discovery_run_id
                && $strategy->status !== SourceDiscoveryStrategy::STATUS_DISABLED) {
                $checked = [
                    'strategy_id' => $id,
                    'skipped' => false,
                    'verification' => $strategy->verification_results,
                ];
            } else {
                $checked = $this->verification->verify(
                    $analysis->discoveryRun,
                    $strategy
                );
            }

            $result['strategy_verifications'][$id] = $checked;
            $analysis->update(['result' => $result]);

            // Bound each batch; recovery resumes from persisted results.
            if (microtime(true) >= $deadline || !$this->canSubmit($analysis->id)) return;
        }

        $result['verification_pending'] = false;
        $usable = false;
        foreach ($result['strategy_verifications'] as $checked) {
            if (!($checked['skipped'] ?? false) && in_array($checked['verification']['result'] ?? null, ['partial', 'verified'], true)) {
                $usable = true;
                break;
            }
        }
        $this->finish($analysis, $usable ? 'completed' : 'failed', $result, $usable ? null : 'No usable strategies verified.');
    }

    private function extractText(
        ?array $response
    ): string {
        if ($response === null) {
            return '';
        }

        $steps = $response['steps'] ?? [];

        foreach (array_reverse($steps) as $step) {
            if (
                ($step['type'] ?? null)
                !== 'model_output'
            ) {
                continue;
            }

            $parts = [];

            foreach ($step['content'] ?? [] as $part) {
                if (
                    ($part['type'] ?? null) === 'text'
                    && is_string($part['text'] ?? null)
                ) {
                    $parts[] = $part['text'];
                }
            }

            $text = trim(implode("\n", $parts));

            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    private function finish(
        DiscoverySourceAnalysis $analysis,
        string $status,
        ?array $result = null,
        ?string $error = null
    ): void {
        DB::transaction(function () use (
            $analysis,
            $status,
            $result,
            $error
        ): void {
            $row = DiscoverySourceAnalysis::query()
                ->lockForUpdate()
                ->findOrFail($analysis->id);

            if (!in_array(
                $row->status,
                ['pending', 'running'],
                true
            )) {
                return;
            }

            $run = DiscoveryRun::query()
                ->lockForUpdate()
                ->findOrFail(
                    $row->discovery_run_id
                );

            $stored = $result;

            if ($status === 'completed' && !array_key_exists('strategy_ids', $stored ?? [])) {
                $stored['strategy_ids'] =
                    $this->persistence->persist(
                        $run->source,
                        $result['strategies'] ?? []
                    );
            }

            $row->update([
                'status' => $status,
                'result' => $stored,
                'error_message' => $error,
                'finished_at' => now(),
            ]);

            $this->syncUsage($row);
        }, 3);
    }

    private function syncUsage(
        DiscoverySourceAnalysis $analysis
    ): void {
        $usage = GeminiBackgroundRequest::query()
            ->where('request_type', 'discovery')
            ->where('owner_id', $analysis->id)
            ->selectRaw(
                'COALESCE(SUM(input_tokens), 0) AS input_sum, '
                . 'COALESCE(SUM(output_tokens), 0) AS output_sum, '
                . 'COALESCE(SUM(total_tokens), 0) AS total_sum'
            )
            ->first();

        DiscoveryRun::query()
            ->whereKey($analysis->discovery_run_id)
            ->update([
                'input_tokens' => (int) $usage->input_sum,
                'output_tokens' => (int) $usage->output_sum,
                'total_tokens' => (int) $usage->total_sum,
            ]);
    }

    private function canSubmit(
        int $id,
        bool $lock = false
    ): bool {
        if (!config('discovery.adaptive_enabled')) {
            return false;
        }

        $analysis = DiscoverySourceAnalysis::find($id);

        if (
            !$analysis
            || !in_array(
                $analysis->status,
                ['pending', 'running'],
                true
            )
        ) {
            return false;
        }

        $run = DiscoveryRun::find(
            $analysis->discovery_run_id
        );

        if (
            !$run
            || !in_array(
                $run->status,
                ['pending', 'running'],
                true
            )
        ) {
            return false;
        }

        $query = GenerationRun::query();

        if ($lock) {
            $query->lockForUpdate();
        }

        $generation = $query->find(
            $run->generation_run_id
        );

        return $generation
            && in_array(
                $generation->status,
                ['pending', 'running'],
                true
            );
    }
}
