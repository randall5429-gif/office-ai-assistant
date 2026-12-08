@extends('dashboard.layout')
@section('title', 'Activity')
@section('content')
<h1>Activity</h1>
<form class="filters" method="get">
  <select name="kind">
    <option value="">All kinds</option>
    @foreach ($kinds as $key => $label)
      <option value="{{ $key }}" @selected(request('kind') === $key)>{{ $label }}</option>
    @endforeach
  </select>
  <input type="text" name="q" value="{{ request('q') }}" placeholder="Company or text">
  <label class="muted">From <input type="date" name="from" value="{{ request('from') }}"></label>
  <label class="muted">To <input type="date" name="to" value="{{ request('to') }}"></label>
  <button>Filter</button>
  <a href="{{ url('/dashboard/activity') }}">Clear</a>
</form>
@include('dashboard.partials.activity-table', ['activities' => $activities])
@if ($activities->hasPages())
  <div class="pager">
    @if (! $activities->onFirstPage())<a href="{{ $activities->previousPageUrl() }}">← Newer</a>@endif
    <span class="muted">Page {{ $activities->currentPage() }} of {{ $activities->lastPage() }}</span>
    @if ($activities->hasMorePages())<a href="{{ $activities->nextPageUrl() }}">Older →</a>@endif
  </div>
@endif
@endsection
