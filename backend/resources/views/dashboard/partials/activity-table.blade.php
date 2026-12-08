@use('App\Support\LocalTime')
@if ($activities->isEmpty())
  <p class="muted">Nothing yet.</p>
@else
<table>
  <tr><th style="width:150px">When</th><th style="width:160px">What</th><th>Details</th></tr>
  @foreach ($activities as $a)
    <tr>
      <td>{{ LocalTime::at($a->occurred_at) }}</td>
      <td><span class="tag {{ $a->outcome }}">{{ $a->kindLabel() }}</span></td>
      <td>
        @if ($a->subject)<strong>{{ $a->subject }}</strong> · @endif{{ $a->summary }}
        @if ($a->kind === 'listing.sync' && $a->details)
          @foreach (['new' => 'New', 'no_longer_listed' => 'No longer listed'] as $key => $label)
            @if (! empty($a->details[$key]) && count($a->details[$key]) <= 30)
              <div class="muted">{{ $label }}: {{ implode(', ', $a->details[$key]) }}</div>
            @endif
          @endforeach
          @if (! empty($a->details['changed']) && count($a->details['changed']) <= 30)
            <div class="muted">Changed:
              @foreach ($a->details['changed'] as $name => $fields){{ $name }} ({{ implode(', ', $fields) }})@if (! $loop->last); @endif @endforeach
            </div>
          @endif
        @endif
      </td>
    </tr>
  @endforeach
</table>
@endif
