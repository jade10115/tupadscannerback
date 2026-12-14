<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LandingContent extends Model
{
    protected $table = 'landing_contents';

    protected $fillable = [
        'type',
        'title',
        'subtitle',
        'body',
        'image_url',
        'link_url',
        'meta',
        'sort_order',
        'is_published',
        'published_at',
        'created_by',
    ];

    protected $casts = [
        'meta'         => 'array',
        'is_published' => 'boolean',
        'sort_order'   => 'integer',
        'published_at' => 'date:Y-m-d',
    ];
}
