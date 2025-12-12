<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    protected $fillable = [
        'message_id',
        'chat_id',
        'text',
        'status',
        'inline_message_id'
    ];
}
