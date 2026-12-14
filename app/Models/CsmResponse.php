<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CsmResponse extends Model
{
    protected $table = 'csm_responses';

    protected $fillable = [
        'control_no', 'office', 'service', 'transaction_number',
        'client_type', 'response_date', 'sex', 'age', 'name', 'address',
        'cc1', 'cc2', 'cc3',
        'sqd0', 'sqd1', 'sqd2', 'sqd3', 'sqd4', 'sqd5', 'sqd6', 'sqd7', 'sqd8',
        'suggestions', 'email',
    ];

    protected $casts = [
        'response_date' => 'date:Y-m-d',
        'age' => 'integer',
        'cc1' => 'integer', 'cc2' => 'integer', 'cc3' => 'integer',
        'sqd0' => 'integer', 'sqd1' => 'integer', 'sqd2' => 'integer',
        'sqd3' => 'integer', 'sqd4' => 'integer', 'sqd5' => 'integer',
        'sqd6' => 'integer', 'sqd7' => 'integer', 'sqd8' => 'integer',
    ];
}
