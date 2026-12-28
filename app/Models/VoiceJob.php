<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoiceJob extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['claim', 'files', 'result'];

    protected $casts = ['payload' => 'array', 'files' => 'array'];

    public function scopeActive($query)
    {
        return $query->whereIn('status', ['queued', 'running']);
    }

    public static function videoBusy(int $user): bool
    {
        return config('voice.enabled') && self::active()->where('user_id', $user)->where('mode', '!=', 'speech')->exists();
    }
}
