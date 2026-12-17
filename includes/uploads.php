<?php

declare(strict_types=1);

/**
 * Helpers for candidate files stored by actions/add_file.php.
 *
 * add_file.php stores paths as "uploads/contact_N/<file>" relative to
 * actions/. Older records may be relative to the web root
 * (e.g. "./uploads/contacts/file.pdf"). These helpers resolve both
 * formats and only ever return a file inside an uploads folder.
 */

if (!defined('CRM_ROOT')) {
    require_once dirname(__DIR__) . '/config/config.php';
}

/** File types the browser may display inline; everything else downloads. */
const CRM_UPLOAD_INLINE_TYPES = [
    'pdf'  => 'application/pdf',
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif'  => 'image/gif',
    'bmp'  => 'image/bmp',
    'txt'  => 'text/plain; charset=utf-8',
];

/**
 * Resolve a stored file_path to a real file on disk, or null if it does
 * not exist or would point outside the uploads folders.
 */
function crm_upload_physical_path(string $storedPath): ?string
{
    $relative = ltrim(str_replace('\\', '/', $storedPath), './');
    if ($relative === '') {
        return null;
    }

    $allowedRoots = array_filter([
        realpath(CRM_ROOT . '/actions/uploads'),
        realpath(CRM_ROOT . '/uploads'),
    ]);

    $bases = array_unique(array_filter([
        CRM_ROOT . '/actions',
        CRM_ROOT,
        rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/'),
    ]));

    foreach ($bases as $base) {
        $candidate = realpath($base . '/' . $relative);
        if ($candidate === false || !is_file($candidate)) {
            continue;
        }
        foreach ($allowedRoots as $root) {
            if (str_starts_with($candidate, $root . DIRECTORY_SEPARATOR)) {
                return $candidate;
            }
        }
    }

    return null;
}

/** True if the browser should display this file name inline. */
function crm_upload_is_inline(string $fileName): bool
{
    return array_key_exists(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), CRM_UPLOAD_INLINE_TYPES);
}
