@extends('dashboard.layout')
@section('title', 'Companies')
@use('App\Support\LocalTime')
@section('content')
<h1>Companies <span class="muted" style="font-weight:normal">({{ $companies->count() }})</span></h1>
<form class="filters" method="get">
  <input type="text" name="q" value="{{ $search }}" placeholder="Name, ref or registration no">
  <select name="issue">
    <option value="">All</option>
    <option value="no-ye" @selected($issue === 'no-ye')>Without Y/E (no FS reminder)</option>
    <option value="no-secretary" @selected($issue === 'no-secretary')>Without secretary (no reminders)</option>
    <option value="no-email" @selected($issue === 'no-email')>Without email</option>
    <option value="not-listed" @selected($issue === 'not-listed')>No longer in the listing</option>
  </select>
  <button>Filter</button>
  <a href="{{ url('/dashboard/companies') }}">Clear</a>
</form>
@if ($companies->isEmpty())
  <p class="muted">No companies yet. They appear after the first Master Listing read (Home → Read now).</p>
@else
<table>
  <tr>
    <th>Ref</th><th>Company</th><th>Y/E</th><th>Incorporated</th><th>Email</th><th>Secretary</th>
    <th>Sender</th><th>FS reminder</th><th>AR &amp; BO reminder</th><th>Letters</th><th>ComSec details</th><th>Send test now</th><th>Notes</th>
  </tr>
  @foreach ($companies as $c)
    <tr>
      <td>{{ $c->ref_no }}</td>
      <td><strong>{{ $c->name }}</strong><div class="muted">{{ $c->new_registration_no }} ({{ $c->registration_no }})</div></td>
      <td>{{ $c->year_end ?: '—' }}</td>
      <td>{{ LocalTime::date($c->incorporated_on) }}</td>
      <td>{{ $c->email ?: '—' }}</td>
      <td>{{ $c->secretary_name ?: '—' }}</td>
      <td>{{ $c->sender() }}</td>
      @foreach (['fs' => $c->nextFsReminder(), 'arbo' => $c->nextArReminder()] as $type => $next)
        <td>
          @php($last = $c->latestReminder($type))
          @if ($last)<span class="tag {{ ['sent' => 'ok', 'review' => 'warning', 'failed' => 'error'][$last->status] ?? '' }}">{{ $last->status }} {{ $last->due_on->format('j/n/Y') }}</span><br>@endif
          @if ($c->in_listing && $c->secretary_name && $next)<span class="muted">next {{ LocalTime::date($next) }}</span>@else — @endif
        </td>
      @endforeach
      <td style="white-space:nowrap">
        @if ($c->yearEndMonth())<a href="{{ url("/dashboard/companies/{$c->id}/letters/fs") }}" target="_blank">FS</a> · @endif
        <a href="{{ url("/dashboard/companies/{$c->id}/letters/ar") }}" target="_blank">AR</a> ·
        <a href="{{ url("/dashboard/companies/{$c->id}/letters/bo") }}" target="_blank">BO</a>
      </td>
      <td style="white-space:nowrap">
        <span class="muted">{{ $c->people_count }} people listed</span><br>
        @if ($c->comsec_record)
          <span title="{{ count($c->comsec_record['directors'] ?? []) }} directors, {{ count($c->comsec_record['members'] ?? []) }} member rows">full record {{ LocalTime::at($c->record_read_at) }}</span>
        @else <span class="muted">no full record yet</span>@endif
        <br>
        @if ($job = $reading->get($c->id))
          <span class="muted">{{ $job->status === 'claimed' ? 'reading now…' : 'waiting to be read' }}</span>
        @else
          <form class="inline" method="post" action="{{ url("/dashboard/companies/{$c->id}/read") }}">@csrf<button class="light">Read now</button></form>
        @endif
      </td>
      <td style="white-space:nowrap">
        @if ($c->secretary_name)
          @foreach (['fs' => 'FS', 'arbo' => 'AR & BO'] as $type => $name)
            @continue($type === 'fs' && ! $c->yearEndMonth())
            <form class="inline" method="post" action="{{ url("/dashboard/companies/{$c->id}/test/{$type}") }}"
                  onsubmit="return confirm('Send a test {{ $name }} reminder for this company to {{ config('reminders.test_email') }}?')">
              @csrf<button class="light">{{ $name }}</button>
            </form>
            @if ($t = $c->latestTest($type))
              <div class="muted" title="{{ $t->note }}">{{ $name }} test: <span class="tag {{ ['sent' => 'ok', 'review' => 'warning'][$t->status] ?? '' }}">{{ $t->status }}</span>
                {{ LocalTime::at($t->sent_at ?? $t->updated_at) }}</div>
            @endif
          @endforeach
        @else — @endif
      </td>
      <td>@foreach ($c->issues() as $i)<span class="tag warning">{{ $i }}</span>@endforeach</td>
    </tr>
  @endforeach
</table>
@endif
@endsection
