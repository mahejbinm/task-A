<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Upload extends Model
{
    protected $fillable = [
        'uuid', 'original_name', 'checksum',
        'total_chunks', 'received_chunks', 'completed'
    ];

    protected $casts = [
        'received_chunks' => 'array',
        'completed' => 'boolean',
    ];

    public function images()
    {
        return $this->hasMany(Image::class);
    }
}
