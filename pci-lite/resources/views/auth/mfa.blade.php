<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Security verification · PCI-Lite</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f4f7f5;color:#14251e;font:16px/1.5 system-ui,sans-serif}main{width:min(100%,520px);padding:32px;background:white;border:1px solid #dce7e1;border-radius:14px}h1{font-size:25px;margin:12px 0}p{color:#53675d}label{display:block;margin-top:16px;font-weight:650}input,select{width:100%;padding:12px;border:1px solid #c5d4cc;border-radius:8px;font:inherit}button,a.button{display:block;width:100%;text-align:center;margin:20px 0 12px;padding:12px;border:0;border-radius:8px;background:#087653;color:white;font:inherit;font-weight:650;text-decoration:none;cursor:pointer}a{color:#087653}code{overflow-wrap:anywhere;background:#eef4f0;padding:8px;display:block;user-select:all}.codes{display:grid;gap:6px}.error{padding:10px;background:#fdebed;color:#8f292e;border-radius:8px}
</style>
</head>
<body><main>
<strong>PCI·Lite</strong>
@if($errors->any()) <p class="error" role="alert">{{ $errors->first() }}</p> @endif
@if($mode === 'activate')
<h1>Set up your authenticator</h1>
<p>Enter the one-time activation token supplied by your verified support operator. It expires after 15 minutes.</p>
<form action="{{ route('mfa.activate') }}" method="post">
@csrf
<label for="activation_token">Activation token</label>
<input id="activation_token" name="activation_token" type="password" maxlength="64" required autocomplete="off">
<button>Continue</button>
</form>
@elseif($mode === 'confirm')
<h1>Confirm your authenticator</h1>
<p>In your authenticator app, manually add a time-based account named PCI-Lite. Use SHA-1, six digits and a 30-second interval. Enter this setup key in the app, not in any other website:</p>
<code>{{ $secret }}</code>
<form action="{{ route('mfa.confirm') }}" method="post">
@csrf
<label for="code">Current six-digit code</label>
<input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
<button>Confirm and sign in</button>
</form>
@elseif($mode === 'recovery')
<h1>Save your recovery codes</h1>
<p>Each code can be used once with your password. Store them in a secure password manager or other protected location. They will not be displayed again.</p>
<div class="codes">@foreach($codes as $code)<code>{{ $code }}</code>@endforeach</div>
<a class="button" href="{{ route('dashboard') }}">Continue to workspace</a>
@elseif($mode === 'stepup')
<h1>Security verification</h1>
<p>Verify your password and a fresh authenticator code to perform sensitive actions for the next five minutes. If you just used a code, wait for the next one.</p>
<form action="{{ route('mfa.reverify') }}" method="post">
@csrf
<label for="password">Password</label>
<input id="password" name="password" type="password" required maxlength="72" autocomplete="current-password">
<label for="code">Authenticator code</label>
<input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required>
<button>Verify</button>
</form>
<a href="{{ route('dashboard') }}">Back to workspace</a>
@else
<h1>Verify your sign-in</h1>
<p>Enter your authenticator code or a single-use recovery code. Your password alone does not grant access.</p>
<form action="{{ route('mfa.verify') }}" method="post">
@csrf
<label for="method">Verification method</label>
<select id="method" name="method"><option value="totp">Authenticator code</option><option value="recovery">Recovery code</option></select>
<label for="code">Code</label>
<input id="code" name="code" type="password" autocomplete="one-time-code" maxlength="32" required>
<button>Sign in</button>
</form>
@endif
@if(in_array($mode, ['challenge', 'activate', 'confirm'], true))
<a href="{{ route('login') }}">Start over</a>
@endif
</main></body>
</html>
