<?php

namespace Tests\Feature;

use App\Documents\PdfRenderer;
use App\Forms\PdfRebuilder;
use App\Forms\WordConverter;
use App\Forms\WordForm;
use App\Models\Attachment;
use App\Models\ChatMessage;
use App\Models\Conversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** PDF forms rebuilt in Word (D-037), with an invented form. Needs Python with PyMuPDF. */
class PdfRebuilderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app(PdfRebuilder::class)->available()) {
            $this->markTestSkipped('Python with PyMuPDF is not installed here.');
        }
    }

    /** An invented form as PDF: a title, a label line and a table with empty cells. */
    private function pdf(Conversation $conversation): Attachment
    {
        $path = "attachments/{$conversation->id}/form.pdf";
        Storage::disk('local')->makeDirectory(dirname($path));
        app(PdfRenderer::class)->render(['title' => 'TEST FORM', 'blocks' => [
            ['kind' => 'title', 'text' => 'NOTICE TO UPDATE TEST INFORMATION', 'rows' => []],
            ['kind' => 'paragraph', 'text' => 'Company name : ....................', 'rows' => []],
            ['kind' => 'table', 'text' => '', 'rows' => [['Name', 'ID Type', 'Phone'], ['', '', ''], ['', '', '']]],
        ]], Storage::disk('local')->path($path));
        $message = $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'make this a word form', 'processed_at' => now()]);

        return $message->attachments()->create(['original_name' => 'Test form.pdf', 'media_type' => Attachment::PDF, 'size' => 1, 'path' => $path]);
    }

    public function test_a_pdf_form_is_rebuilt_as_a_word_form_that_can_be_filled(): void
    {
        $conversation = Conversation::mock();
        $pdf = $this->pdf($conversation);
        // Word's rendering, here: the original itself (Word is not needed for the test).
        $word = new class extends WordConverter
        {
            public ?string $source = null;

            public function toPdf(array $files): array
            {
                foreach ($files as $pdf) {
                    copy($this->source, $pdf);
                }

                return array_map(fn () => true, $files);
            }
        };
        $word->source = Storage::disk('local')->path($pdf->path);

        $result = (new PdfRebuilder($word))->rebuild($conversation, $pdf, [], 'Test form');

        $this->assertTrue($result['ok']);
        $this->assertSame([1, 1, 1.0], [$result['pages_pdf'], $result['pages_word'], $result['similarity']]);
        // The Word copy belongs to the PDF's message, so fill_form takes it as a form sent in this chat.
        $copy = Attachment::find($result['attachment_id']);
        $this->assertSame([$pdf->chat_message_id, 'Test form.docx', true], [$copy->chat_message_id, $copy->original_name, $copy->isWord()]);
        $outline = WordForm::open(Storage::disk('local')->path($copy->path))->outline();
        $this->assertStringContainsString('NOTICE TO UPDATE TEST INFORMATION', $outline);
        $this->assertStringContainsString('table:', $outline);
        $this->assertStringContainsString('∅', $outline);
        // Posted for staff: the Word file with the side-by-side PDF.
        $this->assertSame('Test form (rebuilt in Word)', $result['document']->title);
        Storage::disk('local')->assertExists($result['document']->pdf_path);
        Storage::disk('local')->assertExists($result['document']->docx_path);
    }

    public function test_elements_that_repeat_on_every_page_can_be_left_out(): void
    {
        $conversation = Conversation::mock();
        $pdf = $this->pdf($conversation);
        $elements = app(PdfRebuilder::class)->elements($pdf);
        $this->assertTrue($elements['ok']);
        $this->assertSame(1, $elements['pages']);
        $this->assertIsArray($elements['elements']);
    }
}
