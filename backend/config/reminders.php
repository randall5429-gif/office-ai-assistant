<?php

return [
    // REMINDERS.md §6: until switched off, every reminder is sent from and to the test
    // address only, and every company's letters use the Firm A letterhead.
    'test_mode' => (bool) env('REMINDERS_TEST_MODE', true),
    'test_email' => env('REMINDERS_TEST_EMAIL', 'reminders-test@example.com'),

    // The mailer for reminders (config/mail.php): "gmail" sends through Gmail's SMTP with
    // the account and App Password in .env (MAIL_USERNAME, MAIL_PASSWORD).
    'mailer' => env('REMINDERS_MAILER', 'gmail'),

    // Reminders are sent between these office times (planning runs at any hour).
    'send_from' => env('REMINDERS_SEND_FROM', '09:00'),
    'send_until' => env('REMINDERS_SEND_UNTIL', '18:00'),

    // At most this many emails a day (Gmail allows about 500).
    'daily_cap' => (int) env('REMINDERS_DAILY_CAP', 100),

    // The firms that send reminders (REMINDERS.md §5): Ref No K-, L- or W- → Firm B,
    // everything else → Firm A. Letterhead details as on the office's own letters.
    // `logo` is a PNG under resources/letterheads/ (optional: without it the name is shown
    // on its own, as on the office's BO letter).
    'firms' => [
        'Firm A' => [
            'name' => 'Example Management PLT',
            'registration' => '201401000001 (LLP0000001-LGN)',
            'address' => 'Lot 1, Jalan Contoh, 88000 Kota Kinabalu, Sabah.',
            'tel' => '088-000000',
            'email' => 'firm-a@example.com',
            'logo' => 'firm-a.png',
            'style' => 'sans-italic',   // as on Firm A's own letters
        ],
        'Firm B' => [
            // From SAMPLE SERVICES SDN. BHD.'s own record in ComSec and ComSec's Firm B
            // reminder-letter header (office screenshots).
            'name' => 'Sample Services Sdn. Bhd.',
            'registration' => '201901000002 (1000002-H)',
            'address' => 'Lot 2, Jalan Contoh, 88000 Kota Kinabalu, Sabah.',
            'tel' => '088-000000',
            'email' => 'firm-b@example.com',
            'logo' => 'firm-b.png',
            'style' => 'serif',         // bold serif, as in that header
        ],
    ],
];
