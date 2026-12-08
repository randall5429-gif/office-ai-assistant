<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessConversation;
use App\Models\Attachment;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentBundle;
use App\Models\FormRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Mock WhatsApp: a local chat page that feeds the assistant exactly as WhatsApp will.
 */
class ChatController extends Controller
{
    /** Images up to 10 MB, PDFs up to 20 MB (Claude reads PDFs of up to 100 pages). */
    private const MAX_IMAGE_KB = 10240;

    private const MAX_PDF_KB = 20480;

    private const MAX_WORD_KB = 20480;

    public function show(): View
    {
        return view('chat');
    }

    /**
     * The test chats, newest first: "New chat" starts another and keeps
     * the earlier ones, so they can be opened again and read when improving the assistant.
     */
    public function history(): JsonResponse
    {
        $current = Conversation::mock()->id;
        $tz = config('assistant.timezone');
        $chats = Conversation::where('channel', 'mock')->withCount('messages')->latest('id')->limit(200)->get()
            ->filter(fn (Conversation $c) => $c->messages_count > 0 || $c->id === $current)
            ->map(fn (Conversation $c) => [
                'id' => $c->id,
                'current' => $c->id === $current,
                'started' => $c->created_at->timezone($tz)->format('j/n/Y g:i a'),
                'messages' => $c->messages_count,
                'first' => Str::limit(trim((string) $c->messages()->where('direction', ChatMessage::IN)->orderBy('id')->value('body')), 60),
            ])->values();

        return response()->json(['current' => $current, 'chats' => $chats]);
    }

