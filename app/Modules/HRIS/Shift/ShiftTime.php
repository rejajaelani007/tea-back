<?php

namespace App\Modules\HRIS\Shift;

use Carbon\CarbonImmutable;

class ShiftTime
{
    public static function bounds(object $shift): array
    {
        $start = CarbonImmutable::parse($shift->work_date.' '.$shift->start_time,config('hris.timezone'));
        $end = CarbonImmutable::parse($shift->work_date.' '.$shift->end_time,config('hris.timezone'));
        return [$start,$end <= $start ? $end->addDay() : $end];
    }
}
