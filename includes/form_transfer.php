<?php
/**
 * FormTransfer - a form as a file, and a file back into a form (GH #672).
 *
 * Moves a form between FreeITSM installs: a test install to the live one, or one
 * team's form to another team that wants to see exactly how it is built. Export
 * writes the form's questions to JSON; import turns that JSON back into the input
 * FormsService::saveForm() already takes for a brand-new form. The conversion
 * lives here, with no database access, so it can be tested without an install.
 * FormsService::exportForm() / importForm() do the reading, guarding and writing.
 *
 * 🔑 THE FILE NEVER HOLDS A DATABASE ID. Ids belong to one install: question 412
 * here is nothing, or a different question, on another. Questions refer to each
 * other by POSITION instead, written "idx:N" - the same form saveForm() already
 * accepts for questions that do not have ids yet, which is how the builder saves
 * a brand-new form with conditions on it. So import needs no remapping code of its
 * own: syncFields() gives each question its id and resolves every "idx:N" in the
 * conditions and calculated totals, as it does for the builder. Only the layout,
 * which saveForm() does not write, is resolved here (layoutForImport()).
 *
 * 🔴 WHAT DOES NOT TRAVEL. Anything that names another record of the install -
 * approvals (people and teams), What happens next (departments, analysts,
 * workflows), Who can request it (groups), the catalogue card and items, the
 * collection - would be wrong on another install, or worse, right by accident
 * (group 3 there is a different group). It is left out and LISTED in the file's
 * left_out, so the person importing is told what to set again rather than
 * discovering it when a request goes nowhere. The same inside questions: People
 * portal groups, CMDB kind filters, and calculated-total lines that name a
 * catalogue item. TRAP: a new per-form or per-question setting that names a
 * record has to be stripped here too, or an import will carry a foreign id.
 *
 * 🔒 An import is untrusted input. It is turned into the SAME payload the builder
 * sends and goes through the same validation (FormsService::validateFields()), so a
 * file cannot store anything the builder would refuse. Image paths are never taken
 * from the file - the picture travels as bytes and is stored fresh through the
 * upload checks (uploadStoreBytes(): our extension list, contents sniffed).
 *
 * @wiki Form-Export-and-Import-Developer-Guide
 */

class FormTransfer
{
    /** The file format this code writes and the newest it can read. Raise it when the shape changes. */
    const FORMAT = 1;

    /** What the file says it is - a JSON file from anywhere else is refused by this key. */
    const KIND = 'freeitsm.form';

    /** At most this many questions in one file - well above any real form, low enough to stop a runaway file. */
    const MAX_FIELDS = 500;

    /** A form's settings that point at install records. The codes are what the UI translates (forms.transfer.left_out.*). */
    const FORM_LEVEL = ['approvals', 'actions', 'audience', 'catalogue', 'collection'];

    /** Question-level things left out. Each comes with the question's label. */
    const FIELD_LEVEL = ['people_groups', 'cmdb_kind', 'bundle_item', 'retired_rule', 'image'];

