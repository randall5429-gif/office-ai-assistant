@extends('dashboard.layout')
@section('title', 'Letters sent')
@use('App\Support\LocalTime')
@section('content')
<h1>Letters sent <span class="muted" style="font-weight:normal">({{ $open }} not done, {{ $total }} in all)</span></h1>
<p class="muted">A set is logged here when the assistant issues its final copies, with that day as the date sent. Mark it done when it is settled, here or by telling the assistant (e.g. "#12 done"). Until then the chat reminds staff once a day.</p>
<form class="filters" method="get">
  <input type="text" name="q" value="{{ $search }}" placeholder="Company or letter">
  <select name="show">
    <option value="open" @selected($show === 'open')>Not done</option>
    <option value="all" @selected($show === 'all')>All</option>
  </select>
  <button>Filter</button>
  <a href="{{ url('/dashboard/sent') }}">Clear</a>
</form>
@if ($letters->isEmpty())
  <p class="muted">{{ $total === 0 ? 'Nothing logged yet. Ask the assistant for the final copies of a set and it appears here.' : 'Nothing matches.' }}</p>
@else
<table>
  <tr><th>No.</th><th>Company</th><th>Letter</th><th>Sent</th><th>Status</th><th></th></tr>
  @php($last = null)
  @foreach ($letters as $l)
    <tr>
      <td>#{{ $l->id }}</td>
      <td>@if ($l->company_name !== $last)<strong>{{ $l->company_name }}</strong>@endif</td>
      <td>
        <strong>{{ $l->matter }}</strong>
        <div class="muted">{{ implode(' · ', $l->documents) }}</div>
        @if ($l->note)<div class="muted">Note: {{ $l->note }}</div>@endif
      </td>
      <td>{{ LocalTime::date($l->sent_on) }}</td>
      <td>
        @if ($l->done_on)
          <span class="tag ok">done {{ LocalTime::date($l->done_on) }}</span> <span class="muted">{{ $l->done_via }}</span>
        @else
          @php($days = (int) $l->sent_on->diffInDays($today))
          <span class="tag {{ $days >= 14 ? 'error' : ($days >= 7 ? 'warning' : '') }}">not done · {{ $days }} {{ $days === 1 ? 'day' : 'days' }}</span>
        @endif
      </td>
      <td>
        @if ($l->done_on)
          <form class="inline" method="post" action="{{ url('/dashboard/sent/'.$l->id.'/reopen') }}">@csrf<button class="light">Not done</button></form>
        @else
          <form class="inline" method="post" action="{{ url('/dashboard/sent/'.$l->id.'/done') }}">
            @csrf
            <input type="date" name="done_on" value="{{ $today->format('Y-m-d') }}" max="{{ $today->format('Y-m-d') }}">
            <button>Mark done</button>
          </form>
        @endif
      </td>
    </tr>
    @php($last = $l->company_name)
  @endforeach
</table>
<div class="pager">{{ $letters->links() }}</div>
@endif
@endsection
