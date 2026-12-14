<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class GeminiBackgroundCheckpointService
{
    private const DIRECTORY = 'gemini-background-checkpoints';

    private const VERSION = 1;

    public function saveInput(
        string $requestKey,
        string $model,
        string $prompt,
        bool $googleSearch = false,
        bool $urlContext = false,
        array $context = [],
    ): void {
        if (trim($model) === '') {
            throw new InvalidArgumentException(
                'Gemini model must not be empty.'
            );
        }

        if (trim($prompt) === '') {
            throw new InvalidArgumentException(
                'Gemini prompt must not be empty.'
            );
        }

        $this->save(
            $requestKey,
            'input',
            [
                'model' => $model,
                'prompt' => $prompt,
                'google_search' => $googleSearch,
                'url_context' => $urlContext,
                'context' => $context,
            ]
        );
    }

    public function loadInput(
        string $requestKey
    ): ?array {
        return $this->load($requestKey, 'input');
    }

    public function saveSubmission(
        string $requestKey,
        array $response,
    ): void {
        $interactionId = $response['id'] ?? null;

        if (
            !is_string($interactionId)
            || trim($interactionId) === ''
        ) {
            throw new InvalidArgumentException(
                'Gemini submission response has no interaction ID.'
            );
        }

        $this->save(
            $requestKey,
            'submission',
            $response
        );
    }

    public function loadSubmission(
        string $requestKey
    ): ?array {
        return $this->load(
            $requestKey,
            'submission'
        );
    }

    public function saveResponse(
        string $requestKey,
        array $response,
    ): void {
        if (($response['status'] ?? null) !== 'completed') {
            throw new InvalidArgumentException(
                'Only completed Gemini responses can be saved.'
            );
        }

        $submission = $this->loadSubmission($requestKey);

        if (
            $submission === null
            || ($response['id'] ?? null) !== ($submission['id'] ?? null)
        ) {
            throw new RuntimeException(
                'Gemini response does not match the saved submission.'
            );
        }

        $this->save(
            $requestKey,
            'response',
            $response
        );
    }

    public function loadResponse(
        string $requestKey
    ): ?array {
        return $this->load(
            $requestKey,
            'response'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Normalized extraction events
    |--------------------------------------------------------------------------
    */

    public function saveEvents(
        string $requestKey,
        array $events,
    ): void {
        $response = $this->loadResponse($requestKey);

        if (
            $response === null
            || ($response['status'] ?? null) !== 'completed'
        ) {
            throw new RuntimeException(
                'Normalized events require a completed Gemini response.'
            );
        }

        $interactionId = $response['id'] ?? null;

        if (
            !is_string($interactionId)
            || trim($interactionId) === ''
        ) {
            throw new RuntimeException(
                'Completed Gemini response has no interaction ID.'
            );
        }

        if (!array_is_list($events)) {
            throw new InvalidArgumentException(
                'Normalized events must be a sequential list.'
            );
        }

        foreach ($events as $event) {
            if (!is_array($event) || array_is_list($event)) {
                throw new InvalidArgumentException(
                    'Each normalized event must be an associative array.'
                );
            }
        }

        $this->save(
            $requestKey,
            'events',
            [
                'interaction_id' => $interactionId,
                'events_count' => count($events),
                'events' => $events,
            ]
        );
    }

    public function loadEvents(
        string $requestKey
    ): ?array {
        $data = $this->load(
            $requestKey,
            'events'
        );

        if ($data === null) {
            return null;
        }

        $response = $this->loadResponse($requestKey);

        if (
            $response === null
            || ($response['status'] ?? null) !== 'completed'
            || !is_string($data['interaction_id'] ?? null)
            || trim($data['interaction_id']) === ''
            || $data['interaction_id'] !== ($response['id'] ?? null)
        ) {
            throw new RuntimeException(
                'Normalized events do not match the completed Gemini response.'
            );
        }

        $events = $data['events'] ?? null;
        $eventsCount = $data['events_count'] ?? null;

        if (
            !is_array($events)
            || !array_is_list($events)
            || !is_int($eventsCount)
            || $eventsCount !== count($events)
        ) {
            throw new RuntimeException(
                'Invalid normalized events checkpoint structure.'
            );
        }

        foreach ($events as $event) {
            if (!is_array($event) || array_is_list($event)) {
                throw new RuntimeException(
                    'Invalid normalized event in checkpoint.'
                );
            }
        }

        return $events;
    }

    public function hasEvents(
        string $requestKey
    ): bool {
        return $this->loadEvents($requestKey) !== null;
    }

    /*
    |--------------------------------------------------------------------------
    | Checkpoint existence
    |--------------------------------------------------------------------------
    */

    public function hasInput(
        string $requestKey
    ): bool {
        return $this->loadInput($requestKey) !== null;
    }

    public function hasSubmission(
        string $requestKey
    ): bool {
        return $this->loadSubmission($requestKey) !== null;
    }

    public function hasResponse(
        string $requestKey
    ): bool {
        return $this->loadResponse($requestKey) !== null;
    }

    /*
    |--------------------------------------------------------------------------
    | Checkpoint storage
    |--------------------------------------------------------------------------
    */

    private function save(
        string $requestKey,
        string $type,
        array $data,
    ): void {
        $path = $this->makePath(
            $requestKey,
            $type
        );

        $disk = Storage::disk('local');

        $directory = dirname(
            $disk->path($path)
        );

        if (
            !is_dir($directory)
            && !@mkdir($directory, 0700, true)
            && !is_dir($directory)
        ) {
            throw new RuntimeException(
                'Failed to create Gemini checkpoint directory.'
            );
        }

        $lockPath = $disk->path(
            dirname($path) . '/.lock'
        );

        $lock = fopen($lockPath, 'c');

        if ($lock === false) {
            throw new RuntimeException(
                'Failed to open Gemini checkpoint lock.'
            );
        }

        $temporaryPath = null;

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException(
                    'Failed to acquire Gemini checkpoint lock.'
                );
            }

            $existing = $this->load(
                $requestKey,
                $type
            );

            if ($existing !== null) {
                if (
                    $this->encode($existing)
                    !== $this->encode($data)
                ) {
                    throw new RuntimeException(
                        'Gemini checkpoint already exists with different data.'
                    );
                }

                return;
            }

            $payload = [
                'version' => self::VERSION,
                'request_key' => $requestKey,
                'type' => $type,
                'saved_at' => now()->toIso8601String(),
                'checksum' => hash(
                    'sha256',
                    $this->encode($data)
                ),
                'data' => $data,
            ];

            $temporaryPath = $path
                . '.'
                . bin2hex(random_bytes(8))
                . '.tmp';

            if (!$disk->put(
                $temporaryPath,
                $this->encode($payload)
            )) {
                throw new RuntimeException(
                    'Failed to write Gemini checkpoint.'
                );
            }

            if (!$disk->move(
                $temporaryPath,
                $path
            )) {
                throw new RuntimeException(
                    'Failed to finalize Gemini checkpoint.'
                );
            }

            $temporaryPath = null;

        } finally {
            try {
                if (
                    $temporaryPath !== null
                    && $disk->exists($temporaryPath)
                ) {
                    $disk->delete($temporaryPath);
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function load(
        string $requestKey,
        string $type,
    ): ?array {
        $path = $this->makePath(
            $requestKey,
            $type
        );

        $disk = Storage::disk('local');

        if (!$disk->exists($path)) {
            return null;
        }

        $content = $disk->get($path);

        if (!is_string($content)) {
            throw new RuntimeException(
                'Failed to read Gemini checkpoint.'
            );
        }

        $payload = json_decode(
            $content,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            !is_array($payload)
            || ($payload['version'] ?? null) !== self::VERSION
            || ($payload['request_key'] ?? null) !== $requestKey
            || ($payload['type'] ?? null) !== $type
            || !isset($payload['data'])
            || !is_array($payload['data'])
            || !isset($payload['checksum'])
            || !is_string($payload['checksum'])
        ) {
            throw new RuntimeException(
                'Invalid Gemini checkpoint structure.'
            );
        }

        $checksum = hash(
            'sha256',
            $this->encode($payload['data'])
        );

        if (!hash_equals(
            $payload['checksum'],
            $checksum
        )) {
            throw new RuntimeException(
                'Gemini checkpoint checksum mismatch.'
            );
        }

        return $payload['data'];
    }

    private function makePath(
        string $requestKey,
        string $type,
    ): string {
        if (!preg_match(
            '/\A[a-f0-9]{64}\z/',
            $requestKey
        )) {
            throw new InvalidArgumentException(
                'Invalid Gemini background request key.'
            );
        }

        if (!in_array(
            $type,
            [
                'input',
                'submission',
                'response',
                'events',
            ],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid Gemini checkpoint type.'
            );
        }

        return self::DIRECTORY
            . '/'
            . substr($requestKey, 0, 2)
            . '/'
            . $requestKey
            . '/'
            . $type
            . '.json';
    }

    private function encode(array $data): string
    {
        return json_encode(
            $data,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR
        );
    }
}
