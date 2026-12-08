@extends('dashboard.layout')
@section('title', 'Reminders')
@use('App\Support\LocalTime')
@section('content')
<h1>Reminders</h1>

<div class="grid">
  <div class="card">
    <h2>Automatic reminders</h2>
    <div class="big {{ $enabled ? 'ok' : 'error' }}">{{ $enabled ? 'ON' : 'OFF' }}</div>
    <div class="muted">@if ($goLive) Switched on since {{ \Carbon\Carbon::parse($goLive)->format('j/n/Y') }} @else Never switched on yet @endif</div>
    <form method="post" action="{{ url('/dashboard/reminders/toggle') }}" style="margin-top:8px"
          onsubmit="return confirm('{{ $enabled ? 'Switch automatic reminders OFF?' : 'Switch automatic reminders ON? Reminders due before today are marked done, not sent.' }}')">
      @csrf<button class="{{ $enabled ? 'light' : '' }}">{{ $enabled ? 'Switch off' : 'Switch on' }}</button>
    </form>
  </div>
  <div class="card">
    <h2>Mode</h2>
    @if ($testMode)
      <div class="big warning">Test mode</div>
      <div class="muted">Every email goes only to {{ $testEmail }}, on the Firm A letterhead.</div>
    @else
      <div class="big error">Live</div>
      <div class="muted">Emails go to clients and are CC'd to secretaries.</div>
    @endif
    @unless ($mailConfigured)<div class="error">Gmail is not set up (MAIL_USERNAME / MAIL_PASSWORD in .env).</div>@endunless
  </div>
  <div class="card">
    <h2>Sending</h2>
    <div class="big">{{ $sentToday }} / {{ $dailyCap }}</div>
    <div class="muted">emails today · sent between {{ $sendFrom }} and {{ $sendUntil }}</div>
    <form method="post" action="{{ url('/dashboard/reminders/run') }}" style="margin-top:8px">@csrf<button class="light">Run now</button></form>
  </div>
</div>

<h2>Needs attention ({{ $review->count() }})</h2>
@if ($review->isEmpty())
  <p class="muted">Nothing held.</p>
@else
<table>
  <tr><th>Due</th><th>Company</th><th>Reminder</th><th>Why it is held</th><th></th></tr>
  @foreach ($review as $r)
    <tr>
      <td>{{ $r->due_on->format('j/n/Y') }}</td>
      <td><strong>{{ $r->company->name }}</strong></td>
      <td>{{ $r->label() }}</td>
      <td>{{ $r->note }}
        @foreach ($r->messages->whereIn('status', ['failed', 'review']) as $m)
          <div class="muted">{{ $m->to_email }}: {{ $m->error }}</div>
        @endforeach
      </td>
      <td style="white-space:nowrap">
        <form class="inline" method="post" action="{{ url("/dashboard/reminders/{$r->id}/release") }}" onsubmit="return confirm('Send this reminder on the next run?')">@csrf<button>Send now</button></form>
        <form class="inline" method="post" action="{{ url("/dashboard/reminders/{$r->id}/done") }}" onsubmit="return confirm('Mark as done without sending?')">@csrf<button class="light">Mark done</button></form>
      </td>
    </tr>
  @endforeach
</table>
@endif

@if ($inProgress->isNotEmpty())
<h2 style="margin-top:20px">In progress</h2>
<table>
  <tr><th>Due</th><th>Company</th><th>Reminder</th><th>Status</th></tr>
  @foreach ($inProgress as $r)
    <tr><td>{{ $r->due_on->format('j/n/Y') }}</td><td>{{ $r->company->name }}</td><td>{{ $r->label() }}</td>
      <td>{{ $r->status === 'collecting' ? 'Reading directors and members from ComSec' : ucfirst($r->status) }}</td></tr>
  @endforeach
</table>
@endif

<h2 style="margin-top:20px">Coming up (next 7 days)</h2>
@if (empty($upcoming))
  <p class="muted">Nothing due in the next 7 days.</p>
@else
<table>
  <tr><th>Due</th><th>Company</th><th>Reminder</th><th>Sender</th></tr>
  @foreach ($upcoming as $u)
    <tr><td>{{ $u['due']->format('j/n/Y') }}</td><td>{{ $u['company']->name }}</td><td>{{ $u['type'] }}</td><td>{{ $u['company']->sender() }}</td></tr>
  @endforeach
</table>
@endif

<h2 style="margin-top:20px">Recently sent or done</h2>
@if ($recent->isEmpty())
  <p class="muted">Nothing yet.</p>
@else
<table>
  <tr><th>Due</th><th>Company</th><th>Reminder</th><th>Outcome</th></tr>
  @foreach ($recent as $r)
    <tr>
      <td>{{ $r->due_on->format('j/n/Y') }}</td>
      <td>{{ $r->company->name }}</td>
      <td>{{ $r->label() }}</td>
      <td>
        @if ($r->status === 'sent')
          <span class="tag ok">sent {{ LocalTime::at($r->sent_at) }}</span>
          @foreach ($r->messages as $m)
            <div class="muted">{{ $m->kind === 'notice' ? 'Notice to secretary' : 'To' }} {{ $m->to_email }}@if ($m->cc) (CC {{ implode(', ', $m->cc) }})@endif · {{ count($m->letters) }} letter(s)@if ($m->sent_as && $m->sent_as['to'] !== [$m->to_email]) · test: went to {{ implode(', ', $m->sent_as['to']) }}@endif</div>
          @endforeach
        @else
          <span class="tag">done</span> <span class="muted">{{ $r->note }}</span>
        @endif
      </td>
    </tr>
  @endforeach
</table>
@endif
@endsection
