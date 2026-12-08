<?php

namespace App\Assistant;

use Anthropic\Client;
use Composer\CaBundle\CaBundle;
use GuzzleHttp\Client as HttpClient;

/**
 * ClaudeClient backed by the official Anthropic PHP SDK.
 *
 * Server-side refusal fallback is on ("default"): if the model declines a request for
 * policy reasons, the API retries on its default fallback model instead of stopping.
 */
class AnthropicClaudeClient implements ClaudeClient
{
    private Client $client;

    public function __construct(?string $apiKey, ?string $baseUrl = null)
    {
        // PHP on Windows ships without a trusted-certificate list, so HTTPS to the API
        // fails ("cURL error 60") unless php.ini points at one. Use the Mozilla bundle
        // from composer/ca-bundle explicitly instead of depending on php.ini.
        $http = new HttpClient([
            'verify' => CaBundle::getBundledCaBundlePath(),
            'timeout' => 600,
            'connect_timeout' => 30,
        ]);
        $this->client = new Client(
            apiKey: $apiKey,
            baseUrl: $baseUrl ?: null,
            requestOptions: ['transporter' => $http, 'streamingTransporter' => $http],
        );
    }

    public function send(array $request): array
    {
        $message = $this->client->beta->messages->create(
            model: config('assistant.model'),
            maxTokens: config('assistant.max_tokens'),
            system: [
                // Stable prefix: tools + system prompt are cached across turns.
                ['type' => 'text', 'text' => $request['system'], 'cacheControl' => ['type' => 'ephemeral']],
            ],
            tools: $request['tools'],
            messages: $request['messages'],
            outputConfig: ['effort' => config('assistant.effort')],
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        // Back to wire format: the transcript stores exactly what the API returned.
        return json_decode(json_encode($message), true);
    }
}
