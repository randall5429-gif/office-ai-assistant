<div class="sign">
  <p>Yours faithfully,</p>
  <div class="cg">Computer generated document.<br>Need not to bear any signature</div>
  <div>.....................................................................</div>
  <div><strong>{{ $signatory }}</strong></div>
  @isset($onBehalfOf)
    <p style="margin-top:12pt">For and on behalf of<br>{{ $company }}<br>{{ $registration }}</p>
  @endisset
</div>
