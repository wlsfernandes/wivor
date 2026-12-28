<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per face-search submission by a consenting visitor, with its outcome. */
class FaceSearchAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'visitor_id', 'outcome'];
}
