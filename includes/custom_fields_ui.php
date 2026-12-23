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
    // Only the fields for this student's course (plus any already filled in).
    $fields = cf_fields_for_contact($fields, $values, isset($contact['course']) ? (string) $contact['course'] : null);
    $out = '<div class="' . $h($cardClass) . ' cf-card" data-cf-card data-contact-id="' . $contactId . '" data-csrf="' . $h($csrfToken) . '">';
    $out .= '<div class="section-title cf-card__head"><h3>More details</h3>';
    if ($isBoss) {
        $out .= '<a class="cf-card__manage" href="settings.php?tab=fields">Manage fields</a>';
    }
    $out .= '</div>';
    if (!$fields) {
        return $out . '<p class="cf-card__empty">No fields for this student\'s course.</p></div>';
    }

    foreach (cf_group_by_section($fields) as $section => $sectionFields) {
        if ($section !== '') {
            $out .= '<h4 class="cf-section">' . $h($section) . '</h4>';
        }
        $out .= '<dl class="cf-list">';
        $out .= cf_render_rows($sectionFields, $values, $contact, $role, $username);
        $out .= '</dl>';
    }

    return $out . '</div>';
}

/** A value as HTML: links for web links, email and phone; line breaks kept. */
function cf_value_html(array $field, string $value): string
{
    $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $display = cf_display($field, $value);
    if ($display === '') {
        return 'Not set';
    }
    switch ($field['type']) {
        case 'url':
            if (preg_match('#^https?://#i', $value)) {
                $shown = preg_replace('#^https?://(www\.)?#i', '', $value);
                return '<a href="' . $h($value) . '" target="_blank" rel="noopener noreferrer">' . $h(rtrim((string) $shown, '/')) . '</a>';
            }
            break;
        case 'email':
            return '<a href="mailto:' . $h($value) . '">' . $h($value) . '</a>';
        case 'phone':
            return '<a href="tel:' . $h(preg_replace('/[^0-9+]/', '', $value)) . '">' . $h($value) . '</a>';
        case 'multi':
            return implode('', array_map(static fn($c) => '<span class="cf-chip">' . $h($c) . '</span>', cf_multi_values($value)));
    }
    return $h($display);
}

