<?php

/*
 * WhatsApp Business Platform, Cloud API (D-007, D-031). Every value is in the AI PC's .env,
 * so another number or Meta account later needs no code change.
 */
return [
    // From the Meta app: WhatsApp → API Setup → "Phone number ID".
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    // A permanent System User access token with whatsapp_business_messaging (never a temporary one).
    'token' => env('WHATSAPP_TOKEN'),
    // The Meta app's App Secret (App settings → Basic): checks that a webhook call is from Meta.
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    // Any long random text, typed both here and in the Meta webhook settings.
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    // The public HTTPS address of the tunnel, e.g. https://office-ai.ngrok-free.app
    'public_url' => rtrim((string) env('WHATSAPP_PUBLIC_URL', ''), '/'),
    'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com/v23.0'),
    // Download links (the zip of a set's Word files) stay valid this long.
    'link_days' => 7,
    // WhatsApp's limit for one text message.
    'max_text' => 4096,
    // Files staff may send (as in the mock chat).
    'max_file_mb' => 20,
];
