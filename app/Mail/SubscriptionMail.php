<?php

namespace App\Mail;

use App\Models\AccountSubscription;
use App\Models\SubscriptionNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** To a landlord: their Rentflow subscription is ending, has ended, or was renewed. */
class SubscriptionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public SubscriptionNotice $notice,
        public ?AccountSubscription $subscription,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.subscription', with: [
            'heading' => $this->subjectLine(),
            'what' => $this->what(),
            'endsOn' => $this->notice->ends_on->format('j F Y'),
            'fullAccessUntil' => $this->subscription?->ends_on->addDays($this->subscription->grace_days)->format('j F Y'),
            'hasGrace' => ($this->subscription?->grace_days ?? 0) > 0,
            'link' => rtrim((string) config('app.admin_url'), '/').'/admin/settings/subscription',
        ]);
    }

    private function subjectLine(): string
    {
        $what = $this->what();
        $on = $this->notice->ends_on->format('j F Y');

        return match ($this->notice->type) {
            'renewed' => "Your Rentflow subscription is renewed until {$on}",
            'ends_today' => "Your {$what} ends today",
            'grace' => "Your {$what} has ended",
            'view_only' => "Your {$what} has ended: your account is now view only",
            default => "Your {$what} ends on {$on}",
        };
    }

    private function what(): string
    {
        return $this->subscription?->is_trial ? 'Rentflow free trial' : 'Rentflow subscription';
    }
}
