@extends('letters.layout', ['noFooter' => true])
@section('title', 'Reminder Letter - Beneficial Ownership')
@section('body')
<style>
  .pageno { text-align: center; font-size: 10pt; margin-top: 10pt; }
  .form td { padding: 1.5pt 0; vertical-align: bottom; font-size: 9.5pt; }
  .form .dots { border-bottom: 0.6pt dotted #000; }
  .criteria { width: 100%; border-collapse: collapse; font-size: 9pt; line-height: 1.2; }
  .criteria td, .criteria th { border: 0.6pt solid #000; padding: 2pt 4pt; vertical-align: top; text-align: left; }
  .criteria th { text-align: center; }
  .box { display: inline-block; width: 8pt; height: 8pt; border: 0.6pt solid #000; margin-right: 6pt; }
  .notes { font-size: 8pt; margin-top: 4pt; line-height: 1.2; }
  /* Room for the logo on page 1: no footer, so a smaller bottom margin, and tighter spacing. */
  @page { margin: 1.4cm 2.2cm 1.2cm 2.2cm; }
  .letterhead { margin-bottom: 12pt; }
  p { margin-bottom: 7pt; }
  .date, .addressee { margin-bottom: 9pt; }
  .sign { margin-top: 10pt; }
</style>
<div class="date">Date : &nbsp;<strong>{{ $date }}</strong></div>
<div class="addressee">
  {{ $member }}<br>Member of {{ $company }}@foreach ($memberAddress as $line)<br>{{ $line }}@endforeach
</div>
<p>Dear Customer,</p>
<div class="subject">Re: {{ $company }} ("Company")</div>
<p>Pursuant to subsection 60C(1) of the CA 2016, as a member of the Company you are required to inform and confirm whether or not you are the beneficial owner of the Company within <strong><u>30 days</u></strong> from the date of this notice.</p>
<p>If you are the beneficial owner of the Company. Please proceed to <strong>RoBO form for BO</strong> for your reply</p>
<p>If you are not the beneficial owner of the Company. You are required to indicate the persons by name and particulars sufficient to enable those persons to be identified as beneficial owner(s) of the Company. Please proceed to <strong>RoBO Form for Others as BO</strong> for your reply</p>
<p>Please be informed that any person who fails to comply with this notice commits an offence under subsection 60C(7) of the CA 2016 and/or provides false or misleading information commits an offence under section <strong>593</strong> of the CA 2016.</p>
<p>It is an offense under S60C(7) of the Companies Act 2016 a company and every officer who contravene S60C(1),(2),(3),(4),(5) or (6) commits an offence.</p>
<table class="points">
  <tr><td class="l">&bull;</td><td>S588 (2) (a) in the case of a person who is an individual, upon conviction, to a fine not exceeding RM 50k or to imprisonment for a term not exceeding 3 years or both.</td></tr>
  <tr><td class="l">&bull;</td><td>S588 (2) (b) in the case of a person other than an individual, to a fine not exceeding RM 50k</td></tr>
</table>
<p>It is an offense under <strong>S593</strong> of the Companies Act 2016 to provide false or misleading information that a person may be liable, upon conviction, the imprisonment for a term not exceeding 10 years or to a fine not exceeding RM 3 million or both.</p>
@include('letters.signature', ['onBehalfOf' => true])
<div class="pageno">Page 1 of 2</div>

<div class="page-break"></div>
<p><strong>1. The beneficial ownership information</strong></p>
<table class="form" style="width:100%">
  <tr><td style="width:30%">(a) Full name</td><td class="dots" colspan="3">:</td></tr>
  <tr><td>(b) Residential address</td><td class="dots" colspan="3">:</td></tr>
  <tr><td></td><td class="dots" colspan="3">&nbsp;</td></tr>
  <tr><td>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Postcode, Town</td><td class="dots" colspan="3">&nbsp;</td></tr>
  <tr><td>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;State</td><td class="dots">&nbsp;</td><td style="width:15%">Country</td><td class="dots">&nbsp;</td></tr>
  <tr><td>(c) Business address, if any</td><td class="dots" colspan="3">:</td></tr>
  <tr><td></td><td class="dots" colspan="3">&nbsp;</td></tr>
  <tr><td>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Postcode, Town</td><td class="dots" colspan="3">&nbsp;</td></tr>
  <tr><td>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;State</td><td class="dots">&nbsp;</td><td>Country</td><td class="dots">&nbsp;</td></tr>
  <tr><td>(d) NRIC/Passport No</td><td class="dots">:</td><td>(k) Gender</td><td class="dots">:</td></tr>
  <tr><td>(e) Date of birth</td><td class="dots">:</td><td>(l) Race</td><td class="dots">:</td></tr>
  <tr><td>(f) Email address</td><td class="dots">:</td><td>(m) Citizenship*</td><td class="dots">:</td></tr>
  <tr><td>(g) Phone No.</td><td class="dots">:</td><td>(n) Nationality</td><td class="dots">:</td></tr>
  <tr><td>(h) Category#</td><td class="dots" colspan="3">:</td></tr>
  <tr><td>(i) Date of becoming a BO</td><td class="dots" colspan="3">:</td></tr>
  <tr><td>(j) Designation/Position in the Company</td><td class="dots" colspan="3">:</td></tr>
</table>

<p style="margin:8pt 0 4pt"><strong>2. Category and criteria of beneficial owner</strong></p>
<table class="criteria">
  <tr><td colspan="2"><strong>Category of beneficial owner</strong><br>
    <span class="box"></span>Direct ownership &nbsp;&nbsp;&nbsp;&nbsp; <span class="box"></span>Direct &amp; Indirect ownership<br>
    <span class="box"></span>Indirect ownership &nbsp;&nbsp; <span class="box"></span>Control by other means</td></tr>
  <tr><th style="width:18%">CATEGORY OF BO</th><th>CRITERIA</th></tr>
  <tr><td><strong>Direct Ownership</strong></td><td>
    <span class="box"></span>Criteria A - Holds directly in not less than 20% of the shares of the company<br>[Please state the percentage: ……………%]<br>
    <span class="box"></span>Criteria B - Holds directly in not less than 20% of the voting shares of the company<br>[Please state the percentage: ……………%]</td></tr>
  <tr><td><strong>Indirect Ownership</strong></td><td>
    <span class="box"></span>Criteria A - Holds indirectly in not less than 20% of the shares of the company<br>[Please state the percentage: ……………%]<br>
    <span class="box"></span>Criteria B - Holds indirectly in not less than 20% of the voting shares of the company<br>[Please state the percentage: ……………%]</td></tr>
  <tr><td><strong>Direct &amp; Indirect Ownership</strong></td><td>
    <span class="box"></span>Criteria A - Holds directly or indirectly in not less than 20% of the shares of the company<br>[Please state the percentage of Direct……………% &amp; Indirect……………%]<br>
    <span class="box"></span>Criteria B - Holds directly or indirectly in not less than 20% of the voting shares of the company<br>[Please state the percentage of Direct……………% &amp; Indirect……………%]</td></tr>
  <tr><td><strong>Control by other means</strong></td><td>
    <span class="box"></span>Criteria C - Has the right to exercise ultimate effective control whether formal or informal over the company or the directors or the management of the company<br>
    <span class="box"></span>Criteria D - Has the right or power to directly or indirectly appoint or remove a director(s) who holds the majority of the voting rights at the meeting of directors<br>
    <span class="box"></span>Criteria E - Is a member of the company and, under an agreement with another member of the company, controls alone a majority of the voting rights in the company<br>
    <span class="box"></span>Criteria F - Has less than 20% of shares or voting shares but exercises significant control or influence over the company</td></tr>
</table>
<div class="notes">
  Note:<br>
  (a) An individual can be a beneficial owner under any one of the Criteria or a combination of any of the Criteria.<br>
  (b) You may attach illustration of ownership/control, if any.<br>
  # &nbsp;Category &nbsp;: Individual, Executor, Administrator on behalf of deceased, Administrator on behalf of bankrupt person, Trustee, Agency, Others<br>
  * &nbsp;Citizenship : Malaysian, Non-Malaysian, Permanent Resident
</div>
<div class="pageno">Page 2 of 2</div>
@endsection