    /**
     * The file for one form.
     *
     * @param array    $form      the forms row (title, description, layout)
     * @param array    $fields    its LIVE form_fields rows (id, field_type, label, options, is_required, config), in sort_order
     * @param array    $formLeft  codes from FORM_LEVEL that this form has set (worked out by the caller, which can see the tables)
     * @param callable $image     fn(string $path): ?array{name: string, bytes: string} - an image block's picture, or null if it cannot be read
     * @param string   $version   the FreeITSM version writing the file
     * @return array the file, ready for json_encode()
     */
    public static function toFile(array $form, array $fields, array $formLeft, callable $image, string $version): array
    {
        // Position of every question, by its id. A pointer at an id NOT in here is a
        // question that has been removed from the form - it cannot be written as a position.
        $pos = [];
        foreach (array_values($fields) as $i => $f) $pos[(int)$f['id']] = $i;

        $left = [];
        foreach ($formLeft as $code) {
            if (in_array($code, self::FORM_LEVEL, true)) $left[] = ['code' => $code];
        }

        $out = [];
        foreach (array_values($fields) as $i => $f) {
            $label = (string)$f['label'];
            $cfg = $f['config'] ?? null;
            if (is_string($cfg)) $cfg = json_decode($cfg, true);
            $cfg = is_array($cfg) ? $cfg : [];

            // Conditions: id -> position. A rule on a removed question is dropped, and said.
            if (isset($cfg['visible_if']['rules']) && is_array($cfg['visible_if']['rules'])) {
                $rules = [];
                foreach ($cfg['visible_if']['rules'] as $rule) {
                    $ref = (int)($rule['field'] ?? 0);
                    if (!isset($pos[$ref])) { $left[] = ['code' => 'retired_rule', 'field' => $label]; continue; }
                    $rule['field'] = 'idx:' . $pos[$ref];
                    $rules[] = $rule;
                }
                if ($rules) $cfg['visible_if']['rules'] = $rules; else unset($cfg['visible_if']);
            }

            // Calculated total: its pointers become positions; a line naming a catalogue
            // item is that install's item, so it is dropped. A total left with no lines
            // keeps one line of 0 - saveForm() refuses a total with none, and a total of
            // 0 that says "set me again" beats refusing the whole import.
            if (!empty($cfg['calc_lines']) && is_array($cfg['calc_lines'])) {
                $lines = [];
                foreach ($cfg['calc_lines'] as $l) {
                    if (($l['kind'] ?? '') === 'item') { $left[] = ['code' => 'bundle_item', 'field' => $label]; continue; }
                    $ok = true;
                    foreach (['field', 'times'] as $k) {
                        if (!isset($l[$k]) || $l[$k] === null || $l[$k] === '') continue;
                        if (!isset($pos[(int)$l[$k]])) { $ok = false; break; }
                        $l[$k] = 'idx:' . $pos[(int)$l[$k]];
                    }
                    if (!$ok) { $left[] = ['code' => 'retired_rule', 'field' => $label]; continue; }
                    $lines[] = $l;
                }
                $cfg['calc_lines'] = $lines ?: [['kind' => 'fixed', 'amount' => '0']];
            }

            // Install records inside a question.
            if (!empty($cfg['portal_groups']))  { $left[] = ['code' => 'people_groups', 'field' => $label]; }
            if (!empty($cfg['lookup_filters'])) { $left[] = ['code' => 'cmdb_kind', 'field' => $label]; }
            unset($cfg['portal_groups'], $cfg['lookup_filters']);

            // A table's retired columns hold answers this form will never have. The id
            // counter stays, so a column added later can never reuse a retired id.
            if (isset($cfg['columns']) && is_array($cfg['columns'])) {
                $cfg['columns'] = array_values(array_filter($cfg['columns'], fn($c) => is_array($c) && empty($c['deleted'])));
            }

            // An image block's picture travels as bytes, never as a path.
            $img = null;
            if (($f['field_type'] ?? '') === 'image' && !empty($cfg['image_path'])) {
                $got = $image((string)$cfg['image_path']);
                if ($got && $got['bytes'] !== '') {
                    // The author's name for it, with the extension of the file as STORED -
                    // the import trusts only that extension (and checks the bytes match it).
                    $base = pathinfo((string)($cfg['image_name'] ?? ''), PATHINFO_FILENAME);
                    $img = [
                        'name' => ($base !== '' ? $base : 'image') . '.' . pathinfo($got['name'], PATHINFO_EXTENSION),
                        'max'  => isset($cfg['image_max']) ? (int)$cfg['image_max'] : null,
                        'data' => base64_encode($got['bytes']),
                    ];
                } else {
                    $left[] = ['code' => 'image', 'field' => $label];
                }
            }
            unset($cfg['image_path'], $cfg['image_name'], $cfg['image_max']);

            $opts = $f['options'] ?? null;
            if (is_string($opts)) $opts = json_decode($opts, true);

            $q = [
                'field_type'  => (string)$f['field_type'],
                'label'       => $label,
                'is_required' => (bool)(int)($f['is_required'] ?? 0),
            ];
            if (is_array($opts)) $q['options'] = array_values($opts);
            if ($cfg)            $q['config']  = $cfg;
            if ($img)            $q['image']   = $img;
            $out[] = $q;
        }

        $file = [
            'kind'    => self::KIND,
            'format'  => self::FORMAT,
            'source'  => ['version' => $version, 'exported' => gmdate('Y-m-d\TH:i:s\Z')],
            'form'    => ['title' => (string)$form['title'], 'description' => (string)($form['description'] ?? '')],
            'fields'  => $out,
        ];
        $layout = self::layoutForFile($form['layout'] ?? null, $pos);
        if ($layout) $file['layout'] = $layout;
        if ($left)   $file['left_out'] = self::uniqueLeft($left);
        return $file;
    }