    /** Messages after `after` (id), plus whether the assistant is working. An earlier chat can be read by its id. */
    public function messages(Request $request): JsonResponse
    {
        $conversation = Conversation::mock();
        if ($request->filled('conversation')) {
            $conversation = Conversation::where('channel', 'mock')->find((int) $request->query('conversation')) ?? $conversation;
        }
        $messages = $conversation->messages()
            ->where('id', '>', (int) $request->query('after', 0))
            ->with(['attachments', 'document', 'bundle.documents'])
            ->orderBy('id')
            ->get()
            ->map(fn (ChatMessage $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'body' => $m->body,
                'created_at' => $m->created_at,
                'attachments' => $m->attachments->map(fn (Attachment $a) => [
                    'name' => $a->original_name,
                    'url' => url("/chat/attachments/{$a->id}"),
                ]),
                'document' => $m->document ? self::links($m->document) : null,
                'bundle' => $m->bundle ? [
                    'title' => $m->bundle->title,
                    'pdf' => url("/chat/bundles/{$m->bundle->id}/pdf"),
                    'zip' => url("/chat/bundles/{$m->bundle->id}/zip"),
                    'documents' => $m->bundle->documents->map(fn (Document $d) => self::links($d)),
                ] : null,
            ]);

        return response()->json([
            'conversation' => $conversation->id,
            'status' => $conversation->status,
            'messages' => $messages,
            // Form runs under way in this chat, for the progress bar.
            'runs' => array_values(array_filter(FormRun::current($conversation->id), fn ($run) => $run['status'] === FormRun::RUNNING)),
        ]);
    }

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4000', 'required_without:files'],
            'files' => ['array', 'max:5'],
            'files.*' => ['file', function (string $attribute, $file, $fail) {
                if (! self::mediaType($file)) {
                    $fail('Send photos, PDFs or Word files (.docx, .doc).');
                }
            }],
        ]);
        foreach ($request->file('files', []) as $file) {
            $limit = match (true) {
                self::mediaType($file) === Attachment::PDF => self::MAX_PDF_KB,
                in_array(self::mediaType($file), Attachment::WORD_TYPES, true) => self::MAX_WORD_KB,
                default => self::MAX_IMAGE_KB,
            };
            abort_if($file->getSize() > $limit * 1024, 422, "{$file->getClientOriginalName()} is too large (limit ".($limit / 1024).' MB).');
        }

        $conversation = Conversation::mock();
        $message = DB::transaction(function () use ($conversation, $data, $request) {
            $message = $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => trim($data['body'] ?? '')]);
            foreach ($request->file('files', []) as $file) {
                $type = self::mediaType($file);
                $extension = array_search($type, Attachment::WORD_TYPES, true) ?: $file->extension();
                $path = $file->storeAs("attachments/{$conversation->id}", Str::uuid().'.'.$extension, 'local');
                $message->attachments()->create([
                    'original_name' => Str::limit($file->getClientOriginalName(), 200, ''),
                    'media_type' => $type,
                    'size' => $file->getSize(),
                    'path' => $path,
                ]);
            }

            return $message;
        });
        // Show "working…" straight away, so the sender does not send the message again.
        $conversation->update(['status' => Conversation::WORKING]);
        ProcessConversation::dispatch($conversation);

        return response()->json(['id' => $message->id]);
    }

    /**
     * What a file is, from its content: an image or PDF type, a Word type for a .docx (a zip
     * with word/document.xml) or a .doc (an OLE file), or null if it is none of these.
     */
    private static function mediaType(UploadedFile $file): ?string
    {
        $mime = (string) $file->getMimeType();
        if (in_array($mime, [...Attachment::IMAGE_TYPES, Attachment::PDF], true)) {
            return $mime;
        }
        $extension = strtolower($file->getClientOriginalExtension());
        $head = (string) @file_get_contents($file->getRealPath(), false, null, 0, 8);
        if ($extension === 'docx' && str_starts_with($head, "PK\x03\x04")) {
            $zip = new \ZipArchive;
            $isWord = $zip->open($file->getRealPath()) === true && $zip->locateName('word/document.xml') !== false;
            $zip->close();

            return $isWord ? Attachment::WORD_TYPES['docx'] : null;
        }
        if ($extension === 'doc' && $head === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return Attachment::WORD_TYPES['doc'];
        }

        return null;
    }

    /** Starts a fresh conversation (the old one is kept). */
    public function reset(): JsonResponse
    {
        $conversation = Conversation::create(['channel' => 'mock', 'participant' => 'mock-user']);

        return response()->json(['conversation' => $conversation->id]);
    }

    public function attachment(Attachment $attachment): BinaryFileResponse
    {
        return response()->file(Storage::disk('local')->path($attachment->path), [
            'Content-Type' => $attachment->media_type,
            'Content-Disposition' => 'inline; filename="'.addcslashes($attachment->original_name, '"\\').'"',
        ]);
    }

    /** @return array{title: string, copy: ?string, pdf: string, docx: string} */
    private static function links(Document $document): array
    {
        return [
            'title' => $document->title,
            // Which final copy it is ("Client's Copy"), so the three sets can be told apart.
            'copy' => $document->spec['copy'] ?? null,
            'pdf' => url("/chat/documents/{$document->id}/pdf"),
            'docx' => url("/chat/documents/{$document->id}/docx"),
        ];
    }

    /** A request's drafts: all PDFs in one file (opens in the browser) or all Word files in a zip. */
    public function bundle(DocumentBundle $bundle, string $format): BinaryFileResponse
    {
        $pdf = $format === 'pdf';
        $path = $pdf ? $bundle->pdf_path : $bundle->zip_path;
        abort_if($path === '', 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $pdf ? 'application/pdf' : 'application/zip',
            'Content-Disposition' => ($pdf ? 'inline' : 'attachment').'; filename="'.addcslashes(basename($path), '"\\').'"',
        ]);
    }

    /** A draft as PDF (opens in the browser) or DOCX (downloads). */
    public function document(Document $document, string $format): BinaryFileResponse
    {
        $pdf = $format === 'pdf';
        $path = $pdf ? $document->pdf_path : $document->docx_path;
        abort_if($path === '', 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => ($pdf ? 'inline' : 'attachment').'; filename="'.addcslashes($document->file_name, '"\\').'.'.$format.'"',
        ]);
    }
}
