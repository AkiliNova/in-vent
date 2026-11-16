@extends('mail.layout')

@php
    $font = 'Inter,Segoe UI,Helvetica,Arial,sans-serif';
@endphp

@section('title', $invite ? 'Your Tikooh account' : 'Reset your password')
@section('preheader', $invite ? 'Choose a password to start using Tikooh'.($org ? ' for '.$org : '').'.' : 'Use this link within an hour to choose a new password.')

@section('content')
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" style="padding:36px 44px 8px;font-family:{{ $font }};">
    <h1 class="tk-hero-title" style="margin:0;font-size:32px;line-height:40px;font-weight:800;letter-spacing:-0.5px;color:#FFFFFF;">
      {{ $invite ? 'Welcome'.($name ? ', '.$name : '') : 'Reset your password' }}
    </h1>
    <p style="margin:14px 0 0;font-size:16px;line-height:25px;color:#AEB9CE;">
      @if($invite)
        {{ $invitedBy ?: 'Someone' }} added you to <strong style="color:#FFFFFF;">{{ $org ?: 'Tikooh' }}</strong> as {{ $roleLabel }}.
        Choose a password to sign in. You'll use <strong style="color:#FFFFFF;">{{ $email }}</strong> as your login.
      @else
        We got a request to reset the password for <strong style="color:#FFFFFF;">{{ $email }}</strong>. If that was you, choose a new one below.
      @endif
    </p>
  </td></tr>
</table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
  <tr><td class="tk-pad" align="center" style="padding:28px 44px 12px;">
    <table role="presentation" cellpadding="0" cellspacing="0"><tr>
      <td bgcolor="#19E6CE" style="background-color:#19E6CE;background-image:linear-gradient(135deg,#19E6CE 0%,#19A1E6 100%);border-radius:14px;">
        <a href="{{ $url }}" style="display:inline-block;padding:14px 30px;font-family:{{ $font }};font-size:15px;font-weight:800;color:#05070F;text-decoration:none;">{{ $invite ? 'Choose my password' : 'Choose a new password' }} &rarr;</a>
      </td>
    </tr></table>
  </td></tr>
  <tr><td class="tk-pad" align="center" style="padding:0 44px 36px;font-family:{{ $font }};font-size:13px;line-height:20px;color:#5C6A85;">
    {{ $invite ? 'This link works for 3 days.' : 'This link works for 1 hour.' }} If it has expired, ask for a new one.
  </td></tr>
</table>
@endsection

@section('footer_note')
  @if($invite)
    Not expecting this? You can ignore it; nothing happens until a password is chosen.
  @else
    Didn't ask for this? Ignore it and your password stays the same.
  @endif
@endsection
