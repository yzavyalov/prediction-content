<?php

namespace App\Services\Resolution;

use App\Models\MarketResolutionRun;
use App\Services\AI\GeminiService;
use RuntimeException;

class MarketResolutionService
{
    public function __construct(
        private readonly GeminiService $gemini,
        private readonly MarketResolutionPromptBuilder $promptBuilder,
    ) {
    }

    public function startBackground(
        MarketResolutionRun $run
    ): array {
        $model = (string) config(
            'services.gemini.models.resolution'
        );

        if (trim($model) === '') {
            throw new RuntimeException(
                'Gemini resolution model is not configured.'
            );
        }

        return $this->gemini->startBackground(
            model: $model,
            prompt: $this->promptBuilder->build($run),
            googleSearch: true,
            urlContext: false,
        );
    }

    public function getBackground(
        MarketResolutionRun $run
    ): array {
        $interactionId = trim(
            (string) $run->gemini_interaction_id
        );

        if ($interactionId === '') {
            throw new RuntimeException(
                'Gemini interaction ID is missing.'
            );
        }

        return $this->gemini->getBackground(
            $interactionId
        );
    }

    public function isWaiting(array $response): bool
    {
        return in_array(
            $response['status'] ?? null,
            ['queued', 'in_progress'],
            true
        );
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

    public function extractError(array $response): string
    {
        $status = $response['status'] ?? 'unknown';

        $error = $response['error'] ?? null;

        if (is_array($error)) {
            $error = json_encode(
                $error,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
            );
        }

        if (!is_string($error) || trim($error) === '') {
            return "Gemini interaction ended with status: {$status}.";
        }

        return "Gemini interaction status: {$status}. {$error}";
    }
}
