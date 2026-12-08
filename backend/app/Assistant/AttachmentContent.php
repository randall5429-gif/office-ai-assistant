<?php

namespace App\Assistant;

use App\Forms\WordForm;
use App\Models\Attachment;
use Illuminate\Support\Facades\Storage;

/**
 * Turns a chat attachment into Claude content blocks: an image block for photos and a
 * document block for PDFs (Claude reads both text and scans).
 *
 * Phone photos are scaled down to at most 1568 px on the long edge: Claude scales larger
 * images down to about that size anyway, so nothing it can read is lost, and the stored
 * transcript (re-sent on every call) stays small. The photo's EXIF orientation is
 * applied first, so the text is upright.
 */
class AttachmentContent
{
    private const MAX_EDGE = 1568;

    /** @return list<array> */
    public static function blocks(Attachment $attachment): array
    {
        if ($attachment->isWord()) {
            return [['type' => 'text', 'text' => self::wordForm($attachment)]];
        }
        $bytes = Storage::disk('local')->get($attachment->path);
        $label = ['type' => 'text', 'text' => "Attachment: {$attachment->original_name}"];
        if ($attachment->media_type === Attachment::PDF) {
            return [$label, [
                'type' => 'document',
                'source' => ['type' => 'base64', 'media_type' => Attachment::PDF, 'data' => base64_encode($bytes)],
                'title' => $attachment->original_name,
            ]];
        }
        [$data, $type] = self::image($bytes, $attachment->media_type);

        return [$label, [
            'type' => 'image',
            'source' => ['type' => 'base64', 'media_type' => $type, 'data' => base64_encode($data)],
        ]];
    }

    /**
     * A Word file as Claude reads it: the form's outline (WordForm) with its ids, for a
     * fill_form plan. Claude cannot read Word files itself.
     */
    private static function wordForm(Attachment $attachment): string
    {
        $head = "Attachment {$attachment->id}: Word file \"{$attachment->original_name}\"";
        $docx = $attachment->docxPath();
        if ($docx === null) {
            return "{$head}. It could not be opened (a .doc needs Word on the AI PC). Ask for it as .docx.";
        }
        try {
            $outline = WordForm::open(Storage::disk('local')->path($docx))->outline();
        } catch (\Throwable $e) {
            report($e);

            return "{$head}. It could not be read as a Word document.";
        }

        return "{$head}, as a form to fill in (attachment_id {$attachment->id}). "
            .'Blocks B<n>, paragraphs [P<n>] and red fields ⟦F<n>: example⟧; ∅ is an empty paragraph (an empty cell); ⏎ a line break.'."\n\n".$outline;
    }

    /**
     * The image to send: upright and at most MAX_EDGE px, as JPEG; unchanged if it is
     * already small and upright, or if GD cannot read it.
     *
     * @return array{0: string, 1: string} bytes and media type
     */
    public static function image(string $bytes, string $type): array
    {
        $orientation = $type === 'image/jpeg' ? self::jpegOrientation($bytes) : 1;
        $size = @getimagesizefromstring($bytes);
        if (! function_exists('imagecreatefromstring') || ! $size) {
            return [$bytes, $type];
        }
        if ($orientation === 1 && max($size[0], $size[1]) <= self::MAX_EDGE) {
            return [$bytes, $type];
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return [$bytes, $type];
        }
        $image = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, self::MAX_EDGE / max($w, $h));
        if ($scale < 1) {
            $image = imagescale($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)), IMG_BICUBIC);
        }
        ob_start();
        imagejpeg($image, null, 90);

        return [ob_get_clean(), 'image/jpeg'];
    }

    /**
     * The EXIF orientation tag (1 = upright) of a JPEG, read directly so the exif
     * extension is not needed. Mirrored orientations are treated as upright.
     */
    public static function jpegOrientation(string $jpeg): int
    {
        $pos = 2;
        $length = strlen($jpeg);
        while ($pos + 4 <= $length && $jpeg[$pos] === "\xFF") {
            $marker = ord($jpeg[$pos + 1]);
            $segment = unpack('n', substr($jpeg, $pos + 2, 2))[1];
            if ($marker === 0xE1 && substr($jpeg, $pos + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation(substr($jpeg, $pos + 10, $segment - 8));
            }
            if ($marker === 0xDA) {
                break; // image data starts: no EXIF
            }
            $pos += 2 + $segment;
        }

        return 1;
    }

    private static function tiffOrientation(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 1;
        }
        $little = substr($tiff, 0, 2) === 'II';
        $short = fn (int $at) => strlen($tiff) >= $at + 2 ? unpack($little ? 'v' : 'n', substr($tiff, $at, 2))[1] : 0;
        $long = fn (int $at) => strlen($tiff) >= $at + 4 ? unpack($little ? 'V' : 'N', substr($tiff, $at, 4))[1] : 0;
        $ifd = $long(4);
        $count = $short($ifd);
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($short($entry) === 0x0112) {
                $value = $short($entry + 8);

                return in_array($value, [3, 6, 8], true) ? $value : 1;
            }
        }

        return 1;
    }
}
