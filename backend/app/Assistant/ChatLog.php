<?php

namespace App\Assistant;

use App\Models\ChatMessage;
use App\Models\Conversation;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every chat as a text file in one folder, so the chats can be read
 * when improving the precedents and the assistant's instructions: the messages as staff
 * saw them, then the tools the assistant called. The file is written again whenever the
 * chat gets a message. The folder is CHAT_LOG_FOLDER, or storage/chat-logs.
 * The files hold client details: the folder is never in the repository.
 */
class ChatLog
{
    /** A tool's input or result is cut to this many characters. */
    private const CUT = 600;

    public static function folder(): ?string
    {
        $folder = trim((string) config('assistant.chat_log_folder'));

        return $folder === '' ? null : rtrim($folder, '\\/');
    }

    /** Writes the chat's file; a problem with the folder never stops the chat. */
    public static function write(Conversation $conversation): ?string
    {
        $folder = self::folder();
        if ($folder === null) {
            return null;
        }
        try {
            if (! is_dir($folder)) {
                mkdir($folder, 0777, true);
            }
            $tz = config('assistant.timezone');
            $path = $folder.DIRECTORY_SEPARATOR.$conversation->created_at->timezone($tz)->format('Y-m-d Hi')
                ." chat {$conversation->id} ({$conversation->channel}).md";
            file_put_contents($path, self::text($conversation));

            return $path;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function text(Conversation $conversation): string
    {
        $tz = config('assistant.timezone');
        $out = ["# Chat {$conversation->id} ({$conversation->channel}), started ".$conversation->created_at->timezone($tz)->format('j/n/Y g:i a'), ''];
        $messages = $conversation->messages()->with(['attachments', 'document', 'bundle'])->orderBy('id')->get();
        foreach ($messages as $m) {
            $out[] = '## '.($m->direction === ChatMessage::IN ? 'Staff' : 'Assistant').', '.$m->created_at->timezone($tz)->format('j/n/Y g:i a');
            $out[] = trim((string) $m->body);
            $files = [...$m->attachments->map(fn ($a) => 'attached: '.$a->original_name)->all(),
                ...($m->document ? ['document: '.$m->document->title] : []), ...($m->bundle ? ['set: '.$m->bundle->title] : [])];
            if ($files) {
                $out[] = '['.implode('; ', $files).']';
            }
            $out[] = '';
        }
        $steps = self::steps($conversation->transcript ?? []);
        if ($steps) {
            $out[] = '---';
            $out[] = '# What the assistant did (tools, in order)';
            $out[] = '';
            array_push($out, ...$steps);
        }

        return implode("\n", $out)."\n";
    }

    /**
     * The tool calls and their results from the transcript, shortened.
     *
     * @return list<string>
     */
    private static function steps(array $transcript): array
    {
        $steps = [];
        foreach ($transcript as $turn) {
            foreach (is_array($turn['content'] ?? null) ? $turn['content'] : [] as $block) {
                $type = $block['type'] ?? null;
                if ($type === 'tool_use') {
                    $steps[] = '- **'.$block['name'].'** '.self::cut(json_encode($block['input'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                } elseif ($type === 'tool_result') {
                    $content = $block['content'] ?? '';
                    $steps[] = '  - '.(($block['is_error'] ?? false) ? 'error' : 'result').': '.self::cut(is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
            }
        }

        return $steps;
    }

    private static function cut(string $text): string
    {
        return Str::limit(preg_replace('/\s+/', ' ', $text), self::CUT);
    }
}
