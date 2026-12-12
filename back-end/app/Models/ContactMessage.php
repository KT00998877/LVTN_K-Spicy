<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactMessage extends Model
{
    protected $fillable = ['name', 'email', 'phone', 'address', 'topic', 'message', 'images'];

    protected $casts = [
        'images' => 'array',
        'replied_at' => 'datetime',
        'reply_emailed_at' => 'datetime',
    ];

    public function trackingKey(): string
    {
        return hash_hmac('sha256', 'contact-reply:'.$this->id, app('encrypter')->getKey());
    }

    public function trackingPath(): string
    {
        return '/lien-he/phan-hoi/'.$this->id.'#k-'.$this->trackingKey();
    }
}
