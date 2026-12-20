@extends('mail.layout')

@php
    $font = 'Inter,Segoe UI,Helvetica,Arial,sans-serif';
    $mono = 'SFMono-Regular,Menlo,Consolas,Courier New,monospace';
    $money = fn ($n) => 'KES '.number_format((float) $n);
    $count = $items->sum('quantity');
@endphp

@section('title', 'You were so close — '.$event->title)

@section('preheader', $heldUntil
    ? 'Your '.$count.' '.\Illuminate\Support\Str::plural('ticket', $count).' are held until '.$heldUntil->format('g:ia').' — finish in one tap.'
    : 'Your basket is saved — pick up where you left off before these sell out.')

@section('content')

{{-- Headline --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:36px 44px 0;font-family:{{ $font }};">
    <table role="presentation" cellpadding="0" cellspacing="0"><tr>
      <td style="border:1px solid #F8D21F55;border-radius:999px;padding:6px 14px;font-size:12px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase;color:#F8D21F;">
        {!! $heldUntil ? '&#9203;&nbsp; Still held for you' : '&#128188;&nbsp; Basket saved' !!}
      </td>
    </tr></table>

    <h1 class="tk-hero-title" style="margin:20px 0 0;font-size:36px;line-height:42px;font-weight:800;letter-spacing:-1px;color:#FFFFFF;">
      You were so close{{ $firstName !== 'there' ? ', '.$firstName : '' }}.
    </h1>

    <p style="margin:12px 0 0;font-size:16px;line-height:25px;color:#AEB9CE;">
      You picked your {{ \Illuminate\Support\Str::plural('ticket', $count) }} for
      <strong style="color:#FFFFFF;">{{ $event->title }}</strong> but the payment didn't go through.
      @if($heldUntil)
        We've kept them aside — nothing to fill in again, just finish paying.
      @else
        Your basket is saved, so picking it back up takes one tap.
      @endif
    </p>
  </td></tr>
</table>

@if($failure)
{{-- The bit most ticketing emails can't do: say what actually went wrong. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:22px 44px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#1A1206" style="background-color:#1A1206;border:1px solid #F8D21F33;border-radius:14px;">
      <tr><td style="padding:14px 18px;font-family:{{ $font }};font-size:14px;line-height:22px;color:#E4CC8A;">
        <strong style="color:#F8D21F;">What happened:</strong> {{ $failure }}
        @if($advice)<br>{{ $advice }}@endif
      </td></tr>
    </table>
  </td></tr>
</table>
@endif

{{-- What they were buying, exactly --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:22px 44px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#0E1729" style="background-color:#0E1729;border:1px solid #1C2740;border-radius:16px;">

      <tr><td style="padding:18px 20px 10px;font-family:{{ $font }};">
        <div style="font-size:12px;font-weight:700;letter-spacing:1.1px;text-transform:uppercase;color:#5C6A85;">Your basket</div>
      </td></tr>

      @foreach($items as $item)
      <tr><td style="padding:0 20px 10px;font-family:{{ $font }};font-size:15px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
          <td style="color:#FFFFFF;font-weight:600;">{{ $item->quantity }} &times; {{ $item->tier_name }}</td>
          <td align="right" style="color:#AEB9CE;">{{ $money($item->unit_price) }} each</td>
        </tr></table>
      </td></tr>
      @endforeach

      @if((float) $order->discount_amount > 0)
      <tr><td style="padding:0 20px 10px;font-family:{{ $font }};font-size:14px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
          <td style="color:#19E6CE;">Discount</td>
          <td align="right" style="color:#19E6CE;font-weight:600;">&minus;{{ $money($order->discount_amount) }}</td>
        </tr></table>
      </td></tr>
      @endif

      <tr><td style="padding:12px 20px 18px;border-top:1px solid #1C2740;font-family:{{ $font }};font-size:16px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
          <td style="color:#8A97B0;">Total to pay</td>
          <td align="right" style="color:#FFFFFF;font-weight:800;font-size:20px;">{{ $money($order->total) }}</td>
        </tr></table>
      </td></tr>

    </table>
  </td></tr>
</table>

{{-- The one button that matters --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" align="center" style="padding:26px 44px 0;">
    <table role="presentation" cellpadding="0" cellspacing="0"><tr>
      <td bgcolor="#19E6CE" style="background-color:#19E6CE;background-image:linear-gradient(135deg,#19E6CE 0%,#19A1E6 100%);border-radius:14px;">
        <a href="{{ $payUrl }}" class="tk-btn" style="display:inline-block;padding:16px 34px;font-family:{{ $font }};font-size:16px;font-weight:800;color:#05070F;text-decoration:none;">
          {{ $heldUntil ? 'Finish paying '.$money($order->total) : 'Pick up where I left off' }} &rarr;
        </a>
      </td>
    </tr></table>

    @if($heldUntil)
    <p style="margin:14px 0 0;font-family:{{ $font }};font-size:13px;line-height:20px;color:#8A97B0;">
      Held until <strong style="color:#F8D21F;">{{ $heldUntil->format('g:ia') }}</strong>
      on {{ $heldUntil->format('D j M') }}. After that they go back on sale.
    </p>
    @else
    <p style="margin:14px 0 0;font-family:{{ $font }};font-size:13px;line-height:20px;color:#8A97B0;">
      Tickets are back on general sale, so this basket is first-come. It takes one tap to rebuild.
    </p>
    @endif
  </td></tr>
</table>

{{-- Where they're going, so the email sells the event and not just the invoice --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:26px 44px 0;font-family:{{ $font }};font-size:14px;line-height:23px;color:#8A97B0;">
    <strong style="color:#FFFFFF;">{{ $event->title }}</strong><br>
    {{ $starts->format('l j F, g:ia') }}<br>
    {{ $where }}{{ $event->city && ! str_contains($where, $event->city) ? ', '.$event->city : '' }}
  </td></tr>
</table>

@if(count($alsoAvailable))
{{-- Not pushy: a way through if their own tier is gone, and a nudge upward if not. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:24px 44px 0;font-family:{{ $font }};">
    <div style="font-size:12px;font-weight:700;letter-spacing:1.1px;text-transform:uppercase;color:#5C6A85;padding-bottom:10px;">Also on sale</div>
    @foreach($alsoAvailable as $tier)
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding-bottom:8px;"><tr>
        <td style="font-size:14px;color:#AEB9CE;">
          <a href="{{ $eventUrl }}" style="color:#AEB9CE;text-decoration:none;">{{ $tier->name }}</a>
          @if($tier->remaining() < 20)<span style="color:#F8D21F;"> · only {{ $tier->remaining() }} left</span>@endif
        </td>
        <td align="right" style="font-size:14px;color:#FFFFFF;font-weight:600;">{{ $money($tier->price) }}</td>
      </tr></table>
    @endforeach
  </td></tr>
</table>
@endif

{{-- Small answers to the two questions people actually have --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:24px 44px 36px;font-family:{{ $font }};font-size:13px;line-height:21px;color:#5C6A85;">
    <strong style="color:#8A97B0;">Buying for someone else?</strong>
    Pay first, then put each ticket in your guest's name — they'll get their own QR code.<br>
    <strong style="color:#8A97B0;">Changed your mind about the number?</strong>
    You can use a different M-Pesa number when you finish paying.<br>
    <span style="color:#5C6A85;">Order {{ $order->reference }}</span>
  </td></tr>
</table>

@endsection

@section('footer_note')
  You're getting this because you started booking {{ $event->title }} on Tikooh and didn't finish.
  <br><a href="{{ $unsubscribeUrl }}" style="color:#8A97B0;text-decoration:underline;">Don't email me about unfinished bookings</a> — one click.
@endsection
