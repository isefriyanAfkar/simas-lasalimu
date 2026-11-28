<?php

namespace App\Domains\Attendance\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Like App\Domains\Academic\Models\LabelDiLogAktivitas, for attendance data
 * that can be deleted: every activity log entry about the row stores its
 * readable name (labelLog()) in properties.label, so the Activity Log can
 * still name it after the row is gone.
 *
 * @phpstan-require-extends Model
 */
trait LabelPresensiDiLog
{
    abstract public function labelLog(): string;

    public function beforeActivityLogged(Model $activity, string $eventName): void
    {
        $activity->setAttribute('properties', collect($activity->getAttribute('properties'))->put('label', $this->labelLog()));
    }
}
