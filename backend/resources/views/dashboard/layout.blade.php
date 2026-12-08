<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') · Office Assistant</title>
<style>
  :root { --head: #075e54; --bg: #f0f2f5; --card: #fff; --text: #111b21; --muted: #667781; --line: #e2e6ea;
          --ok: #1e7f4f; --warn: #a15c00; --err: #b3261e; --link: #027eb5; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 14px/1.45 system-ui, "Segoe UI", sans-serif; color: var(--text); background: var(--bg); }
  header { background: var(--head); color: #fff; padding: 0 20px; display: flex; align-items: center; gap: 24px; height: 52px; }
  header .brand { font-weight: 600; font-size: 16px; }
  nav a { color: #d9fdd3; text-decoration: none; padding: 16px 10px; display: inline-block; }
  nav a.on { color: #fff; border-bottom: 3px solid #fff; padding-bottom: 13px; }
  main { max-width: 1200px; margin: 0 auto; padding: 20px; }
  h1 { font-size: 20px; margin: 0 0 16px; }
  h2 { font-size: 15px; margin: 0 0 10px; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px; margin-bottom: 20px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 8px; padding: 14px 16px; }
  .card .big { font-size: 22px; font-weight: 600; }
  .muted { color: var(--muted); }
  .ok { color: var(--ok); } .warning { color: var(--warn); } .error { color: var(--err); }
  table { width: 100%; border-collapse: collapse; background: var(--card); border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
  th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
  th { background: #f7f8fa; font-weight: 600; font-size: 13px; color: #3b4a54; }
  tr:last-child td { border-bottom: 0; }
  .tag { display: inline-block; font-size: 12px; padding: 1px 7px; border-radius: 10px; background: #eef1f4; margin: 1px 2px 1px 0; white-space: nowrap; }
  .tag.warning { background: #fff1db; } .tag.error { background: #fde7e5; } .tag.ok { background: #e3f4ea; }
  form.inline { display: inline; }
  input[type=text], input[type=email], input[type=date], select { font: inherit; padding: 6px 8px; border: 1px solid #c9d1d9; border-radius: 6px; }
  button { font: inherit; padding: 6px 12px; border: 0; border-radius: 6px; background: var(--head); color: #fff; cursor: pointer; }
  table.plain { width: auto; margin: 8px 0; } table.plain td { border: 0; padding: 3px 12px 3px 0; background: none; white-space: nowrap; }
  .card.wide { grid-column: span 2; } @media (max-width: 700px) { .card.wide { grid-column: auto; } }
  button.light { background: #e7ecef; color: var(--text); }
  .filters { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 14px; }
  .flash { background: #e3f4ea; border: 1px solid #b9e3c9; padding: 8px 12px; border-radius: 6px; margin-bottom: 14px; }
  a { color: var(--link); }
  .pre { white-space: pre-line; }
  .pager { margin-top: 12px; }
  .pager nav { display: flex; gap: 6px; flex-wrap: wrap; }
</style>
</head>
<body>
<header>
  <div class="brand">Office Assistant</div>
  <nav>
    @php($page = trim(request()->path(), '/'))
    <a href="{{ url('/dashboard') }}" class="{{ $page === 'dashboard' ? 'on' : '' }}">Home</a>
    <a href="{{ url('/dashboard/activity') }}" class="{{ $page === 'dashboard/activity' ? 'on' : '' }}">Activity</a>
    <a href="{{ url('/dashboard/reminders') }}" class="{{ $page === 'dashboard/reminders' ? 'on' : '' }}">Reminders</a>
    <a href="{{ url('/dashboard/companies') }}" class="{{ $page === 'dashboard/companies' ? 'on' : '' }}">Companies</a>
    <a href="{{ url('/dashboard/letters') }}" class="{{ $page === 'dashboard/letters' ? 'on' : '' }}">Letters</a>
    <a href="{{ url('/dashboard/sent') }}" class="{{ $page === 'dashboard/sent' ? 'on' : '' }}">Sent</a>
    <a href="{{ url('/dashboard/secretaries') }}" class="{{ $page === 'dashboard/secretaries' ? 'on' : '' }}">Secretaries</a>
    <a href="{{ url('/dashboard/whatsapp') }}" class="{{ $page === 'dashboard/whatsapp' ? 'on' : '' }}">WhatsApp</a>
    <a href="{{ url('/chat') }}">Chat</a>
  </nav>
</header>
<main>
  @if (session('status'))<div class="flash">{{ session('status') }}</div>@endif
  @if ($errors->any())<div class="flash error">{{ $errors->first() }}</div>@endif
  @yield('content')
</main>
</body>
</html>
