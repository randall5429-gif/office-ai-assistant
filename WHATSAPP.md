# WhatsApp setup

How the assistant's WhatsApp number is set up (D-007, D-031). Staff message the number; the assistant answers exactly as in the test chat, with documents as PDF and Word files. Only staff numbers listed on **Dashboard → WhatsApp** get answers.

The first number is a **test number** (user, 2026-10-19). Another number or Meta account later only means new values in `.env` (part C) and the webhook set up again (part D); no code changes.

Keep every key and token on the AI PC, in the backend folder's `.env`. Never send them by WhatsApp, email or chat.

## A. The public address (ngrok), on the AI PC

WhatsApp delivers messages to a fixed HTTPS address. ngrok gives one for free and reaches the AI PC through an outbound connection, so no router port is opened. Only the WhatsApp webhook, signed download links and the privacy policy page can be reached through it; the dashboard and test chat stay on the AI PC only.

1. Sign up at **ngrok.com** (free plan).
2. In the ngrok dashboard, open **Domains** and claim the **free static domain**, e.g. `something.ngrok-free.app`.
3. Download ngrok for Windows and put `ngrok.exe` in **`C:\ngrok\`**.
4. In a Command Prompt, run this once, with the authtoken shown in the ngrok dashboard:
   `C:\ngrok\ngrok.exe config add-authtoken <your authtoken>`
5. In `.env`, add the address with `https://`:
   `WHATSAPP_PUBLIC_URL=https://something.ngrok-free.app`
6. Restart `start-backend.cmd`. A window **"Office AI - WhatsApp tunnel"** opens and shows the session as online.

## B. Meta: business portfolio, app and number

You need the phone with the new SIM nearby, for the SMS code. A number registered here can no longer be used in the WhatsApp app.

1. **Business portfolio:** at **business.facebook.com**, create one for the firm (firm name, your name, a work email).
2. **App:** at **developers.facebook.com** → My Apps → **Create app**.
   - Use case: connect with customers through WhatsApp (app type Business).
   - Link it to the business portfolio from step 1.
3. **The number:** in the app, open **WhatsApp → API Setup** → **Add phone number**.
   - Profile: the display name (e.g. "Office Assistant") and category.
   - Enter the SIM's number and verify it with the SMS code.
4. **Payment method:** in **WhatsApp Manager**, add one. Replies to staff within 24 hours of their message are service conversations; Meta lists what is free.

## C. The keys, into `.env` on the AI PC

| `.env` line | Where it comes from |
| --- | --- |
| `WHATSAPP_PHONE_NUMBER_ID=` | App → WhatsApp → API Setup → **Phone number ID** (of the new number, not the test number Meta provides) |
| `WHATSAPP_TOKEN=` | A **permanent** token, made as below. The 24-hour token on the API Setup page stops working. |
| `WHATSAPP_APP_SECRET=` | App → App settings → Basic → **App Secret** → Show |
| `WHATSAPP_VERIFY_TOKEN=` | Any long random text you make up, e.g. 30 letters and digits. It is typed again in part D. |

**To make the permanent token:**
1. Go to business.facebook.com → Settings → Users → **System users** → Add.
2. Give it a name and the Admin role.
3. **Assign assets:** the app (full control) and the WhatsApp account (full control).
4. **Generate token:**
   - App: this app.
   - Expiry: **Never**.
   - Permissions: `whatsapp_business_messaging` and `whatsapp_business_management`.
5. Copy the token into `.env` straight away; Meta shows it only once.

Then restart `start-backend.cmd`, so the backend reads the new values.

## D. The webhook, in the Meta app

1. Open **Dashboard → WhatsApp** on the AI PC. Every setup line should say "set", and it shows the webhook address, e.g. `https://something.ngrok-free.app/api/webhooks/whatsapp`.
2. In the app: **WhatsApp → Configuration → Webhook → Edit**.
   - Callback URL: that address.
   - Verify token: the same text as `WHATSAPP_VERIFY_TOKEN`.
   - Press **Verify and save**. Meta checks it straight away, so the backend and tunnel must be running.
3. Under **Webhook fields**, subscribe to **messages**.
4. If messages still do not arrive, switch the app to **Live** (App Mode at the top of the app). Meta asks for a privacy policy URL: use the backend's own page, the public address followed by `/privacy` (e.g. `https://something.ngrok-free.app/privacy`). It names Example Management PLT and says what the assistant keeps.

5. If Meta's **Test** button on the messages field reaches the backend (a `POST ... 200` line in the tunnel window) but a real message does not, link the WhatsApp account to the app. In a Command Prompt in the backend folder:
   `C:\php\php.exe artisan whatsapp:subscribe <Messaging account ID>`
   The ID is in Business settings → Accounts → **Messaging accounts** → the account ("ID:" under its name). It is not the WhatsApp account's ID: Meta answers that one with "This API is not supported for this WhatsApp Business Account". The system user must have the Messaging account assigned with full control.
   It checks the token and the number, links the account, and prints no key.

## E. Staff numbers and the first message

1. **Dashboard → WhatsApp → Staff numbers allowed:** add each staff member's name and number. `012-345 6789` is stored as `60123456789`.
2. From a staff phone, message the new number, e.g. "hi". It shows as read with "typing…", and the assistant replies.
3. Dashboard → WhatsApp → **Recent messages** shows what came in and went out, and whether delivery failed.
4. A number that is not on the list is told once a day that it is not set up. It appears under **Numbers that were refused**, so you can add it if it should be allowed.

## How it behaves

- **The same assistant as the test chat:** the same tools, documents, forms and final copies. Each staff number has its own conversation.
- **What staff can send:** text, photos, PDFs and Word files (.docx, .doc) up to 20 MB. Voice notes, videos and stickers get a short note saying what it can read.
- **Documents:**
  - A single document comes as its PDF, with the message as caption, followed by its Word file.
  - A set comes as one combined PDF, plus a **download link** for the zip of Word files, valid for 7 days, because WhatsApp does not carry zip files.
- **The 24-hour window:** WhatsApp lets the assistant reply freely only within 24 hours of the staff member's last message. A long form run that ends later than that cannot deliver its result. The failure shows on Dashboard → WhatsApp; send any message to the assistant and ask again.
- **When the AI PC or the tunnel is off:** messages wait at Meta and are retried for a while, but the assistant cannot answer until the backend and tunnel are running again.
