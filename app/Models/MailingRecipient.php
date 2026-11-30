<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailingRecipient extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['mail_date' => 'date'];
    }
}
