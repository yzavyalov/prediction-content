<?php

namespace App\Services\AI;

use App\Exceptions\GeminiApiException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiService
{
    private string $apiKey;

    private string $baseUrl;

    public function __construct()
    {
        $this->apiKey = (string) config('services.gemini.api_key');

        $this->baseUrl = rtrim(
            (string) config(
                'services.gemini.base_url',
                'https://generativelanguage.googleapis.com/v1beta'
            ),
            '/'
        );

        if ($this->apiKey === '') {
            throw new RuntimeException(
                'Gemini API key is not configured.'
            );
        }
    }

    /**
     * Send a request to Gemini.
     *
     * The caller decides which model should be used.
     * GeminiService does not contain business logic.
     */
    public function generate(
        string $model,
        string $prompt,
        bool $googleSearch = false,
        bool $urlContext = false,
    ): array {
        $payload = [
            'model' => $model,
            'input' => $prompt,
        ];

        $tools = [];

        if ($googleSearch) {
            $tools[] = [
                'type' => 'google_search',
            ];
        }

        if ($urlContext) {
            $tools[] = [
                'type' => 'url_context',
            ];
        }

        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        $response = Http::withHeaders([
            'x-goog-api-key' => $this->apiKey,
            'Content-Type' => 'application/json',
        ])
            ->acceptJson()
            ->timeout(120)
            ->post(
                $this->endpoint(),
                $payload
            );

        $this->ensureSuccessful($response);

        return $response->json();
    }

    /**
     * Convenience method for a normal request
     * without Google Search.
     */
    public function generateText(
        string $model,
        string $prompt,
    ): array {
        return $this->generate(
            model: $model,
            prompt: $prompt,
            googleSearch: false,
        );
    }

    /**
     * Convenience method for requests that require
     * fresh information from Google Search.
     */
    public function generateWithSearch(
        string $model,
        string $prompt,
    ): array {
        return $this->generate(
            model: $model,
            prompt: $prompt,
            googleSearch: true,
        );
    }

    /**
     * Generate a response using URL Context.
     *
     * The prompt must contain the article URLs.
     */
    public function generateWithUrlContext(
        string $model,
        string $prompt,
    ): array {
        return $this->generate(
            model: $model,
            prompt: $prompt,
            urlContext: true,
        );
    }

    /**
     * Start a background interaction.
     *
     * Do not automatically retry submission because
     * Gemini may have already accepted the request.
     */
    public function startBackground(
        string $model,
        string $prompt,
        bool $googleSearch = false,
        bool $urlContext = false,
    ): array {
        $payload = [
            'model' => $model,
            'input' => $prompt,
            'background' => true,
            'store' => true,
        ];

        $tools = [];

        if ($googleSearch) {
            $tools[] = ['type' => 'google_search'];
        }

        if ($urlContext) {
            $tools[] = ['type' => 'url_context'];
        }

        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        $response = Http::withHeaders([
            'x-goog-api-key' => $this->apiKey,
            'Content-Type' => 'application/json',
            'Api-Revision' => '2026-05-20',
        ])
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(60)
            ->post($this->endpoint(), $payload);

        $this->ensureSuccessful($response);

        $data = $response->json();

        if (!is_array($data) || empty($data['id'])) {
            throw new RuntimeException(
                'Gemini did not return a background interaction ID.'
            );
        }

        return $data;
    }

    /**
     * Retrieve an existing background interaction.
     */
    public function getBackground(
        string $interactionId
    ): array {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $interactionId)) {
            throw new RuntimeException(
                'Invalid Gemini interaction ID.'
            );
        }

        $response = Http::withHeaders([
            'x-goog-api-key' => $this->apiKey,
            'Api-Revision' => '2026-05-20',
        ])
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(60)
            ->get($this->endpoint() . '/' . $interactionId);

        $this->ensureSuccessful($response);

        $data = $response->json();

        if (!is_array($data)) {
            throw new RuntimeException(
                'Gemini returned an invalid interaction response.'
            );
        }

        return $data;
    }

    private function endpoint(): string
    {
        return $this->baseUrl . '/interactions';
    }

    /**
     * Convert HTTP errors into typed API exceptions.
     */
    private function ensureSuccessful(
        Response $response
    ): void {
        if ($response->successful()) {
            return;
        }

        throw new GeminiApiException(
            httpStatus: $response->status(),
            retryAfter: $this->resolveRetryAfter($response),
        );
    }

    /**
     * Resolve Retry-After into a delay in seconds.
     *
     * Supports both delta-seconds and HTTP-date.
     */
    private function resolveRetryAfter(
        Response $response
    ): ?int {
        $value = trim(
            (string) $response->header('Retry-After')
        );

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);

        if ($timestamp === false) {
            return null;
        }

        return max(
            0,
            $timestamp - time()
        );
    }
}
