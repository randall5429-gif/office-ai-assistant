@extends('letters.layout')
@section('title', 'Reminder Letter - Annual Return')
@section('body')
<div class="date">Date : &nbsp;<strong>{{ $date }}</strong></div>
<p>Board of Director</p>
<div class="addressee">
  {{ $company }}<br>{{ $registration }}@foreach ($address as $line)<br>{{ $line }}@endforeach
</div>
<p>Dear Customer,</p>
<div class="subject">COMPLIANCE TO THE COMPANIES ACT, 2016, SECTION 68<br>{{ $company }}</div>
<p>Refer to the abovementioned, we would like to inform that the company are required to submit the Annual Return for the year <strong>{{ $year }}</strong> to Registrar <strong>not later than {{ $due }}</strong></p>
<p>We would like to highlight that :</p>

<div class="section"><span class="no">(1)</span><span class="head">Pursuant to 2016 Companies Act, Section 68, a company shall :</span></div>
<table class="points">
  <tr><td class="l">a.</td><td>Lodge with the Registrar an annual return for each calendar year not later than thirty days from the anniversary of its incorporation date.</td></tr>
  <tr><td class="l">b.</td><td>The company and every officer who contravene this section commit an offence and shall, on conviction, be liable to a <strong>fine not exceeding fifty thousand ringgit (RM50,000.00)</strong> and, in the case of a continuing offence, to a further <strong>fine not exceeding one thousand ringgit (RM1,000.00)</strong> for each day during which the offence continues after conviction.</td></tr>
</table>

<p style="margin-top:14pt">Your immediate attention to the above matter is greatly appreciated, please do not hesitate to contact us for further clarification.</p>
<p style="margin-top:24pt">Thank you.</p>
@include('letters.signature')
@endsection
