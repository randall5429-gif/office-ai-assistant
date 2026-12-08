@extends('dashboard.layout')
@section('title', 'Letters')
@section('content')
<h1>Letters the assistant can draft <span class="muted" style="font-weight:normal">({{ count($matters) }} matters)</span></h1>
<p class="muted">Ask in the chat in your own words, e.g. "ABC close Public Bank account" or "maju sell car to a person, do reso". The assistant looks the company up in ComSec, asks for anything missing, and sends the documents as Word and PDF drafts. These are the office's usual wording; it adapts them to the facts, so it can also combine matters or write something close to one of them.</p>
<p><a href="/dashboard/sop">Download the procedure (SOP) as a Word file</a>: the steps, the numbered menu staff get by sending "menu", and every matter below.</p>
<p class="filters">
  <input type="search" id="find" placeholder="Search, e.g. bank, director, shares" style="width:320px" oninput="filterLetters(this.value)">
</p>
<table id="letters">
  <tr><th style="width:24%">Matter</th><th>Documents</th><th style="width:30%">What the assistant needs</th></tr>
  @foreach ($matters as $m)
    <tr data-text="{{ strtolower($m['title'].' '.$m['summary'].' '.implode(' ', $m['aliases'])) }}">
      <td>
        <strong>{{ $m['title'] }}</strong>
        <div class="muted">{{ $m['summary'] }}</div>
        @if ($m['aliases'])<div class="muted" style="margin-top:4px">Ask with: {{ implode(', ', array_slice($m['aliases'], 0, 5)) }}</div>@endif
      </td>
      <td>
        <ul style="margin:0; padding-left:18px">
          @foreach ($m['documents'] as $d)
            <li>{{ $d['text'] }} @unless ($d['drafted'])<span class="tag warning">form, not yet</span>@endunless</li>
          @endforeach
        </ul>
      </td>
      <td>
        <ul style="margin:0; padding-left:18px" class="muted">
          @foreach ($m['needs'] as $n)<li>{{ preg_replace(['/^Stored copy( or staff)?:/', '/^Staff( \(or [^)]*\))?:/'], ['From ComSec:', 'From you$1:'], $n) }}</li>@endforeach
        </ul>
      </td>
    </tr>
  @endforeach
</table>
<script>
  function filterLetters(q) {
    q = q.trim().toLowerCase();
    document.querySelectorAll('#letters tr[data-text]').forEach(function (row) {
      row.style.display = !q || row.dataset.text.indexOf(q) !== -1 || row.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
    });
  }
</script>
@endsection
