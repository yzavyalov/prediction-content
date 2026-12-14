<?php

namespace App\Services\Resolution;

use App\Models\GeminiBackgroundRequest;
use App\Models\MarketResolutionRun;
use App\Services\AI\GeminiBackgroundCoordinator;
use RuntimeException;

class MarketResolutionService
{
    private const STAGE_GOOGLE_SEARCH = 'google_search';

    public function __construct(
        private readonly MarketResolutionPromptBuilder $promptBuilder,
        private readonly GeminiBackgroundCoordinator $coordinator,
    ) {
    }

    public function findBackgroundRequest(
        MarketResolutionRun $run
    ): ?GeminiBackgroundRequest {
        $requestKey = $this->coordinator->makeRequestKey(
            requestType: GeminiBackgroundRequest::TYPE_RESOLUTION,
            ownerId: $run->id,
            stage: self::STAGE_GOOGLE_SEARCH,
        );

        return GeminiBackgroundRequest::query()
            ->where('request_key', $requestKey)
            ->first();
    }

    public function registerBackgroundRequest(
        MarketResolutionRun $run
    ): GeminiBackgroundRequest {
        $run->refresh();

        $existing = $this->findBackgroundRequest($run);

        if ($existing !== null) {
            return $existing;
        }

        if (
            $run->status
            !== MarketResolutionRun::STATUS_PROCESSING
        ) {
            throw new RuntimeException(
                'Market resolution is not processing.'
            );
        }

        if ($this->requiresLegacyRecovery($run)) {
            throw new RuntimeException(
                'Legacy Gemini resolution requires recovery.'
            );
        }

        if ($run->gemini_stage !== 'preparing') {
            throw new RuntimeException(
                'Market resolution is not prepared for submission.'
            );
        }

        $model = (string) config(
            'services.gemini.models.resolution'
        );

        if (trim($model) === '') {
            throw new RuntimeException(
                'Gemini resolution model is not configured.'
            );
        }

        return $this->coordinator->register(
            requestType: GeminiBackgroundRequest::TYPE_RESOLUTION,
            ownerId: $run->id,
            stage: self::STAGE_GOOGLE_SEARCH,
            model: $model,
            prompt: $this->promptBuilder->build($run),
            googleSearch: true,
            urlContext: false,
            context: [
                'market_resolution_run_id' => $run->id,
                'request_id' => $run->request_id,
                'remote_market_id' => $run->remote_market_id,
                'question' => $run->question,
                'description' => $run->description,
                'outcomes' => $run->outcomes,
            ],
        );
    }

    public function advanceBackgroundRequest(
        MarketResolutionRun $run,
        GeminiBackgroundRequest $request,
    ): GeminiBackgroundRequest {
        $request->refresh();

        $this->ensureRequestOwnership($run, $request);

        return match ($request->status) {
            GeminiBackgroundRequest::STATUS_PENDING,
            GeminiBackgroundRequest::STATUS_RESERVED =>
            $this->coordinator->submit(
                $request->id,
                fn (): bool => $this->canSubmit(
                    $run->id,
                    true
                ),
            ),

            GeminiBackgroundRequest::STATUS_SUBMITTING,
            GeminiBackgroundRequest::STATUS_UNCERTAIN =>
            $this->coordinator->recover(
                $request->id
            ),

            GeminiBackgroundRequest::STATUS_RUNNING =>
            $this->coordinator->poll(
                $request->id
            ),

            default => $request,
        };
    }

    public function getCompletedResponse(
        MarketResolutionRun $run,
        GeminiBackgroundRequest $request,
    ): array {
        $this->ensureRequestOwnership($run, $request);

        $response = $this->coordinator->getResult(
            $request->id
        );

        if ($response === null) {
            throw new RuntimeException(
                'Completed Gemini resolution response is missing.'
            );
        }

        return $response;
    }

    public function requiresLegacyRecovery(
        MarketResolutionRun $run
    ): bool {
        if ($this->findBackgroundRequest($run) !== null) {
            return false;
        }

        if (filled($run->gemini_interaction_id)) {
            return true;
        }

        if (
            $run->status
            === MarketResolutionRun::STATUS_WAITING
        ) {
            return true;
        }

        return in_array(
            $run->gemini_stage,
            [
                'starting',
                'submission_uncertain',
                'google_search',
            ],
            true
        );
    }

