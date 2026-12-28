<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per photo a consenting visitor adds to their cart. */
class CartAddition extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'visitor_id'];
}
