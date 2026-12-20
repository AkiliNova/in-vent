@extends('mail.layout')

@php
    $font = 'Inter,Segoe UI,Helvetica,Arial,sans-serif';
    $money = fn ($n) => 'KES '.number_format((float) $n);
    $sold = (int) $recap['tickets'];
    $quiet = $sold === 0;
    // Worth a word only when it cost real money and there is a next event to fix it for.
    $leak = ! $quiet && $recap['conversion'] !== null && $recap['conversion'] < 90 && $recap['lost_value'] > 0;
@endphp

@section('title', 'How '.($event?->title ?? 'your event').' went')

@section('preheader', $quiet
    ? 'No tickets sold this time — here is what usually makes the difference.'
    : $sold.' '.\Illuminate\Support\Str::plural('ticket', $sold).' sold, '.$money($recap['net']).' yours. Here are the numbers.')

@section('content')

<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:36px 44px 0;font-family:{{ $font }};">
    <table role="presentation" cellpadding="0" cellspacing="0"><tr>
      <td style="border:1px solid #19E6CE55;border-radius:999px;padding:6px 14px;font-size:12px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase;color:#19E6CE;">
        That's a wrap
      </td>
    </tr></table>

    <h1 class="tk-hero-title" style="margin:20px 0 0;font-size:34px;line-height:40px;font-weight:800;letter-spacing:-1px;color:#FFFFFF;">
      {{ $event?->title ?? 'Your event' }} is done.
    </h1>

    <p style="margin:12px 0 0;font-size:16px;line-height:25px;color:#AEB9CE;">
      @if($quiet)
        Hi{{ $organiser ? ' '.\Illuminate\Support\Str::of($organiser)->before(' ') : '' }} — this one didn't sell any tickets.
        That happens, and it's usually fixable. We'd genuinely like to know what got in the way.
      @else
        Nice work{{ $organiser ? ', '.\Illuminate\Support\Str::of($organiser)->before(' ') : '' }}. Here's how it went,
        and what's waiting in your wallet.
      @endif
    </p>
  </td></tr>
</table>

