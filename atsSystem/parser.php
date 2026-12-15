<?php
require_once: 'config.php';

function extractTextFromPDF($filePath) {
    $parser = new \Smalot\PdfParser\Parser();
    $pdf = $parser->parseFile($filePath);
    return strtolower($pdf->getText()); // Normalize to lowercase
}
?>