@extends('dashboard.layout')
@section('title', 'Secretaries')
@section('content')
<h1>Secretaries</h1>
<p class="muted">Reminders are CC'd to each company's secretary at the email below; drafted documents show the MIA and practising certificate numbers. Names come from ComSec's Master Listing; add or correct the details here.</p>
@if ($secretaries->isEmpty())
  <p class="muted">No secretaries yet. They appear after the first Master Listing read.</p>
@else
<table>
  <tr><th>Secretary</th><th>Companies</th><th>Email · MIA no. · Practising certificate no.</th></tr>
  @foreach ($secretaries as $s)
    <tr>
      <td><strong>{{ $s->name }}</strong></td>
      <td>{{ $s->companies_count }}</td>
      <td>
        <form class="inline" method="post" action="{{ url('/dashboard/secretaries/'.$s->id) }}">
          @csrf
          <input type="email" name="email" value="{{ $s->email }}" placeholder="name@example.com" style="width:240px">
          <input type="text" name="mia_no" value="{{ $s->mia_no }}" placeholder="MIA no." style="width:110px">
          <input type="text" name="practising_certificate_no" value="{{ $s->practising_certificate_no }}" placeholder="Practising cert. no." style="width:150px">
          <button>Save</button>
        </form>
        @if (! $s->email)<span class="tag warning">no email</span>@endif
      </td>
    </tr>
  @endforeach
</table>
@endif
@endsection
