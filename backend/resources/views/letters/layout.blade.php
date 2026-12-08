<!doctype html>
<html><head><meta charset="utf-8"><title>@yield('title')</title>
<style>
  @page { margin: 1.6cm 2.2cm 2.2cm 2.2cm; }
  body { font-family: Times-Roman, "Times New Roman", serif; font-size: 11pt; line-height: 1.3; color: #000; }
  .letterhead { text-align: center; margin-bottom: 18pt; }
  .letterhead img { height: 62pt; vertical-align: middle; margin-right: 10pt; }
  .letterhead .firm { display: inline-block; vertical-align: middle; text-align: center; }
  .letterhead .name { font-family: Helvetica, Arial, sans-serif; font-weight: bold; font-style: italic; font-size: 20pt; }
  .letterhead .reg { font-family: Helvetica, Arial, sans-serif; font-weight: bold; font-size: 8pt; }
  .letterhead.serif .name { font-family: Times-Roman, "Times New Roman", serif; font-style: normal; font-size: 21pt; }
  .letterhead.serif .reg { font-family: Times-Roman, "Times New Roman", serif; font-size: 12pt; }
  .footer { position: fixed; bottom: -1.5cm; left: 0; right: 0; font-family: Helvetica, Arial, sans-serif; font-size: 7.5pt; text-align: center; }
  .footer table { width: 100%; }
  .footer td { font-size: 7.5pt; }
  p { margin: 0 0 9pt; text-align: justify; }
  .date { margin-bottom: 12pt; }
  .addressee { font-weight: bold; margin-bottom: 12pt; }
  .subject { font-weight: bold; border-bottom: 0.6pt solid #000; padding-bottom: 2pt; margin-bottom: 4pt; }
  .section { margin: 10pt 0 4pt; }
  .section .no { display: inline-block; width: 1.1cm; font-weight: bold; }
  .section .head { font-weight: bold; text-decoration: underline; }
  table.points { margin-left: 1.1cm; width: 93%; border-collapse: collapse; }
  table.points td { vertical-align: top; padding: 0 0 6pt; text-align: justify; }
  table.points td.l { width: 0.7cm; }
  .sign { margin-top: 18pt; }
  .sign .cg { font-weight: bold; margin-top: 12pt; }
  .page-break { page-break-before: always; }
</style></head>
<body>
@if (($firm['address'] ?? null) && empty($noFooter))
<div class="footer">
  <div>{{ $firm['address'] }}</div>
  <table><tr><td style="text-align:left">Tel: {{ $firm['tel'] }}</td><td style="text-align:right">Email: {{ $firm['email'] }}</td></tr></table>
</div>
@endif
<div class="letterhead {{ $firm['style'] ?? '' }}">
  @if (($firm['logo_uri'] ?? null) && empty($noLogo))<img src="{{ $firm['logo_uri'] }}" alt="">@endif
  <div class="firm">
    <div class="name">{{ $firm['name'] }}</div>
    <div class="reg">{{ $firm['registration'] }}</div>
  </div>
</div>
@yield('body')
</body></html>
