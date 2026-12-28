<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'PCI-Lite') · PCI-Lite</title>
    <style>
        :root{font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#14251e;background:#f4f7f5;font-synthesis:none}
        *{box-sizing:border-box}body{margin:0}a{color:#087653;text-decoration:none}a:hover{text-decoration:underline}
        .shell{min-height:100vh;display:grid;grid-template-columns:245px 1fr}.sidebar{background:#10251f;color:#dce9e3;padding:28px 18px}
        .brand{font-weight:750;font-size:22px;letter-spacing:-.6px;color:#fff;padding:0 12px}.brand span{color:#57d3a2}
        .nav{margin-top:42px;display:grid;gap:6px}.nav a{color:#b8c9c1;padding:11px 12px;border-radius:8px;font-size:14px}.nav a:hover,.nav a.active{background:#1d3930;color:#fff;text-decoration:none}
        .nav-label{margin:24px 12px 5px;color:#789188;text-transform:uppercase;font-size:10px;letter-spacing:1.2px;font-weight:700}
        main{padding:36px 42px;min-width:0}.topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:32px}.eyebrow{font-size:12px;color:#76877f;margin-bottom:7px}.title{font-size:28px;letter-spacing:-.8px;margin:0}.subtle{color:#728179;font-size:13px}
        .button{display:inline-flex;align-items:center;justify-content:center;border:0;border-radius:7px;background:#087653;color:#fff;padding:10px 15px;font-weight:650;font-size:13px;cursor:pointer}.button:hover{background:#065f42;color:white;text-decoration:none}.button.secondary{background:#e8f0ec;color:#174a39}
        .grid{display:grid;gap:17px}.stats{grid-template-columns:repeat(4,minmax(0,1fr));margin-bottom:20px}.card{background:white;border:1px solid #e6ece8;border-radius:12px;padding:20px;box-shadow:0 2px 6px #19372908}
        .stat-label{color:#728179;font-size:12px;font-weight:550}.stat-value{font-size:30px;font-weight:700;letter-spacing:-1px;margin:12px 0 3px}.stat-note{font-size:12px;color:#7e8d85}
        .section-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:14px}.section-head h2{font-size:17px;margin:0}
        table{width:100%;border-collapse:collapse;font-size:13px}th{text-align:left;color:#7a8982;font-size:11px;text-transform:uppercase;letter-spacing:.5px;font-weight:650;padding:11px 10px;border-bottom:1px solid #e8eeea}
        td{padding:14px 10px;border-bottom:1px solid #edf1ee;vertical-align:middle}tr:last-child td{border-bottom:0}
        .badge{display:inline-block;border-radius:30px;background:#edf3ef;color:#466057;padding:5px 9px;font-size:11px;font-weight:650}.badge.good{color:#087653;background:#e5f6ef}.badge.warn{color:#9a6413;background:#fff3dc}.badge.bad{color:#a5363a;background:#fdebed}
        .progress{height:7px;background:#eaf0ec;border-radius:10px;overflow:hidden}.progress span{display:block;height:100%;background:#20a575}
        .alert{padding:12px 15px;border-radius:8px;background:#e5f6ef;color:#176447;margin-bottom:18px;font-size:13px}.errors{background:#fdebed;color:#a5363a;padding:12px 15px;border-radius:8px;margin-bottom:16px}
        .form-card{max-width:760px}.field{margin-bottom:17px}.field label{display:block;font-size:13px;font-weight:650;margin-bottom:7px}.field input,.field select,.field textarea{width:100%;border:1px solid #d9e3dd;border-radius:7px;padding:10px 11px;font:inherit;background:white}.field textarea{min-height:86px}
        .form-grid{display:grid;grid-template-columns:1fr 1fr;gap:15px}.toolbar{display:flex;gap:9px;align-items:center}.control-row{display:grid;grid-template-columns:minmax(0,1fr) 190px 1.2fr;gap:14px;align-items:center;padding:13px 10px;border-bottom:1px solid #edf1ee;font-size:13px}
        .muted{color:#718078}.score{font-size:32px;font-weight:750;letter-spacing:-1px}.score-layout{display:flex;align-items:center;gap:14px}
        @media(max-width:900px){.shell{grid-template-columns:1fr}.sidebar{padding:15px 20px}.nav{display:flex;flex-wrap:wrap;margin-top:18px}.nav-label{display:none}.brand{padding:0}.stats{grid-template-columns:repeat(2,1fr)}main{padding:25px 20px}}
        @media(max-width:600px){.stats{grid-template-columns:1fr 1fr}.form-grid{grid-template-columns:1fr}.control-row{grid-template-columns:1fr}.topbar{align-items:flex-start;gap:15px}.topbar .button{white-space:nowrap}main{padding:22px 14px}.card{padding:15px;overflow:auto}}
        :focus-visible{outline:3px solid #a66b10;outline-offset:3px}.sidebar :focus-visible{outline-color:#69edb9}
        .skip-link{position:absolute;top:8px;left:8px;transform:translateY(-150%);background:white;padding:12px;z-index:5}.skip-link:focus{transform:none}
        .nav a{min-height:44px;display:flex;align-items:center}.nav-label{color:#a3bcb1}
        .subtle,.stat-label,.stat-note,.muted{color:#50675b}th{color:#52675c}
        .flow-card{margin-bottom:18px}.card h2{font-size:17px;margin:0 0 12px}.admin-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
        .toolbar,.filter-form,.inline-form{display:flex;align-items:center;flex-wrap:wrap;gap:10px}.filter-form{align-items:flex-end;margin:12px 0}.filter-form .field{margin:0;min-width:150px}
        .inline-form{margin:4px 0}.inline-form select{font:inherit;border:1px solid #cbd9d0;border-radius:6px;padding:8px;background:white}
        .button{min-height:40px}.table-scroll{overflow-x:auto}.table-scroll table{min-width:580px}.account-details{display:grid;grid-template-columns:auto 1fr;gap:9px 16px;font-size:13px}.account-details dt{font-weight:650}.account-details dd{margin:0;overflow-wrap:anywhere}
        .membership-list{padding-left:20px}.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
        @media(max-width:750px){.admin-grid{grid-template-columns:1fr}.topbar{flex-wrap:wrap}.nav{gap:3px}.nav a{padding:9px}.card{overflow-wrap:anywhere}.filter-form .field{width:100%}}
    </style>
</head>
<body>
<a class="skip-link" href="#main-content">Skip to content</a>
<div class="shell">
    <aside class="sidebar">
        <a class="brand" href="{{ route('dashboard') }}">PCI<span>·</span>Lite</a>
        <nav class="nav" aria-label="Workspace navigation">
            <a href="{{ route('dashboard') }}" class="{{ request()->routeIs('dashboard') ? 'active' : '' }}">Overview</a>
            <div class="nav-label">Manage</div>
            <a href="{{ route('institutions.index') }}" class="{{ request()->routeIs('institutions.*') ? 'active' : '' }}">Institutions</a>
            <a href="{{ route('assessments.index') }}" class="{{ request()->routeIs('assessments.*') ? 'active' : '' }}">Assessments</a>
            <a href="{{ route('remediation.index') }}" class="{{ request()->routeIs('remediation.*') ? 'active' : '' }}">Risk & remediation</a>
            <a href="{{ route('reports.analytics') }}" class="{{ request()->routeIs('reports.analytics*') ? 'active' : '' }}">Reporting & analytics</a>
            <a href="{{ route('reports.monitoring') }}" class="{{ request()->routeIs('reports.monitoring') ? 'active' : '' }}">Compliance monitoring</a>
            <a href="{{ route('evidence.index') }}" class="{{ request()->routeIs('evidence.*') ? 'active' : '' }}">Evidence library</a>
            <div class="nav-label">Account</div>
            @can('access.request')
            <a href="{{ route('admin.access.index') }}" class="{{ request()->routeIs('admin.access.*') ? 'active' : '' }}">Access administration</a>
            @endcan
            <a href="{{ route('account.show') }}" class="{{ request()->routeIs('account.*') ? 'active' : '' }}">My account</a>
            <a href="{{ route('mfa.stepup') }}">Security verification</a>
        </nav>
        @auth
            <div style="margin:30px 12px 0;border-top:1px solid #345146;padding-top:16px">
                <div style="font-size:13px;color:#dce9e3;overflow-wrap:anywhere">{{ auth()->user()->name }}</div><div style="font-size:12px;color:#b8c9c1;margin-top:4px">{{ ucfirst(auth()->user()->role) }}</div>
                <form method="post" action="{{ route('logout') }}" style="margin-top:10px">
                    @csrf
                    <button type="submit" class="button secondary">Sign out</button>
                </form>
            </div>
        @endauth
        <div style="margin:45px 12px 0;color:#789188;font-size:11px;line-height:1.6">Assessment support only.<br>Not a PCI DSS certification.</div>
    </aside>
    <main id="main-content" tabindex="-1">
        @if(session('success'))<div class="alert" role="status">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="errors" role="alert">{{ $errors->first() }}</div>@endif
        @yield('content')
    </main>
</div>
</body>
</html>
