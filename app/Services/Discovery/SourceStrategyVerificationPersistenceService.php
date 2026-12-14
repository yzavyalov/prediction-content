<?php

namespace App\Services\Discovery;

use App\Models\SourceDiscoveryStrategy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SourceStrategyVerificationPersistenceService
{
    public function persist(
        SourceDiscoveryStrategy $strategy,
        array $verification
    ): SourceDiscoveryStrategy {
        $result = $verification['result'] ?? null;

        if (!in_array(
            $result,
            [
                SourceStrategyVerificationService::RESULT_VERIFIED,
                SourceStrategyVerificationService::RESULT_PARTIAL,
                SourceStrategyVerificationService::RESULT_INCONCLUSIVE,
                SourceStrategyVerificationService::RESULT_FAILED,
            ],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid strategy verification result.'
            );
        }

        return DB::transaction(function () use (
            $strategy,
            $verification
        ): SourceDiscoveryStrategy {
            $current = SourceDiscoveryStrategy::query()
                ->lockForUpdate()
                ->findOrFail($strategy->id);

            if (
                $current->status
                === SourceDiscoveryStrategy::STATUS_DISABLED
            ) {
                return $current;
            }

            $current->verification_results = $verification;
            $current->last_checked_at = now();
            if (($verification['result'] ?? null) === SourceStrategyVerificationService::RESULT_FAILED
                && in_array((int) ($verification['entry_point']['http_status'] ?? 0), [404, 410], true)) {
                $current->status = SourceDiscoveryStrategy::STATUS_FAILED;
                $current->last_error = 'Entry point not found.';
            }

            if ($current->isDirty()) {
                $current->save();
            }

            return $current;
        });
    }
}
