<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarEvent extends Model
{
    protected $fillable = [
        'title',
        'description',
        'category',
        'division',
        'location',
        'start_date',
        'end_date',
        'all_day',
        'start_time',
        'end_time',
        'created_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date'   => 'date:Y-m-d',
        'all_day'    => 'boolean',
    ];
}
