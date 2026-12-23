<?php
/**
 * Retired. This was an older "new contact" handler with no CSRF check; new
 * contacts are added from the popup on the Contacts page
 * (actions/save_contact.php). The file is kept as a redirect, not deleted, so
 * deploying it overwrites the old copy on the server.
 */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(410);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'This form has moved. Add contacts from the Contacts page.';
    exit();
}
header('Location: contacts.php?new=1', true, 301);
exit();
