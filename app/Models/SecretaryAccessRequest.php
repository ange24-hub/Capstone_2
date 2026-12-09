<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class SecretaryAccessRequest extends Model
{
    protected $fillable = ['user_id', 'barangay_id', 'name', 'email', 'staff_id', 'password'];

    protected $hidden = ['password'];

    public static function storageReady(): bool
    {
        return Schema::hasTable('secretary_access_requests');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }
}
