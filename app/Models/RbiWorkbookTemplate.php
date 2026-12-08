<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RbiWorkbookTemplate extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'workbook', 'mapping'];
    protected $hidden = ['workbook'];
    protected $casts = ['mapping' => 'array'];
}
