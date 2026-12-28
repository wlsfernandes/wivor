<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per occurrence of a consenting visitor loading a published event's page. */
class EventPageView extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'visitor_id'];
}