/** The rows of one section. */
function cf_render_rows(array $fields, array $values, array $contact, string $role, string $username): string
{
    $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $contactId = (int) ($contact['id'] ?? 0);
    $out = '';
    foreach ($fields as $field) {
        $stored = $values[$field['id']] ?? null;
        $value = $stored['value'] ?? '';
        $display = cf_display($field, $value);
        $canEdit = cf_can_edit($field, $role, $username, $contact);
        $id = 'cf-' . $contactId . '-' . (int) $field['id'];
        $config = json_encode([
            'id' => (int) $field['id'], 'type' => $field['type'], 'options' => $field['options'],
            'label' => $field['label'], 'max' => $field['type'] === 'longtext' ? CF_MAX_LONG : CF_MAX_TEXT,
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        $wide = in_array($field['type'], ['longtext', 'multi'], true);

        $out .= '<div class="cf-row' . ($canEdit ? ' cf-row--editable' : '') . ($wide ? ' cf-row--wide' : '') . ' cf-row--' . $h($field['type']) . '" data-cf-field="' . $h($config) . '" data-value="' . $h($value) . '">';
        $out .= '<dt id="' . $h($id) . '-label">' . $h($field['label']);
        if (!$field['staff_can_edit']) {
            $out .= ' <span class="cf-tag" title="Only a boss can change this">Boss only</span>';
        }
        $out .= '</dt><dd>';
        $out .= '<div class="cf-view">';
        $out .= '<span class="cf-value' . ($display === '' ? ' cf-value--empty' : '') . '">' . cf_value_html($field, $value) . '</span>';
        if ($canEdit) {
            $out .= '<button type="button" class="cf-edit" aria-describedby="' . $h($id) . '-label">' . ($display === '' ? 'Add' : 'Edit') . '</button>';
        }
        $out .= '</div>';
        if ($field['help'] !== '') {
            $out .= '<p class="cf-help">' . $h($field['help']) . '</p>';
        }
        $out .= '<p class="cf-changed">' . ($stored ? $h(cf_changed_line($stored)) : '');
        $out .= '<button type="button" class="cf-history-btn" aria-expanded="false"' . ($stored ? '' : ' hidden') . '>History</button></p>';
        $out .= '<div class="cf-history" hidden></div>';
        $out .= '</dd></div>';
    }
    return $out;
}

/**
 * The "More details" boxes in the New contact popup (fields set to "Ask in
 * New contact"). Named cf[field id], or cf[field id][] for tick several.
 * A field for some courses only carries data-cf-courses; the popup shows it
 * when one of those courses is picked (pages/contacts.php).
 */
function cf_render_create_inputs(array $fields, array $requiredIds = []): string
{
    $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $out = '';
    foreach ($fields as $f) {
        // Fields the boss made required to save always get a box here.
        $req = in_array((int) $f['id'], $requiredIds, true);
        if ((empty($f['on_create']) && !$req) || empty($f['active'])) {
            continue;
        }
        $star = $req ? ' *' : '';
        $reqAttr = $req ? ' required data-cf-required="1"' : '';
        $id = 'acCf' . (int) $f['id'];
        $name = 'cf[' . (int) $f['id'] . ']';
        $wide = in_array($f['type'], ['longtext', 'multi'], true);
        $courses = $f['courses'] ? ' data-cf-courses="' . $h(json_encode($f['courses'], JSON_UNESCAPED_UNICODE)) . '"' : '';
        $out .= '<div class="ac-field' . ($wide ? ' ac-field--wide' : '') . '"' . $courses . ($req ? ' data-cf-required="1"' : '') . '>';
        if ($f['type'] === 'multi') {
            $out .= '<span class="ac-label" id="' . $id . '">' . $h($f['label']) . $star . '</span><div class="ac-multi" role="group" aria-labelledby="' . $id . '">';
            foreach ($f['options'] as $i => $o) {
                $out .= '<label class="ac-multi__opt"><input type="checkbox" name="' . $name . '[]" value="' . $h($o) . '"><span>' . $h($o) . '</span></label>';
            }
            $out .= '</div>';
        } else {
            $out .= '<label for="' . $id . '">' . $h($f['label']) . $star . '</label>';
            switch ($f['type']) {
                case 'select':
                case 'yesno':
                    $choices = $f['type'] === 'yesno' ? ['1' => 'Yes', '0' => 'No'] : array_combine($f['options'], $f['options']);
                    $out .= '<select id="' . $id . '" name="' . $name . '"' . $reqAttr . '><option value="">Not set</option>';
                    foreach ($choices as $v => $l) {
                        $out .= '<option value="' . $h($v) . '">' . $h($l) . '</option>';
                    }
                    $out .= '</select>';
                    break;
                case 'longtext':
                    $out .= '<textarea id="' . $id . '" name="' . $name . '" rows="3" maxlength="' . CF_MAX_LONG . '"' . $reqAttr . '></textarea>';
                    break;
                default:
                    $types = ['date' => 'date', 'email' => 'email', 'phone' => 'tel', 'url' => 'text', 'number' => 'text'];
                    $extra = $f['type'] === 'number' ? ' inputmode="decimal"' : ($f['type'] === 'url' ? ' placeholder="https://…"' : '');
                    $out .= '<input id="' . $id . '" type="' . ($types[$f['type']] ?? 'text') . '" name="' . $name . '"'
                        . ($f['type'] === 'date' ? '' : ' maxlength="' . CF_MAX_TEXT . '"') . $extra . $reqAttr . ' autocomplete="off">';
            }
        }
        if ($f['help'] !== '') {
            $out .= '<span class="ac-hint">' . $h($f['help']) . '</span>';
        }
        $out .= '</div>';
    }
    return $out;
}
