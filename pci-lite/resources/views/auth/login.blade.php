<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · PCI-Lite</title>
    <style>
        *{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f4f7f5;color:#14251e;font:16px/1.5 system-ui,sans-serif}
        .panel{width:min(100%,420px);padding:32px;background:white;border:1px solid #dce7e1;border-radius:14px;box-shadow:0 12px 36px #10251f0c}
        .brand{color:#10251f;font-size:23px;font-weight:750;letter-spacing:-.6px}.brand span{color:#087653}
        h1{font-size:26px;margin:24px 0 4px;letter-spacing:-.5px}p{color:#53675d;margin:0 0 22px;font-size:14px}
        label{display:block;font-size:14px;font-weight:650;margin:14px 0 6px}input{width:100%;border:1px solid #c5d4cc;border-radius:8px;padding:12px;font:inherit}
        input:focus,button:focus-visible{outline:3px solid #57d3a2;outline-offset:2px}
        button{width:100%;margin-top:24px;border:0;border-radius:8px;padding:12px;background:#087653;color:white;font:inherit;font-weight:650;cursor:pointer}
        button:hover{background:#065f42}.error{background:#fdebed;color:#8f292e;border-radius:8px;padding:10px 12px;font-size:14px}
        .note{margin-top:18px;margin-bottom:0;font-size:13px}
    </style>
</head>
<body>
    <main class="panel">
        <div class="brand">PCI<span>·</span>Lite</div>
        <h1>Sign in</h1>
        <p>Access your PCI-Lite workspace.</p>
        @if ($errors->any())
            <div class="error" role="alert">{{ $errors->first() }}</div>
        @endif
        <form method="post" action="{{ route('login.store') }}">
            @csrf
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" autocomplete="username" value="{{ old('email') }}" required autofocus maxlength="255">
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required maxlength="72">
            <button type="submit">Sign in</button>
        </form>
        <p class="note">Need access? Contact your administrator.</p>
    </main>
</body>
</html>
