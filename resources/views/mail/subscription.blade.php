@use('App\Support\Money')
<x-mail::message>
# {{ $heading }}

Hello {{ $notice->account->name }},

@if ($notice->type === 'renewed')
Thank you. Your Rentflow subscription has been renewed.

<x-mail::table>
| | |
|:--|--:|
@if ($notice->change)
| Period | {{ $notice->change->starts_on->format('j M Y') }} – {{ $notice->change->ends_on->format('j M Y') }} |
| Amount | {{ Money::format($notice->change->price, $notice->account->currency) }} |
@if ($notice->change->reference)
| Reference | {{ $notice->change->reference }} |
@endif
@else
| Ends on | {{ $endsOn }} |
@endif
</x-mail::table>
@else
@if ($notice->type === 'view_only')
Your {{ $what }} ended on **{{ $endsOn }}**, so your account is now **view only**. You can still log in and see everything, but you can't add or change anything, and monthly bills aren't sent to your tenants. Nothing has been deleted, and your tenants can still use their portal.

Contact us to renew and get full access back.
@elseif ($notice->type === 'grace')
Your {{ $what }} ended on **{{ $endsOn }}**. You have full access until **{{ $fullAccessUntil }}**. After that your account becomes view only and monthly bills stop.

Contact us to renew.
@else
Your {{ $what }} ends on **{{ $endsOn }}**. @if ($hasGrace)You'll keep full access until **{{ $fullAccessUntil }}**. @endif After that your account becomes view only and monthly bills stop.

Contact us to renew.
@endif

@if ($subscription?->price !== null)
Renewal price: **{{ Money::format($subscription->price, $notice->account->currency) }}** for {{ $subscription->period_months }} {{ \Illuminate\Support\Str::plural('month', $subscription->period_months) }}
@endif
@endif

<x-mail::button :url="$link">
View my subscription
</x-mail::button>

Thanks,<br>
Rentflow
</x-mail::message>
