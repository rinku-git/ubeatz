<?php

namespace App\Enums;

enum ImportRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'En cola',
            self::Running => 'En curso',
            self::Completed => 'Completada',
            self::Failed => 'Fallida',
            self::Cancelled => 'Cancelada',
        };
    }
}
