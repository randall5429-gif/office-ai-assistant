<?php

namespace App\Assistant;

/**
 * Sends one Messages API request and returns the response in API wire format
 * (snake_case arrays: stop_reason, content blocks, usage). Wire format is what the
 * conversation transcript stores, so responses go back to the API unchanged.
 */
interface ClaudeClient
{
    /**
     * @param  array{system: string, tools: array, messages: array}  $request
     * @return array{stop_reason: ?string, content: array, usage?: array, stop_details?: ?array}
     */
    public function send(array $request): array;
}
