@extends('dashboard.layout')
@section('title', 'Home')
@use('App\Support\LocalTime')
@section('content')
<h1>Home</h1>
<div class="grid">
  <div class="card">
    <h2>ComSec worker</h2>
    @if ($worker && ! $workerOnline && $mirror['configured'])
      {{-- With the database copy (D-034) the worker is only a fallback: off is fine. --}}
      <div class="big">Off</div>
      <div class="muted">Not needed: ComSec's data comes from its database. Start it only to read a company from ComSec's screens ("Read now").</div>
    @elseif ($worker)
      <div class="big {{ $workerOnline ? 'ok' : 'error' }}">{{ $workerOnline ? 'Online' : 'Offline' }}</div>
      <div class="muted">{{ $worker->name }} {{ $worker->version }} · last seen {{ LocalTime::ago($worker->last_seen_at) }}</div>
      @if ($comsecState)<div class="muted">ComSec: {{ str_replace('_', ' ', $comsecState) }}</div>@endif
      @if ($serverDownSince)
        <div class="error">Since {{ LocalTime::at($serverDownSince) }}: {{ $serverProblem }}
          Scans and reads wait. @if ($serverRetryAt)Next try {{ LocalTime::at($serverRetryAt) }}.@endif</div>
      @endif
    @else
      <div class="big error">Not set up</div>
    @endif
  </div>
  <div class="card wide">
    <h2>ComSec data</h2>
    <div class="muted">Read every day at {{ $records['times'] }}{{ $mirror['configured'] ? " from ComSec's database, without opening ComSec" : " from ComSec's screens" }}@if ($records['started']); last scan {{ LocalTime::at($records['started']) }}@endif.</div>
    <table class="plain">
      <tr>
        <td>Companies</td>
        <td>@if ($lastSync){{ $lastSync->record_count }} <span class="muted">· {{ LocalTime::at($lastSync->finished_at) }}</span>@else<span class="muted">not read yet</span>@endif</td>
        <td>@if ($pendingSync)<span class="muted">reading…</span>@else
          <form class="inline" method="post" action="{{ url('/dashboard/listing/refresh') }}">@csrf<button class="light">Read</button></form>@endif</td>
      </tr>
      <tr>
        <td>People</td>
        <td>{{ $people['rows'] }} @if ($people['read_at'])<span class="muted">· {{ LocalTime::at($people['read_at']) }}</span>@endif</td>
        <td>@if ($people['pending'])<span class="muted">reading…</span>@else
          <form class="inline" method="post" action="{{ url('/dashboard/people/refresh') }}">@csrf<button class="light">Read</button></form>@endif</td>
      </tr>
      <tr>
        <td>Full records</td>
        <td>{{ $records['stored'] }} of {{ $records['listed'] }} @if ($records['waiting'])<span class="muted">· {{ $records['waiting'] }} waiting</span>@endif</td>
        <td></td>
      </tr>
      <tr>
        <td>Database copy</td>
        <td>@if (! $mirror['configured'])<span class="muted">not set up (COMSEC_DATABASE.md)</span>
          @elseif ($mirror['refreshed_at']){{ $mirror['tables'] }} tables, {{ number_format($mirror['rows']) }} rows <span class="muted">· {{ LocalTime::at($mirror['refreshed_at']) }} ({{ $mirror['seconds'] }} s)</span>
          @else<span class="muted">not copied yet</span>@endif</td>
        <td>@if ($mirror['configured'])<form class="inline" method="post" action="{{ url('/dashboard/comsec/copy') }}">@csrf<button class="light">Copy now</button></form>@endif</td>
      </tr>
    </table>
    @if ($mirror['error'])
      <div class="error">Last database copy failed {{ LocalTime::ago($mirror['failed_at']) }}: {{ $mirror['error'] }}</div>
    @endif
    @if ($lastAttempt && $lastAttempt->status === 'failed')
      <div class="error">Last Master Listing read failed {{ LocalTime::ago($lastAttempt->finished_at) }}: {{ $lastAttempt->error['reason'] ?? ($lastAttempt->error['kind'] ?? '') }}</div>
    @endif
    <p><form class="inline" method="post" action="{{ url('/dashboard/scan') }}">@csrf<button>Scan now</button></form></p>
  </div>
  <div class="card">
    <h2>Companies</h2>
    <div class="big">{{ $counts['companies'] }} active</div>
    <div><a href="{{ url('/dashboard/companies?issue=no-ye') }}">{{ $counts['no_ye'] }} without Y/E</a> (no FS reminder)</div>
    <div><a href="{{ url('/dashboard/companies?issue=no-secretary') }}">{{ $counts['no_secretary'] }} without secretary</a> (no reminders)</div>
    <div><a href="{{ url('/dashboard/companies?issue=no-email') }}">{{ $counts['no_email'] }} without email</a></div>
    @if ($counts['secretaries_without_email'])
      <div class="warning"><a href="{{ url('/dashboard/secretaries') }}">{{ $counts['secretaries_without_email'] }} secretaries</a> have no email yet</div>
    @endif
  </div>
  <div class="card">
    <h2>Claude</h2>
    <div class="big {{ $claudeConfigured ? 'ok' : 'error' }}">{{ $claudeConfigured ? 'API key set' : 'No API key' }}</div>
    <div class="muted">Check the connection with <code>php artisan assistant:check</code>.</div>
  </div>
  <div class="card">
    <h2>Form runs</h2>
    @forelse ($formRuns as $run)
      <div style="margin-bottom:8px">
        <strong>{{ $run['title'] }}</strong> <span class="muted">· {{ $run['companies'] }} {{ $run['companies'] === 1 ? 'company' : 'companies' }} · started {{ $run['started_at'] }}</span>
        <div class="{{ $run['stalled'] || $run['status'] === 'failed' ? 'error' : '' }}">
          @if ($run['stalled']) No progress since {{ $run['last_progress_at'] ?? $run['started_at'] }}; it may have stopped. Check the "Office AI - forms queue" window. Last step: @endif
          {{ $run['step'] }}@if ($run['status'] === 'running') · {{ $run['percent'] }}%@endif
        </div>
        @if ($run['status'] === 'running')
          <div style="height:6px;background:#e5e7eb;border-radius:3px;margin-top:4px"><div style="height:6px;border-radius:3px;background:{{ $run['stalled'] ? '#b91c1c' : '#16a34a' }};width:{{ $run['percent'] }}%"></div></div>
        @endif
      </div>
    @empty
      <div class="muted">None running, and none in the last day.</div>
    @endforelse
  </div>
  <div class="card">
    <h2>Saved forms</h2>
    @forelse ($savedForms as $form)
      <div><strong>{{ $form->name }}</strong> <span class="muted">· {{ count($form->forms) }} {{ count($form->forms) === 1 ? 'form' : 'forms' }} · saved {{ LocalTime::date($form->updated_at) }}@if ($form->used) · used {{ $form->used }}×@endif</span></div>
    @empty
      <div class="muted">None yet. After a form run you are happy with, tell the assistant "save this as PD 11"; then "fill PD 11 for …" needs nothing sent.</div>
    @endforelse
  </div>
</div>

<h2>Recent activity <a class="muted" href="{{ url('/dashboard/activity') }}" style="font-weight:normal">(all)</a></h2>
@include('dashboard.partials.activity-table', ['activities' => $activities])
@endsection
