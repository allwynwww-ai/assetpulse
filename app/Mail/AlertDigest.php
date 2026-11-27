<?php

namespace App\Mail;

use App\Models\Company;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** Daily alert digest: one email per user per company, grouped by category. */
class AlertDigest extends Mailable
{
    use Queueable;

    public function __construct(public Company $company, public User $user, public Collection $items) {}

    public function envelope(): Envelope
    {
        $n = $this->items->count();

        return new Envelope(subject: "[AssetPulse] {$n} ".str('alert')->plural($n).' for '.$this->company->name.' – '.now()->format('d M Y'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.alert-digest', with: [
            'groups' => $this->items->groupBy('category'),
            'labels' => \App\Models\User::ALERT_CATEGORIES,
        ]);
    }
}
