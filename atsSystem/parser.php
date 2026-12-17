<?php
require_once __DIR__ . '/../config/config.php';

function extractTextFromPDF($filePath) {
    if (!class_exists(\Smalot\PdfParser\Parser::class)) {
        // smalot/pdfparser is not installed (it is not listed in composer.json).
        throw new RuntimeException('PDF parsing is unavailable: smalot/pdfparser is not installed.');
    }
    $parser = new \Smalot\PdfParser\Parser();
    $pdf = $parser->parseFile($filePath);
    return strtolower($pdf->getText()); // Normalize to lowercase
}
?>
