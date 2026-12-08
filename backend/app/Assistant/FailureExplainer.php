<?php

namespace App\Assistant;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Throwable;

/**
 * Turns an exception from the assistant run into a short, plain explanation for the
 * chat, so staff can tell a missing API key from a network problem. No secrets or
 * record data are included.
 */
class FailureExplainer
{
    public static function explain(Throwable $e): string
    {
        $message = $e->getMessage();

        return match (true) {
            $e instanceof AuthenticationException => 'The Claude API key is missing or not valid. Check ANTHROPIC_API_KEY in the backend .env file.',
            $e instanceof PermissionDeniedException => 'The Claude API key is not allowed to use this model or feature. Check the API key and its workspace settings.',
            $e instanceof NotFoundException => 'The Claude model was not found. Check ASSISTANT_MODEL in the backend .env file.',
            $e instanceof RateLimitException => 'The Claude API is rate-limiting or the account has reached its spending limit. Try again in a few minutes, or check the account limits.',
            $e instanceof APIConnectionException && str_contains($message, 'cURL error 60') => 'I could not make a secure connection to the Claude API (certificate check failed).',
            $e instanceof APIConnectionException => 'I could not reach the Claude API. Check that this PC is connected to the internet.',
            // A 400 says what was wrong with the request (no record data); show it.
            $e instanceof BadRequestException => 'The Claude API rejected the request: '.mb_substr((string) data_get($e->body, 'error.message', '?'), 0, 300),
            $e instanceof APIStatusException => 'The Claude API returned an error ('.($e->status ?? '?').'). Try again in a moment.',
            default => 'An unexpected error stopped me.',
        };
    }
}
