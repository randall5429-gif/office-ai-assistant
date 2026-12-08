@extends('dashboard.layout')
@section('title', 'WhatsApp')
@section('content')
<h1>WhatsApp</h1>
<p class="muted">Staff send instructions to the assistant's WhatsApp number; it answers exactly as in the test chat. Only the numbers below get answers; anyone else is told once a day that their number is not set up. Setup steps: WHATSAPP.md.</p>

<h2>Setup</h2>
<table>
  @foreach ($setup as $item => $ok)
    <tr><td>{{ $item }}</td><td>@if ($ok)<span class="tag ok">set</span>@else<span class="tag warning">missing in .env</span>@endif</td></tr>
  @endforeach
  <tr><td>Webhook address for Meta</td><td>@if ($webhook)<code>{{ $webhook }}</code>@else<span class="muted">set WHATSAPP_PUBLIC_URL first</span>@endif</td></tr>
</table>

<h2>Staff numbers allowed</h2>
@if ($errors->any())<p class="tag warning">{{ $errors->first() }}</p>@endif
<form class="inline" method="post" action="{{ url('/dashboard/whatsapp/senders') }}">
  @csrf
  <input type="text" name="name" placeholder="Name" style="width:200px" required>
  <input type="text" name="phone" placeholder="012-345 6789 or 60123456789" style="width:220px" required>
  <button>Add</button>
</form>
@if ($senders->isEmpty())
  <p class="muted">No numbers yet: nobody can use the assistant on WhatsApp.</p>
@else
<table>
  <tr><th>Name</th><th>Number</th><th></th></tr>
  @foreach ($senders as $s)
    <tr>
      <td><strong>{{ $s->name }}</strong> @unless ($s->enabled)<span class="tag warning">paused</span>@endunless</td>
      <td>+{{ $s->phone }}</td>
      <td>
        <form class="inline" method="post" action="{{ url('/dashboard/whatsapp/senders/'.$s->id.'/toggle') }}">@csrf<button>{{ $s->enabled ? 'Pause' : 'Allow again' }}</button></form>
        <form class="inline" method="post" action="{{ url('/dashboard/whatsapp/senders/'.$s->id.'/remove') }}" onsubmit="return confirm('Remove {{ $s->name }}?')">@csrf<button>Remove</button></form>
      </td>
    </tr>
  @endforeach
</table>
@endif

@if ($refusals->isNotEmpty())
<h2>Numbers that were refused</h2>
<table>
  <tr><th>Number</th><th>WhatsApp name</th><th>Messages</th><th>Last</th></tr>
  @foreach ($refusals as $r)
    <tr><td>+{{ $r->phone }}</td><td>{{ $r->profile_name }}</td><td>{{ $r->messages }}</td><td>{{ \App\Support\LocalTime::at($r->updated_at) }}</td></tr>
  @endforeach
</table>
@endif

<h2>Recent messages</h2>
@if ($messages->isEmpty())
  <p class="muted">None yet.</p>
@else
<table>
  <tr><th>When</th><th>With</th><th></th><th>Message</th><th>Delivery</th></tr>
  @foreach ($messages as $m)
    <tr>
      <td>{{ \App\Support\LocalTime::at($m->created_at) }}</td>
      <td>{{ $names[$m->conversation->participant] ?? '+'.$m->conversation->participant }}</td>
      <td>{{ $m->direction === 'in' ? '→' : '←' }}</td>
      <td>{{ \Illuminate\Support\Str::limit($m->body, 120) }}@if ($m->document_id || $m->bundle_id) <span class="tag">files</span>@endif</td>
      <td>
        @if ($m->direction === 'out')
          @if ($m->delivery === 'failed')<span class="tag warning">failed</span> <span class="muted">{{ \Illuminate\Support\Str::limit((string) $m->delivery_error, 160) }}</span>
          @else {{ $m->delivery }} @endif
        @endif
      </td>
    </tr>
  @endforeach
</table>
@endif
@endsection