@unless($quiet)
{{-- The headline number: what they keep --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:24px 44px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#0E1729" style="background-color:#0E1729;border:1px solid #1C2740;border-radius:16px;">
      <tr><td align="center" style="padding:22px 20px 18px;font-family:{{ $font }};">
        <div style="font-size:12px;font-weight:700;letter-spacing:1.1px;text-transform:uppercase;color:#5C6A85;">Yours from this event</div>
        <div style="font-size:38px;line-height:44px;font-weight:800;color:#19E6CE;padding-top:6px;">{{ $money($recap['net']) }}</div>
        <div style="font-size:13px;color:#8A97B0;padding-top:6px;">
          {{ $money($recap['gross']) }} collected &minus; {{ $money($recap['fees']) }} platform fee
        </div>
      </td></tr>
    </table>
  </td></tr>
</table>

{{-- The rest, two to a row --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:12px 44px 0;font-family:{{ $font }};">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      @php
          $stats = array_filter([
              ['Tickets sold', number_format($sold)],
              ['Orders', number_format($recap['orders']).' · '.$money($recap['avg_order']).' average'],
              $recap['check_in_rate'] !== null ? ['Turned up', number_format($recap['checked_in']).' of '.number_format($sold).' ('.$recap['check_in_rate'].'%)'] : null,
              $recap['sell_through'] !== null ? ['Capacity sold', $recap['sell_through'].'%'] : null,
              $recap['best_tier'] ? ['Best seller', $recap['best_tier']] : null,
              $recap['conversion'] !== null ? ['Checkout success', $recap['conversion'].'%'] : null,
          ]);
      @endphp
      @foreach($stats as [$label, $value])
        <tr><td style="padding:9px 0;border-bottom:1px solid #141E33;font-size:14px;">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
            <td style="color:#8A97B0;">{{ $label }}</td>
            <td align="right" style="color:#FFFFFF;font-weight:600;">{{ $value }}</td>
          </tr></table>
        </td></tr>
      @endforeach
    </table>
  </td></tr>
</table>

@if($leak)
{{-- Said plainly, with the money attached, because it is the one thing they can act on. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:20px 44px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#1A1206" style="background-color:#1A1206;border:1px solid #F8D21F33;border-radius:14px;">
      <tr><td style="padding:16px 18px;font-family:{{ $font }};font-size:14px;line-height:22px;color:#E4CC8A;">
        <strong style="color:#F8D21F;">Worth knowing:</strong>
        {{ $money($recap['lost_value']) }} of tickets were started and never paid for — usually an M-Pesa prompt
        that timed out. Tikooh now sends those buyers the prompt again and follows up by text and email,
        so your next event should keep more of them.
      </td></tr>
    </table>
  </td></tr>
</table>
@endif
@endunless

{{-- The ask. One tap, no form, no login. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:30px 44px 0;font-family:{{ $font }};">
    <div style="border-top:1px solid #1C2740;padding-top:26px;">
      <h2 style="margin:0;font-size:20px;line-height:26px;font-weight:700;color:#FFFFFF;">
        How did Tikooh do?
      </h2>
      <p style="margin:8px 0 0;font-size:15px;line-height:23px;color:#AEB9CE;">
        One tap. It goes straight to the people who build it, and it's the main thing we use to decide what to fix next.
      </p>

      <table role="presentation" cellpadding="0" cellspacing="0" style="padding-top:18px;"><tr>
        @foreach($scoreUrls as $score => $url)
          <td style="padding-right:8px;">
            <table role="presentation" cellpadding="0" cellspacing="0"><tr>
              <td bgcolor="#0E1729" style="background-color:#0E1729;border:1px solid #1C2740;border-radius:12px;">
                <a href="{{ $url }}" style="display:inline-block;width:46px;padding:12px 0;text-align:center;font-family:{{ $font }};font-size:17px;font-weight:700;color:#FFFFFF;text-decoration:none;">{{ $score }}</a>
              </td>
            </tr></table>
          </td>
        @endforeach
      </tr></table>
      <table role="presentation" cellpadding="0" cellspacing="0" style="padding-top:8px;"><tr>
        <td style="font-family:{{ $font }};font-size:12px;color:#5C6A85;width:140px;">1 &mdash; it got in the way</td>
        <td align="right" style="font-family:{{ $font }};font-size:12px;color:#5C6A85;">5 &mdash; it was great&nbsp;&nbsp;</td>
      </tr></table>
    </div>
  </td></tr>
</table>

{{-- What to do next --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:28px 44px 0;">
    <table role="presentation" cellpadding="0" cellspacing="0"><tr>
      <td bgcolor="#19E6CE" style="background-color:#19E6CE;background-image:linear-gradient(135deg,#19E6CE 0%,#19A1E6 100%);border-radius:14px;">
        <a href="{{ $newEventUrl }}" class="tk-btn" style="display:inline-block;padding:14px 30px;font-family:{{ $font }};font-size:15px;font-weight:800;color:#05070F;text-decoration:none;">
          {{ $quiet ? 'Set up another event' : 'Plan the next one' }} &rarr;
        </a>
      </td>
    </tr></table>
  </td></tr>
</table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:22px 44px 36px;font-family:{{ $font }};font-size:13px;line-height:22px;color:#5C6A85;">
    @unless($quiet)
      <strong style="color:#8A97B0;">Your {{ number_format($sold) }} {{ \Illuminate\Support\Str::plural('buyer', $sold) }} are saved</strong> —
      <a href="{{ $guestsUrl }}" style="color:#19E6CE;text-decoration:none;">text or email them about your next event</a>
      instead of starting from nothing.<br>
      <strong style="color:#8A97B0;">Money</strong> — withdraw any time from
      <a href="{{ $dashboardUrl }}" style="color:#19E6CE;text-decoration:none;">your dashboard</a>;
      we send it within {{ (int) config('tikooh.payout_hours') }} hours.
    @else
      Stuck on something? Reply to this email and tell us what happened — we read every one.
    @endunless
  </td></tr>
</table>

@endsection

@section('footer_note')
  Sent once after {{ $event?->title ?? 'your event' }} ended, to {{ $feedback->tenant?->organization_name }}.
@endsection
