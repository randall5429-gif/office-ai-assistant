<?php

namespace Database\Seeders;

use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentBundle;
use App\Models\FormRun;
use App\Models\FormTemplate;
use App\Models\ListingSync;
use App\Models\Reminder;
use App\Models\Secretary;
use App\Models\SentLetter;
use App\Models\Setting;
use App\Models\Worker;
use Illuminate\Database\Seeder;

/**
 * Invented companies, reminders, letters and a chat, for trying the dashboard and the chat
 * without ComSec (and for the README's screenshots). Every name and number is made up.
 *
 *   php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([['TAN DUMMY', 'tan@example.test', 'MIA 00001'], ['LIM CONTOH', 'lim@example.test', 'MIA 00002']] as [$name, $email, $mia]) {
            Secretary::create(['name' => $name, 'email' => $email, 'mia_no' => $mia, 'practising_certificate_no' => 'PC-'.substr($mia, -5)]);
        }

        $companies = [];
        foreach ([
            ['A001', 'CONTOH TEST SDN. BHD.', 'Dec-2025', 'TAN DUMMY'],
            ['A002', 'DUMMY TRADING SDN. BHD.', 'Jun-2025', 'TAN DUMMY'],
            ['A003', 'SAMPLE PARTNERS PLT', 'Mar-2026', 'LIM CONTOH'],
            ['A004', 'MAJU JAYA TEST SDN. BHD.', 'Sep-2025', 'LIM CONTOH'],
            ['K-B001', 'BINAAN CONTOH SDN. BHD.', 'Dec-2025', 'TAN DUMMY'],
            ['K-B002', 'LADANG UJIAN SDN. BHD.', 'Jun-2025', 'LIM CONTOH'],
            ['A005', 'KEDAI DEMO SDN. BHD.', 'Dec-2025', 'TAN DUMMY'],
            ['A006', 'TEKNOLOGI RINTIS TEST SDN. BHD.', 'Mar-2026', 'LIM CONTOH'],
        ] as $i => [$ref, $name, $ye, $sec]) {
            $no = sprintf('2020010000%02d', $i + 1);
            $companies[$ref] = Company::create([
                'ref_no' => $ref, 'name' => $name, 'new_registration_no' => $no, 'registration_no' => sprintf('1000%02d-A', $i + 1),
                'year_end' => $ye, 'incorporated_on' => '2020-01-'.sprintf('%02d', $i + 2), 'email' => 'accounts@'.strtolower(strtok($name, ' ')).'.test',
                'secretary_name' => $sec, 'registered_address' => "Lot ".($i + 1).", Jalan Contoh,\n88000 Kota Kinabalu, Sabah",
                'type_of_shares' => 'Ordinary', 'details_of_shares' => 'Cash', 'in_listing' => true,
                'first_seen_at' => now()->subWeeks(6), 'last_seen_at' => now()->subHours(3),
                'comsec_record' => ['company' => ['name' => $name]], 'record_read_at' => now()->subHours(3),
            ]);
        }

        Worker::create(['name' => 'ai-pc', 'token_hash' => hash('sha256', 'demo'), 'enabled' => true, 'version' => '0.13.1',
            'last_status' => ['comsec' => ['state' => 'closed']], 'last_seen_at' => now()->subHours(2)]);
        ListingSync::create(['reason' => 'schedule', 'status' => ListingSync::SUCCEEDED, 'record_count' => count($companies),
            'added' => 0, 'changed' => 1, 'removed' => 0, 'finished_at' => now()->subHours(3)]);
        Setting::put('comsec.mirror.status', ['refreshed_at' => now()->subHours(3)->toIso8601String(), 'tables' => 212, 'rows' => 184_532, 'seconds' => 48]);
        Setting::put('people.read_at', now()->subHours(3)->toIso8601String());

        foreach ([
            ['A001', Reminder::FS, Reminder::SENT, -5],
            ['A002', Reminder::ARBO, Reminder::SENT, -3],
            ['K-B001', Reminder::FS, Reminder::APPROVED, 2],
            ['A004', Reminder::ARBO, Reminder::REVIEW, 4],
            ['A005', Reminder::FS, Reminder::SCHEDULED, 9],
        ] as [$ref, $type, $status, $days]) {
            Reminder::create(['company_id' => $companies[$ref]->id, 'type' => $type, 'due_on' => now()->addDays($days)->format('Y-m-d'),
                'status' => $status, 'sent_at' => $status === Reminder::SENT ? now()->addDays($days) : null,
                'note' => $status === Reminder::REVIEW ? 'A member has no email address in ComSec.' : null]);
        }

        foreach ([
            [-8, 'A001', 'Closure of bank account', ["Directors' Resolution", 'Letter to the Bank'], -2],
            [-6, 'A002', 'Change of company secretary', ['Memo output', 'Letter of appointment', "Directors' Resolution", 'Extract'], null],
            [-4, 'K-B001', 'Disposal of motor vehicle', ["Directors' Resolution", 'Letter to JPJ'], null],
            [-1, 'A003', 'Adoption of accounts', ["Directors' Resolution", "Members' Resolution", 'Acknowledgement receipt'], null],
            [0, 'A006', 'Dividend', ["Directors' Resolution", 'Dividend voucher'], null],
        ] as [$sent, $ref, $matter, $docs, $done]) {
            SentLetter::create(['company_id' => $companies[$ref]->id, 'company_name' => $companies[$ref]->name, 'matter' => $matter,
                'documents' => $docs, 'sent_on' => SentLetter::today()->addDays($sent),
                'done_on' => $done === null ? null : SentLetter::today()->addDays($done), 'done_via' => $done === null ? null : 'chat']);
        }

        FormTemplate::create(['name' => 'PD 11', 'title' => 'PD 11 notice', 'forms' => [['file_name' => 'Notice PD 11'], ['file_name' => 'Cover letter PD 11']], 'used' => 3, 'last_used_at' => now()->subDays(2)]);

        foreach ([
            [-50, 'listing.sync', 'Master Listing read: 8 companies, no changes', null],
            [-48, 'comsec.scan', "Company scan from ComSec's database: 8 companies", null],
            [-30, 'reminder', 'FS reminder sent (test mode)', 'A001'],
            [-20, 'document', 'Issued final "Directors\' Resolution - CONTOH TEST SDN. BHD"', 'A001'],
            [-12, 'document', 'Filled "PD 11 notice" for 8 companies', null],
            [-5, 'document', 'Logged as sent to the client: "Dividend"', 'A006'],
        ] as [$minutes, $kind, $summary, $ref]) {
            Activity::create(['occurred_at' => now()->addMinutes($minutes), 'kind' => $kind, 'summary' => $summary, 'outcome' => Activity::OK,
                'company_id' => $ref ? $companies[$ref]->id : null, 'subject' => $ref ? $companies[$ref]->name : null]);
        }

        $chat = Conversation::create(['channel' => 'mock', 'participant' => 'mock-user']);
        $in = fn (string $text, int $min) => $chat->messages()->create(['direction' => ChatMessage::IN, 'body' => $text, 'processed_at' => now(), 'created_at' => now()->addMinutes($min)]);
        $out = fn (string $text, int $min, array $extra = []) => $chat->messages()->create(['direction' => ChatMessage::OUT, 'body' => $text, 'processed_at' => now(), 'created_at' => now()->addMinutes($min)] + $extra);

        $in('Close the Public Bank current account for Contoh Test', -9);
        $out("Which signatories should the letter to the bank name? ComSec lists two directors for *CONTOH TEST SDN. BHD.*: ALI BIN TEST and SITI BINTI CONTOH.\n\nAlso, do you have the account number?", -9);
        $in('Both directors. Account 1234567890', -7);
        $bundle = DocumentBundle::create(['conversation_id' => $chat->id, 'title' => 'Closure of bank account - CONTOH TEST SDN. BHD', 'file_name' => 'Closure of bank account', 'pages' => 3, 'pdf_path' => '', 'zip_path' => '']);
        foreach (["Directors' Resolution", 'Letter to the Bank', 'Memo output'] as $title) {
            Document::create(['conversation_id' => $chat->id, 'bundle_id' => $bundle->id, 'title' => $title.' - CONTOH TEST SDN. BHD', 'file_name' => $title,
                'spec' => ['company' => 'CONTOH TEST SDN. BHD.', 'set' => 'Closure of bank account'], 'unresolved' => [], 'pages' => 1, 'docx_path' => '', 'pdf_path' => '']);
        }
        $out("📦 *Closure of bank account - CONTOH TEST SDN. BHD* (3 documents, draft, 3 pages)\n\nThe directors' resolution, the letter to Public Bank and the memo output. Both directors sign the resolution and the letter. Tell me what to correct, or ask for the final copies.", -6, ['bundle_id' => $bundle->id]);
        $in('Final copies please', -4);
        $out("Final copies sent in three sets (Secretary File, Client's Copy, Minutes Copy), and saved in the company's Google Drive folder.\n\nLogged as sent today (#6). Tell me when it is done.", -4);
        $in('fill PD 11 for cash ordinary companies', -2);
        $out("Filling the saved *PD 11* form for 8 companies (Ordinary shares, Cash). You can follow its progress below the chat; the forms arrive in two sets: complete, and needing details.", -2);

        $run = FormRun::create(['conversation_id' => $chat->id, 'title' => 'PD 11 notice', 'forms' => [], 'company_ids' => collect($companies)->pluck('id')->all(),
            'results' => collect($companies)->take(8)->mapWithKeys(fn ($c) => [(string) $c->id => ['files' => []]])->all(),
            'status' => FormRun::RUNNING, 'deadline_at' => now()->addDay()]);
        $run->note('pdf', 11, 16);
    }
}
