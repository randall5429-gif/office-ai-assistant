@extends('letters.layout')
@section('title', 'Reminder Letter - Financial Statement')
@section('body')
<div class="date">Date : &nbsp;<strong>{{ $date }}</strong></div>
<p>Board of Director</p>
<div class="addressee">
  {{ $company }}<br>{{ $registration }}@foreach ($address as $line)<br>{{ $line }}@endforeach
</div>
<p>Dear Customer,</p>
<div class="subject">COMPLIANCE TO THE COMPANIES ACT, 2016, SECTION 248(1), SECTION 258 AND SECTION 259<br>{{ $company }}</div>
<p>Refer to the abovementioned, we would like to inform that you / Company are required to prepare and submit the financial statements ended <strong>{{ $yearEnd }}</strong> to Registrar <strong>not later than {{ $due }}</strong></p>
<p>We would like to highlight that :</p>

<div class="section"><span class="no">(1)</span><span class="head">Pursuant to 2016 Companies Act, Section 248(1), the director of every company shall:</span></div>
<table class="points">
  <tr><td class="l">a.</td><td>Prepare financial statements within eighteen months from the date of its incorporation; and subsequently, within six months of its financial year end.</td></tr>
  <tr><td class="l">b.</td><td>The financial statements shall be duly audited before the financial statements are sent to every member under section 257.</td></tr>
  <tr><td class="l">c.</td><td>Any director of the company who contravenes this section commits an offence and shall, on conviction, be liable to a <strong>fine not exceeding five hundred thousand ringgit (RM500,000.00) or imprisonment for a term not exceeding one year or both.</strong></td></tr>
</table>

<div class="section"><span class="no">(2)</span><span class="head">Pursuant to 2016 Companies Act, Section 258, the director of every company shall:</span></div>
<table class="points">
  <tr><td class="l">a.</td><td>Circulate the financial statements and reports within six months of its financial year end.</td></tr>
  <tr><td class="l">b.</td><td>The company and every officer who contravene this section commit an offence and shall, on conviction, be liable to a <strong>fine not exceeding fifty thousand ringgit (RM50,000.00)</strong> and, in the case of a continuing offence, to a further <strong>fine not exceeding five hundred ringgit (RM500.00)</strong> for each day during which the offence continues after conviction.</td></tr>
</table>

<div class="section"><span class="no">(3)</span><span class="head">Pursuant to 2016 Companies Act, Section 259, a company shall :</span></div>
<table class="points">
  <tr><td class="l">a.</td><td>Lodge with the Registrar for each financial year the financial statements and reports required under this Act within thirty days from the financial statements and reports are circulated to its members under section 258;</td></tr>
  <tr><td class="l">b.</td><td>Every officer who contravenes this section commits an offence and shall, on conviction, be liable to a <strong>fine not exceeding fifty thousand ringgit (RM50,000.00)</strong> and, in the case of a continuing offence, to a further <strong>fine not exceeding one thousand ringgit (RM1,000.00)</strong> for each day during which the offence continues after conviction.</td></tr>
</table>

<p style="margin-top:14pt">Your immediate attention to the above matter is greatly appreciated, please do not hesitate to contact us for further clarification.</p>
<p>Thank you.</p>
@include('letters.signature')
@endsection
