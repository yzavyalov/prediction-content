<?php
namespace App\Jobs;

class PollSourceAnalysis extends ProcessSourceAnalysis implements \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing
{
    public function uniqueId(): string
    {
        return (string) $this->sourceAnalysisId;
    }

    public function __construct(int $sourceAnalysisId)
    {
        parent::__construct($sourceAnalysisId);
        $this->onQueue('source-analysis-polling');
    }
}
