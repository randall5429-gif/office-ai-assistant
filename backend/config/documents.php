<?php

return [
    // Presentation only (plan §3.3: no fixed document bodies). The office's letterhead,
    // fonts and signature spacing are still to be agreed; these are neutral defaults.
    'font' => env('DOCUMENT_FONT', 'Arial'),
    // The PDF preview uses a built-in font with the same widths as Arial.
    'pdf_font' => 'Helvetica',
    // Arial 10 pt, as most of the office's documents (samples).
    // The company folders in the office's Google Drive (D-035), e.g. "G:\My Drive\Companies"
    // on the AI PC; unset: documents are not filed.
    'company_folders' => env('COMPANY_FOLDERS'),

    // Python with PyMuPDF, for rebuilding PDF forms in Word (D-037): the command, with its
    // arguments ("py -3" is the Python launcher of python.org's installer).
    'python' => env('PDF_PYTHON', 'py -3'),

    'font_size' => 10,
    // Page margins in centimetres (A4).
    'margin_cm' => 2.5,
    // Shown at the top of every page until final issue is supported.
    'draft_label' => 'DRAFT',
    // A final copy is issued once for each of these, marked at the top right where DRAFT
    // was, in this order.
    'final_copies' => ['Secretary File', "Client's Copy", 'Minutes Copy'],
];
