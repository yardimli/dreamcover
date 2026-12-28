<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartoonEpisode extends Model
{
    protected $fillable = ['project_id', 'title', 'board'];
    protected $casts = ['board' => 'array', 'revision' => 'integer'];

    public function project()
    {
        return $this->belongsTo(LocalStudioProject::class, 'project_id');
    }

    public function scopeOwned($query, $user)
    {
        return $query->whereHas('project', fn ($p) => $p->where('user_id', $user)->whereNull('third_party'));
    }
}
