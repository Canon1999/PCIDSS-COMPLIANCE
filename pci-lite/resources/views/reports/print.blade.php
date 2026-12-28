<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PCI-Lite executive readiness report</title>
<style>
    body{font:14px system-ui,sans-serif;color:#14251e;margin:28px auto;max-width:900px;padding:0 16px}
    h1{font-size:24px}h2{font-size:17px;margin:8px 0 12px}
    .card{border:1px solid #cddbd4;border-radius:8px;padding:15px;margin-bottom:15px}
    .subtle,.stat-label{color:#475b51;font-size:12px}.stat-value{font-size:22px;font-weight:bold}
    .stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px}
    table{border-collapse:collapse;width:100%;table-layout:fixed;overflow-wrap:anywhere}td,th{padding:7px;text-align:left;border-bottom:1px solid #dde6df}
    .section-head{display:flex;justify-content:space-between;gap:12px;align-items:center}
    .errors,.bad{color:#8d2929}.progress{height:5px;background:#e7eee9}.progress span{display:block;height:5px;background:#087653}
    @media print{
        @page{margin:14mm}body{margin:0;padding:0;max-width:none;font-size:11pt}.screen-only{display:none}
        thead{display:table-header-group}tr{break-inside:avoid}h2{break-after:avoid}
        .progress{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    }
</style>
</head>
<body>
<p class="screen-only">Use your browser print command (Ctrl+P / Cmd+P), then select Save as PDF. Handle downloaded reports as sensitive institution data.</p>
<h1>PCI-Lite executive readiness report</h1>
@include('reports.analytics-content')
</body>
</html>
