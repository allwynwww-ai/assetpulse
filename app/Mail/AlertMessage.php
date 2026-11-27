<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A single immediate alert (e.g. "approval needed", "request approved"). */
class AlertMessage extends Mailable
{
    use Queueable;

    public function __construct(public string $heading, public array $lines, public ?string $actionUrl = null, public ?string $actionLabel = null, public ?string $companyName = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[AssetPulse] '.$this->heading);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.alert-message');
    }
}
