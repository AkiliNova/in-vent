{{-- The page an organiser lands on after tapping a score in the recap email. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Thanks · Tikooh</title>
<style>
  * { box-sizing: border-box; }
  body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px;
    font-family: Inter, Segoe UI, Helvetica, Arial, sans-serif; color:#E6EDF7;
    background:#05070F radial-gradient(ellipse at top, #0E2A3A 0%, #05070F 60%); }
  .card { width:100%; max-width:480px; background:#0B1220; border:1px solid #1C2740; border-radius:24px; overflow:hidden; }
  .bar { height:4px; background:linear-gradient(90deg,#19E6CE,#19A1E6 50%,#8B5CF6); }
  .inner { padding:34px 32px 30px; }
  .logo { font-size:22px; font-weight:800; color:#fff; letter-spacing:-0.5px; text-align:center; }
  .logo span { color:#19E6CE; }
  .tick { width:60px; height:60px; margin:22px auto 0; border-radius:50%; display:flex; align-items:center; justify-content:center;
    background:rgba(25,230,206,.12); color:#19E6CE; font-size:28px; }
  h1 { margin:18px 0 8px; font-size:23px; text-align:center; }
  p { margin:0; color:#AEB9CE; line-height:1.6; text-align:center; }
  .score { display:flex; gap:8px; justify-content:center; margin:22px 0 0; }
  .score span { width:44px; padding:11px 0; text-align:center; border-radius:11px; border:1px solid #1C2740;
    background:#0E1729; color:#5C6A85; font-weight:700; }
  .score span.on { border-color:#19E6CE; background:rgba(25,230,206,.14); color:#19E6CE; }
  label { display:block; margin:24px 0 8px; font-size:14px; color:#8A97B0; }
  textarea { width:100%; min-height:104px; resize:vertical; padding:13px 14px; border-radius:13px;
    border:1px solid #1C2740; background:#0E1729; color:#E6EDF7; font:400 15px Inter, Segoe UI, Arial, sans-serif; }
  textarea:focus { outline:none; border-color:#19E6CE; }
  button { width:100%; margin-top:14px; border:0; cursor:pointer; padding:14px 28px; border-radius:14px;
    font:800 16px Inter, Segoe UI, Arial, sans-serif; color:#05070F; background:linear-gradient(135deg,#19E6CE,#19A1E6); }
  .foot { margin-top:22px; font-size:12px; color:#5C6A85; text-align:center; }
  .foot a { color:#8A97B0; }
</style>
</head>
<body>
  <div class="card">
    <div class="bar"></div>
    <div class="inner">
      <div class="logo">tikooh<span>.</span></div>

      @if($saved)
        <div class="tick">&#10003;</div>
        <h1>Got it — thank you.</h1>
        <p>
          A person reads every one of these, and what you said goes into what we build next.
          @if(($feedback->score ?? 5) <= 3)
            We may reply directly to see what we can put right.
          @endif
        </p>
      @else
        <div class="tick">&#10003;</div>
        <h1>Thanks — {{ $score }} out of 5 is in.</h1>
        <p>
          @if($score >= 4)
            Glad it worked for you. If there's one thing that would have made it better, we'd love to hear it.
          @elseif($score === 3)
            Noted. What would have moved it up a notch?
          @else
            Sorry it got in the way. Tell us what happened and we'll look at it properly.
          @endif
        </p>

        <div class="score" aria-label="Your score: {{ $score }} of 5">
          @for($i = 1; $i <= 5; $i++)
            <span class="{{ $i === $score ? 'on' : '' }}">{{ $i }}</span>
          @endfor
        </div>

        {{-- No action and no CSRF token: posting to the same URL keeps the
             signature, and the API group is stateless so there is no session. --}}
        <form method="post">
          <label for="comment">Anything else? (optional)</label>
          <textarea id="comment" name="comment" autofocus
            placeholder="{{ $score >= 4 ? 'What worked, and what one thing would you change?' : 'What went wrong, or what were you trying to do?' }}"></textarea>
          <button type="submit">Send it</button>
        </form>
      @endif

      <p class="foot">
        About {{ $feedback->event?->title ?? 'your event' }} &middot;
        <a href="{{ rtrim((string) config('app.frontend_url'), '/') }}">tikooh.com</a>
      </p>
    </div>
  </div>
</body>
</html>
