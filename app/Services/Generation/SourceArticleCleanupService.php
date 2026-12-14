<?php

namespace App\Services\Generation;

use App\Models\GenerationRun;

class SourceArticleCleanupService
{
    public function cleanup(GenerationRun $generationRun): int
    {
        // Retain articles and batch membership for checkpoint recovery.
        return 0;
    }
}
