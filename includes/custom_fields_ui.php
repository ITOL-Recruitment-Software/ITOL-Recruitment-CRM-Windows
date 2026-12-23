<?php
/**
 * The "More details" card: custom fields on the student page and on Edit
 * contact, with inline editing (assets/js/custom-fields.js, saved by
 * actions/custom_fields.php). Styles: assets/css/custom-fields.css.
 */

require_once __DIR__ . '/custom_fields.php';

/**
 * Card HTML, or '' when there are no fields (bosses get a pointer to Settings).
 *
 * @param array<int, array> $fields  cf_fields()
 * @param array<int, array> $values  cf_values_for_contact()
 */
function cf_render_card(array $fields, array $values, array $contact, string $role, string $username, string $csrfToken, string $cardClass = 'glass-card'): string
{
    $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $isBoss = strtolower($role) === 'boss';
    if (!$fields) {
        if (!$isBoss) {
            return '';
        }
        return '<div class="' . $h($cardClass) . ' cf-card"><div class="section-title"><h3>More details</h3></div>'
            . '<p class="cf-card__empty">Add your own fields, such as visa status or a preferred location, in '
            . '<a href="settings.php?tab=fields">Settings → Custom fields</a>.</p></div>';
    }

    $contactId = (int) ($contact['id'] ?? 0);
    $out = '<div class="' . $h($cardClass) . ' cf-card" data-cf-card data-contact-id="' . $contactId . '" data-csrf="' . $h($csrfToken) . '">';
    $out .= '<div class="section-title cf-card__head"><h3>More details</h3>';
    if ($isBoss) {
        $out .= '<a class="cf-card__manage" href="settings.php?tab=fields">Manage fields</a>';
    }
    $out .= '</div><dl class="cf-list">';

    foreach ($fields as $field) {
        $stored = $values[$field['id']] ?? null;
        $value = $stored['value'] ?? '';
        $display = cf_display($field, $value);
        $canEdit = cf_can_edit($field, $role, $username, $contact);
        $id = 'cf-' . $contactId . '-' . (int) $field['id'];
        $config = json_encode([
            'id' => (int) $field['id'], 'type' => $field['type'], 'options' => $field['options'],
            'label' => $field['label'], 'max' => CF_MAX_TEXT,
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

        $out .= '<div class="cf-row' . ($canEdit ? ' cf-row--editable' : '') . '" data-cf-field="' . $h($config) . '" data-value="' . $h($value) . '">';
        $out .= '<dt id="' . $h($id) . '-label">' . $h($field['label']);
        if (!$field['staff_can_edit']) {
            $out .= ' <span class="cf-tag" title="Only a boss can change this">Boss only</span>';
        }
        $out .= '</dt><dd>';
        $out .= '<div class="cf-view">';
        $out .= '<span class="cf-value' . ($display === '' ? ' cf-value--empty' : '') . '">' . ($display === '' ? 'Not set' : $h($display)) . '</span>';
        if ($canEdit) {
            $out .= '<button type="button" class="cf-edit" aria-describedby="' . $h($id) . '-label">' . ($display === '' ? 'Add' : 'Edit') . '</button>';
        }
        $out .= '</div>';
        if ($field['help'] !== '') {
            $out .= '<p class="cf-help">' . $h($field['help']) . '</p>';
        }
        $out .= '<p class="cf-changed">' . ($stored ? $h(cf_changed_line($stored)) : '') . '</p>';
        $out .= '</dd></div>';
    }

    return $out . '</dl></div>';
}
