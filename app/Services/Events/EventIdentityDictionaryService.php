<?php

namespace App\Services\Events;

use Illuminate\Support\Facades\DB;

class EventIdentityDictionaryService
{
    public const TYPES = ['subject', 'action', 'object', 'context', 'location'];

    public function lists(): array
    {
        $lists = array_fill_keys(self::TYPES, []);
        foreach (DB::table('event_identity_dictionary')->orderBy('type')->orderBy('value')->get(['type', 'value']) as $row) {
            if (array_key_exists($row->type, $lists)) {
                $lists[$row->type][] = $row->value;
            }
        }
        return $lists;
    }

    public function record(array $identity): void
    {
        foreach (self::TYPES as $type) {
            $value = $identity[$type] ?? null;
            if ($value === null) {
                continue;
            }
            DB::table('event_identity_dictionary')->insertOrIgnore([
                'type' => $type, 'value' => $value, 'usage_count' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('event_identity_dictionary')->where('type', $type)->where('value', $value)
                ->increment('usage_count', 1, ['updated_at' => now()]);
        }
    }
}