    private function canSubmit(
        int $runId,
        bool $lockForUpdate = false,
    ): bool {
        $query = MarketResolutionRun::query()
            ->whereKey($runId);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $run = $query->first();

        if ($run === null) {
            return false;
        }

        if (
            $run->status
            !== MarketResolutionRun::STATUS_PROCESSING
        ) {
            return false;
        }

        if (filled($run->gemini_interaction_id)) {
            return false;
        }

        return true;
    }

    private function ensureRequestOwnership(
        MarketResolutionRun $run,
        GeminiBackgroundRequest $request,
    ): void {
        $expectedKey = $this->coordinator->makeRequestKey(
            requestType: GeminiBackgroundRequest::TYPE_RESOLUTION,
            ownerId: $run->id,
            stage: self::STAGE_GOOGLE_SEARCH,
        );

        if (
            $request->request_type
            !== GeminiBackgroundRequest::TYPE_RESOLUTION
            || (int) $request->owner_id !== (int) $run->id
            || $request->stage !== self::STAGE_GOOGLE_SEARCH
            || $request->request_key !== $expectedKey
        ) {
            throw new RuntimeException(
                'Gemini request does not belong to this resolution.'
            );
        }
    }

    public function isCompleted(array $response): bool
    {
        return ($response['status'] ?? null)
            === 'completed';
    }

    public function extractResult(array $response): array
    {
        if (!$this->isCompleted($response)) {
            throw new RuntimeException(
                'Gemini interaction is not completed.'
            );
        }

        $text = trim($this->extractText($response));

        // Compatibility with responses wrapped in Markdown.
        $text = preg_replace(
            '/\A```(?:json)?\s*(.*?)\s*```\z/is',
            '$1',
            $text
        ) ?? $text;

        $text = trim($text);

        if (!str_starts_with($text, '{')) {
            throw new RuntimeException(
                'Gemini resolution result must be a JSON object.'
            );
        }

        $result = json_decode(
            $text,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($result) || array_is_list($result)) {
            throw new RuntimeException(
                'Gemini resolution result is not a JSON object.'
            );
        }

        return $result;
    }

    private function extractText(array $response): string
    {
        /*
         * Current Gemini Interactions API format:
         *
         * steps[]
         *   type: model_output
         *   content[]
         *     type: text
         *     text: ...
         */

        $steps = $response['steps'] ?? [];

        if (is_array($steps)) {
            foreach (array_reverse($steps) as $step) {
                if (!is_array($step)) {
                    continue;
                }

                if (($step['type'] ?? null) !== 'model_output') {
                    continue;
                }

                $parts = [];

                foreach (($step['content'] ?? []) as $content) {
                    if (
                        is_array($content)
                        && ($content['type'] ?? null) === 'text'
                        && is_string($content['text'] ?? null)
                    ) {
                        $parts[] = $content['text'];
                    }
                }

                $text = trim(implode('', $parts));

                if ($text !== '') {
                    return $text;
                }
            }
        }

        /*
         * Legacy Interactions API format:
         *
         * outputs[]
         *   type: text
         *   text: ...
         */

        $parts = [];

        foreach (($response['outputs'] ?? []) as $output) {
            if (
                is_array($output)
                && ($output['type'] ?? null) === 'text'
                && is_string($output['text'] ?? null)
            ) {
                $parts[] = $output['text'];
            }
        }

        $text = trim(implode('', $parts));

        if ($text !== '') {
            return $text;
        }

        throw new RuntimeException(
            'Gemini response contains no text output.'
        );
    }

    public function extractUsage(array $response): array
    {
        $usage = $response['usage'] ?? [];

        return [
            'input_tokens' => max(
                0,
                (int) ($usage['total_input_tokens'] ?? 0)
            ),

            'output_tokens' => max(
                0,
                (int) ($usage['total_output_tokens'] ?? 0)
            ),
        ];
    }
}