    /**
     * A file back into saveForm() input, plus what saveForm() does not write.
     *
     * @param mixed $file  the decoded JSON
     * @return array{payload: array, images: array<int,array>, layout: ?array, left_out: array}
     * @throws ServiceError validation - with a message for the person importing
     */
    public static function fromFile($file): array
    {
        if (!is_array($file) || ($file['kind'] ?? null) !== self::KIND) {
            throw new ServiceError('validation', 'not_a_form', 'That file is not a FreeITSM form export.');
        }
        $format = $file['format'] ?? null;
        if (!is_int($format) || $format < 1) {
            throw new ServiceError('validation', 'not_a_form', 'That file is not a FreeITSM form export.');
        }
        // Refused, not half-read: a newer format may hold something this install would
        // silently drop, and a form that imports "fine" minus a rule is the worse outcome.
        if ($format > self::FORMAT) {
            $from = is_string($file['source']['version'] ?? null) ? $file['source']['version'] : '?';
            throw new ServiceError('validation', 'newer_format',
                "That file was exported by a newer FreeITSM ({$from}). Update this install, then import it again.");
        }
        $fields = $file['fields'] ?? null;
        if (!is_array($fields) || array_values($fields) !== $fields) {
            throw new ServiceError('validation', 'not_a_form', 'That file is not a FreeITSM form export.');
        }
        if (count($fields) > self::MAX_FIELDS) {
            throw new ServiceError('validation', 'too_big', 'That form has more than ' . self::MAX_FIELDS . ' questions.');
        }

        $title = trim((string)($file['form']['title'] ?? ''));
        if ($title === '') $title = 'Imported form';
        $payload = [
            'title'       => mb_substr($title, 0, 255),
            'description' => mb_substr(trim((string)($file['form']['description'] ?? '')), 0, 2000),
            'is_active'   => 1,
            // Like a duplicate: not offered to customers until somebody publishes it.
            'is_portal_visible' => 0,
            'fields'      => [],
        ];

        $images = [];
        foreach ($fields as $i => $q) {
            if (!is_array($q)) {
                throw new ServiceError('validation', 'invalid_field', "Question " . ($i + 1) . " in the file is not a question.");
            }
            $cfg = $q['config'] ?? null;
            $cfg = is_array($cfg) ? $cfg : [];
            // Never from the file: a path would name a file on THIS install that the
            // importer did not upload. The bytes below are stored fresh instead.
            unset($cfg['image_path'], $cfg['image_name'], $cfg['image_max']);
            // Pointers must be positions. A bare number in a file is another install's
            // id, which validateFields() would read as an id on this form - refused here.
            foreach (($cfg['visible_if']['rules'] ?? []) as $rule) {
                if (!is_array($rule) || !self::isPos($rule['field'] ?? null)) {
                    throw new ServiceError('validation', 'invalid_field', "Question " . ($i + 1) . " has a condition that does not point at a question in the file.");
                }
            }
            foreach (($cfg['calc_lines'] ?? []) as $l) {
                foreach (['field', 'times'] as $k) {
                    if (is_array($l) && isset($l[$k]) && $l[$k] !== '' && $l[$k] !== null && !self::isPos($l[$k])) {
                        throw new ServiceError('validation', 'invalid_field', "Question " . ($i + 1) . " has a total that does not point at a question in the file.");
                    }
                }
                if (is_array($l) && ($l['kind'] ?? '') === 'item') {
                    throw new ServiceError('validation', 'invalid_field', "Question " . ($i + 1) . " has a total line that names a catalogue item.");
                }
            }
            $payload['fields'][] = [
                'field_type'  => (string)($q['field_type'] ?? ''),
                'label'       => (string)($q['label'] ?? ''),
                'options'     => isset($q['options']) && is_array($q['options']) ? array_values(array_map('strval', $q['options'])) : null,
                'is_required' => !empty($q['is_required']),
                'config'      => $cfg ?: null,
            ];
            if (($q['field_type'] ?? '') === 'image' && isset($q['image']['data']) && is_string($q['image']['data'])) {
                $bytes = base64_decode($q['image']['data'], true);
                if ($bytes !== false && $bytes !== '') {
                    $images[$i] = [
                        'name'  => (string)($q['image']['name'] ?? 'image'),
                        'max'   => isset($q['image']['max']) ? (int)$q['image']['max'] : null,
                        'bytes' => $bytes,
                    ];
                }
            }
        }

        $left = [];
        foreach ((array)($file['left_out'] ?? []) as $l) {
            if (!is_array($l)) continue;
            $code = (string)($l['code'] ?? '');
            if (!in_array($code, self::FORM_LEVEL, true) && !in_array($code, self::FIELD_LEVEL, true)) continue;
            $entry = ['code' => $code];
            if (isset($l['field']) && is_string($l['field'])) $entry['field'] = mb_substr($l['field'], 0, 255);
            $left[] = $entry;
        }

        return [
            'payload'  => $payload,
            'images'   => $images,
            'layout'   => isset($file['layout']) && is_array($file['layout']) ? $file['layout'] : null,
            'left_out' => self::uniqueLeft($left),
        ];
    }

