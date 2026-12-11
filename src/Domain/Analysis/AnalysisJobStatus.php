<?php

declare(strict_types=1);

namespace App\Domain\Analysis;

/**
 * États du cycle de vie d'une tâche d'analyse (colonne status de analysis_jobs).
 */
enum AnalysisJobStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
