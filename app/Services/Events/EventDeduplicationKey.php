<?php

namespace App\Services\Events;

use InvalidArgumentException;

class EventDeduplicationKey
{
    public const FIELDS = ['subject', 'action', 'object', 'context', 'event_date', 'location'];
    public const KEY_FIELDS = ['subject', 'action', 'object', 'context'];

    public function normalize(array $data): array
    {
        $fields = self::FIELDS;
        if (count($data) !== count($fields)) {
            throw new InvalidArgumentException('Invalid identity fields.');
        }
        $identity = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $data)) {
                throw new InvalidArgumentException('Missing identity field: '.$field);
            }
            $value = $data[$field];
            if ($value !== null && (!is_string($value) || $value === '' || strlen($value) > 500)) {
                throw new InvalidArgumentException('Invalid identity value: '.$field);
            }
            $identity[$field] = $value;
        }
        $date = $identity['event_date'];
        if ($date !== null && (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
            throw new InvalidArgumentException('Invalid identity date.');
        }
        foreach (['subject', 'action', 'object', 'context', 'location'] as $field) {
            if ($identity[$field] !== null && !preg_match('/\A[a-z0-9]+(?:_[a-z0-9]+)*\z/', $identity[$field])) {
                throw new InvalidArgumentException('Invalid snake_case: '.$field);
            }
        }
        return $identity;
    }

    public function make(array $data): ?string
    {
        $identity = $this->normalize($data);
        if ($identity['subject'] === null || $identity['action'] === null) {
            return null;
        }
        return hash('sha256', implode('|', array_map(fn ($field) => $identity[$field] ?? '', self::KEY_FIELDS)));
    }
}
