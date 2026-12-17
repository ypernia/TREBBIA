<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleCalendarConnection extends Model
{
    protected $fillable = ['business_id', 'professional_id', 'user_id', 'calendar_id', 'refresh_token',
        'access_token', 'expires_at', 'reminder_minutes', 'status'];

    protected $hidden = ['refresh_token', 'access_token'];

    protected function casts(): array
    {
        return ['refresh_token' => 'encrypted', 'access_token' => 'encrypted', 'expires_at' => 'immutable_datetime'];
    }
}
