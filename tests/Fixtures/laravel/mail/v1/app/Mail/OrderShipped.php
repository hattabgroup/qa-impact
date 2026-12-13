<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

class OrderShipped extends Mailable
{
    public function content(): Content
    {
        return new Content(view: 'mail.shipped');
    }
}
