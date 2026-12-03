<?php
declare(strict_types=1);

function page(string $title, string $body, bool $wide = false): never
{
    $f = flash();
    $msg = $f ? '<p class="msg ' . e($f[0]) . '" role="alert">' . e($f[1]) . '</p>' : '';
    $w = $wide ? ' wide' : '';
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>' . e($title) . ' · ' . APP_NAME . '</title>
<link href="https://fonts.googleapis.com/css2?family=Hanken+Grotesk:wght@300;400;600;700&display=swap" rel="stylesheet">
<style>
:root{color-scheme:light dark;--bg:light-dark(#f4f7fa,#071a2e);--card:light-dark(#fff,#0d2a47);--ink:light-dark(#0a2540,#e8f2fb);--mut:light-dark(#5a7189,#9db4c9);--line:light-dark(#dde6ee,#1d3d5e);--sea:#0a2540;--sky:#8fd3ff;--pink:#ff5c8a}
*{box-sizing:border-box;min-width:0}
body{margin:0;min-height:100vh;background:var(--sea);color:var(--ink);font:16px/1.5 "Hanken Grotesk",system-ui,sans-serif;display:grid;place-items:center;padding:20px}
.box{background:var(--card);border-radius:16px;padding:clamp(22px,4vw,40px);width:min(440px,100%);box-shadow:0 20px 60px #0006}
.box.wide{width:min(1000px,100%)}
.brand{font-weight:300;font-size:22px;margin-bottom:18px}.brand b{font-weight:700;color:light-dark(var(--sea),var(--sky))}
h1{font-size:28px;line-height:1.1;margin:0 0 8px;font-weight:600}
p{margin:0 0 14px}.mut{color:var(--mut);font-size:14px}
label{display:grid;gap:4px;font-size:14px;color:var(--mut);margin-bottom:12px}
input,select{font:inherit;font-size:16px;color:var(--ink);background:var(--bg);border:1px solid var(--line);border-radius:9px;padding:10px 12px;min-height:44px;width:100%}
button,.btn{font:inherit;font-size:15px;border:1px solid var(--line);background:var(--card);color:var(--ink);border-radius:9px;padding:10px 16px;min-height:44px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center}
button.p{background:var(--pink);border-color:var(--pink);color:#fff;font-weight:600;width:100%;justify-content:center;margin-top:6px}
button.s,.btn.s{min-height:34px;padding:5px 10px;font-size:14px}
input:focus-visible,button:focus-visible,.btn:focus-visible{outline:3px solid var(--sky);outline-offset:2px}
.msg{padding:10px 14px;border-radius:9px;font-size:15px}.msg.err{background:light-dark(#ffe3eb,#5a1f33)}.msg.ok{background:light-dark(#dcf5e8,#134a32)}
table{width:100%;border-collapse:collapse;font-size:15px}th{text-align:left;font-size:13px;color:var(--mut);font-weight:500;padding:8px;border-bottom:1px solid var(--line)}
td{padding:9px 8px;border-bottom:1px solid var(--line);vertical-align:middle}
.row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:0 12px}
.tag{font-size:13px;padding:2px 9px;border-radius:20px;background:light-dark(#e3f2fd,#16406a);white-space:nowrap}.tag.off{background:light-dark(#eee,#333)}
.top{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px}
.scroll{overflow-x:auto}
details{margin-top:6px}summary{cursor:pointer;color:var(--mut);font-size:14px}
</style></head><body><main class="box' . $w . '"><div class="brand">Ennobled <b>ERP</b></div>' . $msg . $body . '</main></body></html>';
    exit;
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}
