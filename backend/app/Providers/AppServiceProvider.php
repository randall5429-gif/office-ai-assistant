<?php

namespace App\Providers;

use App\Assistant\AnthropicClaudeClient;
use App\Assistant\ClaudeClient;
use App\Assistant\CompanyLookup;
use App\Assistant\DatabaseCompanyLookup;
use App\Assistant\StoredCompanyLookup;
use App\Assistant\WorkerCompanyLookup;
use App\Comsec\ComsecMirror;
use Composer\CaBundle\CaBundle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ClaudeClient::class, fn () => new AnthropicClaudeClient(
            config('assistant.api_key'),
            config('assistant.base_url'),
        ));
        // The copy of ComSec's database first (D-032); the screen reads and the worker without one.
        $this->app->bind(CompanyLookup::class, fn ($app) => new DatabaseCompanyLookup(new StoredCompanyLookup(new WorkerCompanyLookup(
            config('assistant.lookup_timeout_seconds'),
            config('assistant.worker_online_seconds'),
        )), $app->make(ComsecMirror::class)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Every outgoing HTTPS call (the WhatsApp Cloud API) checks the server against Mozilla's CA
        // list too: without it PHP on the AI PC fails with cURL error 60.
        Http::globalOptions(['verify' => CaBundle::getBundledCaBundlePath()]);

        // SMTP that verifies the server against Mozilla's CA list (composer/ca-bundle):
        // PHP on Windows has no trusted-certificate list, so TLS to Gmail would fail as
        // HTTPS to the Claude API did.
        Mail::extend('smtp_ca', function (array $config) {
            $port = (int) ($config['port'] ?? 587);
            $transport = new EsmtpTransport($config['host'], $port, $port === 465 ? true : null);
            $transport->setUsername((string) ($config['username'] ?? ''));
            $transport->setPassword((string) ($config['password'] ?? ''));
            $stream = $transport->getStream();
            if ($stream instanceof SocketStream) {
                $stream->setStreamOptions(['ssl' => [
                    'cafile' => CaBundle::getBundledCaBundlePath(),
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ]]);
                $stream->setTimeout((float) ($config['timeout'] ?? 30));
            }

            return $transport;
        });
    }
}
