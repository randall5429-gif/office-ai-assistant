<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Links the WhatsApp account to the Meta app, so Meta delivers real messages to the webhook
 * (Meta's "Test" button reached the backend but a real message did not, although
 * the "messages" field was subscribed). Checks the token and the number first, says what Meta
 * answered at each step, and never prints a key.
 */
#[Signature('whatsapp:subscribe
    {account? : WhatsApp Business Account ID, if it cannot be found from the token}
    {--business= : The business portfolio ID (business_id in the Business settings address), to list its WhatsApp accounts}')]
#[Description('Check the WhatsApp token and link the WhatsApp account to the Meta app, so real messages arrive')]
class WhatsAppSubscribe extends Command
{
    public function handle(): int
    {
        $token = (string) config('whatsapp.token');
        $number = (string) config('whatsapp.phone_number_id');
        if ($token === '' || $number === '') {
            $this->error('WHATSAPP_TOKEN or WHATSAPP_PHONE_NUMBER_ID is empty in .env.');

            return self::FAILURE;
        }

        // 1. The token can read the number.
        $phone = $this->graph('get', $number, ['fields' => 'display_phone_number,verified_name']);
        if ($phone->failed()) {
            $this->error('The token cannot read the phone number: '.$this->problem($phone));
            $this->line('Check WHATSAPP_PHONE_NUMBER_ID, and that the system user has the WhatsApp account assigned with full control.');

            return self::FAILURE;
        }
        $this->info('Number: '.$phone->json('display_phone_number').' ('.$phone->json('verified_name').')');

        // 2. What the token may do, and the accounts it names.
        $found = [];
        $debug = $this->graph('get', 'debug_token', ['input_token' => $token]);
        if ($debug->failed()) {
            $this->warn('The token\'s permissions could not be read: '.$this->problem($debug));
        } else {
            $this->line('Token permissions: '.(implode(', ', $debug->json('data.scopes') ?? []) ?: 'none'));
            foreach ($debug->json('data.granular_scopes') ?? [] as $scope) {
                $ids = $scope['target_ids'] ?? [];
                $this->line('  '.($scope['scope'] ?? '?').': '.($ids ? implode(', ', $ids) : 'no account named'));
                if (str_starts_with((string) ($scope['scope'] ?? ''), 'whatsapp_business')) {
                    $found = [...$found, ...$ids];
                }
            }
        }
        if ($business = (string) $this->option('business')) {
            foreach (['owned_whatsapp_business_accounts', 'client_whatsapp_business_accounts'] as $edge) {
                $list = $this->graph('get', "{$business}/{$edge}", ['fields' => 'id,name']);
                if ($list->failed()) {
                    $this->warn("Business {$business}, {$edge}: ".$this->problem($list));

                    continue;
                }
                foreach ($list->json('data') ?? [] as $account) {
                    $this->line("  Business {$business} has the WhatsApp account {$account['id']} (".($account['name'] ?? '?').')');
                    $found[] = $account['id'];
                }
            }
        }

        // 3. The account that has this number: the one given, else the first one found with it.
        $given = (string) $this->argument('account');
        $accounts = $given !== '' ? [$given] : array_values(array_unique(array_map('strval', $found)));
        if (! $accounts) {
            $this->error('The WhatsApp Business Account ID could not be found from the token.');
            $this->line('Run it again with the business portfolio ID, the number after business_id= in the Business settings address:');
            $this->line('  artisan whatsapp:subscribe --business=<that ID>');

            return self::FAILURE;
        }
        $done = false;
        foreach ($accounts as $account) {
            $numbers = $this->graph('get', "{$account}/phone_numbers", ['fields' => 'id,display_phone_number']);
            if ($numbers->failed()) {
                $this->warn("Account {$account}: its numbers could not be read: ".$this->problem($numbers));
                // An account staff named is still tried: linking is what matters, and Meta refuses a wrong ID.
                if ($given === '') {
                    continue;
                }
            } else {
                $ids = collect($numbers->json('data') ?? [])->pluck('id')->map(fn ($id) => (string) $id);
                $this->line("Account {$account} has ".$ids->count().' number(s)'.($ids->contains($number) ? ', this one among them.' : ', not this one.'));
                if (! $ids->contains($number)) {
                    continue;
                }
            }

            $before = $this->graph('get', "{$account}/subscribed_apps");
            $names = collect($before->json('data') ?? [])->map(fn ($app) => $app['whatsapp_business_api_data']['name'] ?? '?')->all();
            $this->line('Linked apps before: '.($before->failed() ? $this->problem($before) : ($names ? implode(', ', $names) : 'none')));

            $linked = $this->graph('post', "{$account}/subscribed_apps");
            if ($linked->failed() || ! $linked->json('success')) {
                $this->error('The account could not be linked to the app: '.$this->problem($linked));
                $this->line('The system user needs the WhatsApp account assigned with full control, and the token needs whatsapp_business_management.');

                return self::FAILURE;
            }
            $this->info('Linked. Send "hi" to the number from a phone; the tunnel window should show a POST line.');
            $done = true;
        }
        if (! $done) {
            $this->error('No account with this phone number could be linked. The lines above say what Meta answered.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function graph(string $method, string $path, array $data = []): Response
    {
        return Http::withToken((string) config('whatsapp.token'))->timeout(30)
            ->{$method}(config('whatsapp.graph_url').'/'.$path, $data);
    }

    /** Meta's own words for a failed call (never the token). */
    private function problem(Response $response): string
    {
        $error = (array) $response->json('error');
        if (! $error) {
            return 'HTTP '.$response->status();
        }
        $details = $error['error_data']['details'] ?? $error['error_user_msg'] ?? null;

        return trim(($error['message'] ?? 'no message')
            .' [code '.($error['code'] ?? '-').', subcode '.($error['error_subcode'] ?? '-').', '.($error['type'] ?? '-').']'
            .($details ? ' '.$details : ''));
    }
}
