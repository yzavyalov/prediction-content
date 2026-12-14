<?php

namespace App\Services\Discovery;

use App\Models\DiscoveryRun;
use App\Models\SourceDiscoveryStrategy;
use InvalidArgumentException;

class SourceStrategyVerificationRunner
{
    public function __construct(
        private readonly SourceStrategyVerificationService $verification,
        private readonly SourceStrategyVerificationPersistenceService $persistence
    ) {
    }

    public function verify(
        DiscoveryRun $run,
        SourceDiscoveryStrategy $strategy
    ): array {
        if ((int) $strategy->source_id !== (int) $run->source_id) {
            throw new InvalidArgumentException(
                'Strategy does not belong to the discovery source.'
            );
        }

        $strategy->refresh();

        if (
            $strategy->status
            === SourceDiscoveryStrategy::STATUS_DISABLED
        ) {
            return [
                'strategy_id' => $strategy->id,
                'discovery_run_id' => $run->id,
                'skipped' => true,
                'reason' => 'strategy_disabled',
                'verification' => null,
            ];
        }

        $result = $this->verification->verify(
            $run->source,
            $strategy,
            $run->window_from,
            $run->window_to
        );

        $result['discovery_run_id'] = $run->id;

        $saved = $this->persistence->persist(
            $strategy,
            $result
        );

        if ($saved->status === SourceDiscoveryStrategy::STATUS_DISABLED) {
            return [
                'strategy_id' => $saved->id,
                'discovery_run_id' => $run->id,
                'skipped' => true,
                'reason' => 'strategy_disabled',
                'verification' => null,
            ];
        }

        return [
            'strategy_id' => $saved->id,
            'discovery_run_id' => $run->id,
            'skipped' => false,
            'strategy_status' => $saved->status,
            'verification' => $result,
        ];
    }
}
