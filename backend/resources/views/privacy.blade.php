<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Privacy policy - {{ $firm['name'] }}</title>
<style>
body { font-family: Arial, sans-serif; max-width: 42rem; margin: 2rem auto; padding: 0 1rem; line-height: 1.5; color: #222; }
h1 { font-size: 1.4rem; } h2 { font-size: 1.05rem; margin-top: 1.5rem; }
</style>
</head>
<body>
<h1>Privacy policy: office assistant on WhatsApp</h1>
<p><strong>{{ $firm['name'] }}</strong> ({{ $firm['registration'] }})</p>

<h2>What this is</h2>
<p>This WhatsApp number is an internal assistant for the firm's own staff. It answers only phone numbers the firm has approved. It is not a public service, and it does not send marketing messages.</p>

<h2>What we keep</h2>
<p>From approved staff numbers we keep the phone number, the messages and files sent to the assistant, and the documents it prepares in reply. From any other number we keep only the number, its WhatsApp profile name, how many messages it sent and when. The message itself is not kept, and the sender is told that the number cannot use the assistant.</p>

<h2>How it is used</h2>
<p>The information is used only to do the firm's company-secretarial work: to answer staff questions and to prepare documents. It is not sold or used for advertising.</p>

<h2>Where it is kept and who handles it</h2>
<p>Messages and documents are kept on the firm's own computer in its office. Messages travel through WhatsApp (Meta), and are sent to Anthropic's Claude service to write the replies. Nobody else receives them.</p>

<h2>How long it is kept</h2>
<p>For as long as the firm needs it for its work and its legal record-keeping duties.</p>

<h2>Your choices</h2>
<p>To ask what we hold about you, or to have it corrected or deleted, contact us:</p>
<p>{{ $firm['address'] }}<br>Tel: {{ $firm['tel'] }}<br>Email: {{ $firm['email'] }}</p>

<p><small>Last updated: 10 November 2026</small></p>
</body>
</html>