    /**
     * The file's layout with every cell's position turned into the new question's id.
     * Shape-checked only; FormsService::layoutFor() reconciles it on every read anyway.
     *
     * @param array $layout   the file's layout {type, rows: [{cells: [{field: "idx:N"|null, width, rowspan}]}]}
     * @param array $idByPos  [position => new form_fields id]
     * @return ?array the layout to store, or null when there is nothing usable
     */
    public static function layoutForImport(array $layout, array $idByPos, int $maxRows): ?array
    {
        if (empty($layout['rows']) || !is_array($layout['rows'])) return null;
        $rows = [];
        foreach (array_slice($layout['rows'], 0, $maxRows) as $row) {
            if (!is_array($row) || !isset($row['cells']) || !is_array($row['cells'])) continue;
            $cells = [];
            foreach ($row['cells'] as $c) {
                if (!is_array($c)) continue;
                $ref = $c['field'] ?? null;
                $id = null;
                if ($ref !== null && $ref !== '') {
                    if (!self::isPos($ref)) continue;
                    $p = (int)substr((string)$ref, 4);
                    if (!isset($idByPos[$p])) continue;
                    $id = (int)$idByPos[$p];
                }
                $cells[] = ['field' => $id, 'width' => (int)($c['width'] ?? 12), 'rowspan' => max(1, (int)($c['rowspan'] ?? 1))];
            }
            if ($cells) $rows[] = ['cells' => $cells];
        }
        if (!$rows) return null;
        return ['type' => (($layout['type'] ?? '') === 'grid') ? 'grid' : 'flow', 'rows' => $rows];
    }

    /** The stored layout with ids turned into positions, or null when there is none. */
    private static function layoutForFile($stored, array $pos): ?array
    {
        if ($stored === null || $stored === '') return null;
        $layout = is_string($stored) ? json_decode($stored, true) : $stored;
        if (!is_array($layout) || empty($layout['rows']) || !is_array($layout['rows'])) return null;
        $rows = [];
        foreach ($layout['rows'] as $row) {
            if (!is_array($row) || !isset($row['cells']) || !is_array($row['cells'])) continue;
            $cells = [];
            foreach ($row['cells'] as $c) {
                if (!is_array($c)) continue;
                $fid = (int)($c['field'] ?? 0);
                if ($fid > 0 && !isset($pos[$fid])) continue;   // a removed question
                $cells[] = [
                    'field'   => $fid > 0 ? 'idx:' . $pos[$fid] : null,
                    'width'   => (int)($c['width'] ?? 12),
                    'rowspan' => max(1, (int)($c['rowspan'] ?? 1)),
                ];
            }
            if ($cells) $rows[] = ['cells' => $cells];
        }
        return $rows ? ['type' => (($layout['type'] ?? '') === 'grid') ? 'grid' : 'flow', 'rows' => $rows] : null;
    }

    /** True for a position pointer, "idx:N". */
    private static function isPos($ref): bool
    {
        return is_string($ref) && preg_match('/^idx:[0-9]{1,4}$/', $ref) === 1;
    }

    /** One entry per code + question, in the order first seen. */
    private static function uniqueLeft(array $left): array
    {
        $seen = [];
        $out = [];
        foreach ($left as $l) {
            $k = $l['code'] . '|' . ($l['field'] ?? '');
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = $l;
        }
        return $out;
    }
}
