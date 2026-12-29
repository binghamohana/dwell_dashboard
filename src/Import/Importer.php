<?php
declare(strict_types=1);

namespace Dwell\Import;

use Dwell\Celebrations\Rules;
use Dwell\Core\AppError;
use Dwell\Core\Audit;
use Dwell\Core\Db;
use Dwell\Core\Settings;
use Dwell\Core\Time;
use Dwell\Core\Util;
use Dwell\Employees\Employees;
use Dwell\Org\Organization;

/**
 * Spreadsheet import with preview and explicit approval.
 *
 *  1. upload():  the file is read, then deleted; its rows are held in the database only until the
 *                import is applied or discarded.
 *  2. preview(): every row is matched (HR ID → work email → name) and compared with what is saved.
 *                Nothing is written. Unknown companies/divisions must be matched to records or
 *                created; duplicates and ambiguous matches need a decision, and so does a new name
 *                that is nearly the same as a saved one; records marked "verified" are protected:
 *                their changes are skipped unless explicitly approved.
 *  3. apply():   only the plan the administrator saw (checked by a hash) is applied, in one
 *                transaction, with every change in the audit log.
 *
 * Blank cells never erase saved data, impossible dates are flagged "needs review" instead of
 * being used, and past employees are skipped unless they are already in Dwell Central. Someone whose
 * last day is still ahead stays on the team until it has passed; a last day the file doesn't give is
 * flagged to confirm, never made up.
 */
final class Importer
{
    public const FIELDS = [
        'name'               => ['Full name', ['employee name', 'name', 'full name', 'employee', 'legal name', 'employee full name']],
        'first_name'         => ['First name', ['first name', 'first', 'given name', 'legal first name']],
        'last_name'          => ['Last name', ['last name', 'last', 'surname', 'family name', 'legal last name']],
        'preferred_name'     => ['Preferred name', ['preferred name', 'preferred first name', 'nickname', 'goes by']],
        'hr_id'              => ['Employee ID', ['employee id', 'employee number', 'employee no', 'emp id', 'hr id', 'file number', 'associate id', 'id']],
        'work_email'         => ['Work email', ['work email', 'email', 'email address', 'business email', 'company email']],
        'job_title'          => ['Job title', ['job title', 'title', 'position', 'position title']],
        'department'         => ['Department', ['department', 'dept', 'department name']],
        'status'             => ['Status', ['employee status', 'status', 'employment status']],
        'term_date'          => ['Last day', ['last day', 'last day worked', 'last day of work', 'last day of employment', 'last working day', 'term date', 'termination date', 'separation date', 'end date']],
        'company'            => ['Company / legal entity', ['company name', 'company', 'entity', 'legal entity', 'employer']],
        'division'           => ['Property / division', ['division', 'property', 'location', 'site', 'community', 'property name', 'property office', 'primary property', 'property or office']],
        'hire_date'          => ['Hire date', ['client hire date', 'hire date', 'most recent hire date', 'rehire date', 'start date', 'date of hire']],
        'original_hire_date' => ['Original hire date', ['original hire date', 'first hire date', 'seniority date']],
        'classification'     => ['Classification', ['classification', 'employment type', 'worker type', 'employee type']],
        'birth'              => ['Birthday', ['birth', 'birth date', 'birthday', 'date of birth', 'dob']],
        'birth_month'        => ['Birth month', ['birth month', 'birthday month', 'month of birth']],
        'birth_day'          => ['Birth day', ['birth day', 'birthday day', 'day of birth']],
        'supervisor'         => ['Supervisor', ['supervisor', 'manager', 'reports to', 'supervisor name', 'manager name', 'supervisor email', 'manager email', 'direct supervisor']],
        'co_managers'        => ['Also reports to', ['also reports to', 'joint managers', 'joint supervisors', 'other managers', 'additional managers']],
        'dotted_line'        => ['Dotted-line manager', ['dotted line manager', 'dotted line', 'dotted line supervisor']],
        'placement_note'     => ['Placement to confirm', ['placement to confirm', 'placement note', 'placement']],
    ];

    private const LABELS = [
        'first_name' => 'First name', 'last_name' => 'Last name', 'preferred_name' => 'Preferred name', 'hr_id' => 'Employee ID',
        'work_email' => 'Work email', 'job_title' => 'Job title', 'department_id' => 'Department', 'entity_id' => 'Legal entity',
        'property_id' => 'Property', 'status' => 'Status', 'term_date' => 'Last day', 'hire_date' => 'Hire date',
        'original_hire_date' => 'Original hire date', 'classification' => 'Classification', 'birthday' => 'Birthday',
        'birth_year' => 'Birth year', 'supervisor_id' => 'Supervisor', 'hire_status' => 'Hire date check', 'dotted_line_id' => 'Dotted-line manager',
        'placement_note' => 'Placement to confirm',
    ];

    private const VALUE_TABLES = ['entity' => 'entities', 'property' => 'properties', 'department' => 'departments'];

    // ---------------------------------------------------------------- 1. upload

    public static function upload(array $user, array $file): int
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new AppError(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'That file is larger than the server allows.' : 'The upload didn’t arrive. Please try again.');
        }
        $tmp = (string) $file['tmp_name'];
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp)) {
            throw new AppError('The upload didn’t arrive. Please try again.');
        }
        $name = Util::cleanText(basename((string) ($file['name'] ?? 'import.xlsx')), 190);
        try {
            $book = SpreadsheetReader::read($tmp, $name);
            $hash = hash_file('sha256', $tmp);
        } finally {
            @unlink($tmp); // the file itself is never kept
        }
        $sheets = [];
        $first = null;
        foreach ($book['sheets'] as $sheetName => $rows) {
            $h = self::detectHeader($rows);
            $sheets[] = ['name' => (string) $sheetName, 'header_row' => $h === null ? null : $h + 1, 'rows' => $h === null ? 0 : count(array_filter(array_slice($rows, $h + 1), [self::class, 'hasData']))];
            if ($first === null && $h !== null) {
                $first = (string) $sheetName;
            }
        }
        if ($first === null) {
            throw new AppError('No sheet in that file has a header row with an employee name column (for example “Employee Name” or “First Name” + “Last Name”).');
        }
        $id = Db::insert('imports', [
            'user_id'    => $user['id'],
            'file_name'  => $name,
            'file_hash'  => $hash,
            'sheets'     => Util::json($sheets),
            'sheet'      => $first,
            'rows_json'  => Util::json(['date1904' => $book['date1904'], 'sheets' => $book['sheets']]),
            'decisions'  => Util::json(['sheet' => $first]),
            'status'     => 'preview',
            'created_at' => Time::nowDb(),
        ]);
        Audit::log('import_upload', 'import', $id, "Uploaded $name for import (preview only)");
        return $id;
    }

    public static function hasData(array $row): bool
    {
        foreach ($row as $v) {
            if ($v !== null && trim((string) $v) !== '') {
                return true;
            }
        }
        return false;
    }

    private static function headerKey(mixed $v): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $v)) ?? '');
    }

    /** Index of the header row (the row with the most recognizable column names). */
    public static function detectHeader(array $rows): ?int
    {
        $best = null;
        $bestScore = 1;
        foreach (array_slice($rows, 0, 15, true) as $i => $row) {
            $map = self::mapColumns($row);
            if (!isset($map['name']) && !isset($map['first_name'])) {
                continue;
            }
            if (count($map) > $bestScore) {
                $best = $i;
                $bestScore = count($map);
            }
        }
        return $best;
    }

    /** field => column index for a header row. */
    public static function mapColumns(array $header): array
    {
        $map = [];
        foreach ($header as $i => $cell) {
            $k = self::headerKey($cell);
            if ($k === '') {
                continue;
            }
            foreach (self::FIELDS as $field => [, $synonyms]) {
                if (!isset($map[$field]) && in_array($k, $synonyms, true)) {
                    $map[$field] = $i;
                    break;
                }
            }
        }
        if (isset($map['first_name'], $map['last_name'])) {
            unset($map['name']);
        }
        return $map;
    }

    // ---------------------------------------------------------------- 2. preview

    private static function load(int $id): array
    {
        $imp = Db::one('SELECT * FROM imports WHERE id = ?', [$id]);
        if (!$imp) {
            throw AppError::notFound();
        }
        return $imp;
    }

    /** Build the plan for an import with the given decisions. Nothing is written except the decisions. */
    public static function preview(int $id, ?array $decisions = null): array
    {
        $imp = self::load($id);
        if ($imp['status'] !== 'preview' || $imp['rows_json'] === null) {
            throw new AppError('This import has already been ' . ($imp['status'] === 'applied' ? 'applied' : 'closed') . '.');
        }
        $decisions = $decisions ?? Util::decode($imp['decisions'], []);
        $plan = self::plan($imp, $decisions);
        Db::update('imports', ['decisions' => Util::json($decisions), 'sheet' => $plan['sheet'], 'summary' => Util::json($plan['summary'])], 'id = :id', ['id' => $id]);
        return $plan;
    }

    /**
     * The full plan. Rows: create | update | unchanged | protected | skip | error | duplicate | ambiguous.
     */
    public static function plan(array $imp, array $decisions): array
    {
        $book = Util::decode($imp['rows_json'], []);
        $sheets = Util::decode($imp['sheets'], []);
        $sheet = (string) ($decisions['sheet'] ?? $imp['sheet']);
        if (!isset($book['sheets'][$sheet])) {
            $sheet = (string) $imp['sheet'];
        }
        $rows = $book['sheets'][$sheet] ?? [];
        $date1904 = !empty($book['date1904']);
        $headerIndex = self::detectHeader($rows);
        if ($headerIndex === null) {
            throw new AppError('No header row with an employee name column was found on “' . $sheet . '”. Choose another sheet.');
        }
        $header = $rows[$headerIndex];
        $columns = self::mapColumns($header);
        foreach ((array) ($decisions['columns'] ?? []) as $field => $col) {
            if (isset(self::FIELDS[$field])) {
                if ($col === '' || $col === null) {
                    unset($columns[$field]);
                } elseif (isset($header[(int) $col])) {
                    $columns[$field] = (int) $col;
                }
            }
        }
        $includeTerminated = !empty($decisions['include_terminated']);
        $rowDecisions = (array) ($decisions['rows'] ?? []);
        $org = OrgSheets::plan($book['sheets'] ?? []);
        $storeYear = (bool) Settings::get('store_birth_year');
        $today = Time::today();

        // ---- saved people, for matching
        $byKey = [];
        $byEmail = [];
        $byHr = [];
        foreach (Employees::rows() as $r) {
            foreach (array_unique([Util::nameKey($r['first_name'] . ' ' . $r['last_name']), $r['preferred_name'] ? Util::nameKey($r['preferred_name'] . ' ' . $r['last_name']) : '']) as $k) {
                if ($k !== '') {
                    $byKey[$k][] = $r['id'];
                }
            }
            if ($r['work_email']) {
                $byEmail[$r['work_email']] = $r['id'];
            }
            if ($r['hr_id']) {
                $byHr[$r['hr_id']] = $r['id'];
            }
        }

        // ---- pass 1: read and normalize every row
        $parsed = [];
        $values = ['entity' => [], 'property' => [], 'department' => []];
        foreach ($rows as $i => $row) {
            if ($i <= $headerIndex || !self::hasData($row)) {
                continue;
            }
            $cell = static fn ($f) => isset($columns[$f]) ? ($row[$columns[$f]] ?? null) : null;
            $p = self::normalizeRow($cell, $columns, $date1904, $storeYear, $today);
            $p['row'] = $i + 1;
            // Only values on rows that will be imported need a decision (not skipped past employees).
            $known = (!empty($p['data']['hr_id']) && isset($byHr[$p['data']['hr_id']]))
                || (!empty($p['data']['work_email']) && isset($byEmail[$p['data']['work_email']]))
                || isset($byKey[$p['key']]) || ($p['alt_key'] && isset($byKey[$p['alt_key']]));
            $relevant = !$p['error'] && ($p['data']['status'] !== 'terminated' || $includeTerminated || $known);
            foreach ($relevant ? ['entity' => 'company', 'property' => 'division', 'department' => 'department'] : [] as $kind => $f) {
                $raw = $p['raw'][$f] ?? null;
                if ($raw !== null && $raw !== '') {
                    $k = Organization::key((string) $raw);
                    $values[$kind][$k]['spellings'][(string) $raw] = ($values[$kind][$k]['spellings'][(string) $raw] ?? 0) + 1;
                    $values[$kind][$k]['rows'] = ($values[$kind][$k]['rows'] ?? 0) + 1;
                }
            }
            $parsed[] = $p;
        }

        // Saved people no row names exactly: only these can be "the same person, spelled differently".
        $exact = [];
        foreach ($parsed as $p) {
            foreach (array_merge([$byHr[$p['data']['hr_id'] ?? ''] ?? null, $byEmail[$p['data']['work_email'] ?? ''] ?? null], $byKey[$p['key']] ?? [], $byKey[$p['alt_key'] ?? ''] ?? []) as $found) {
                $exact[$found ?? 0] = true;
            }
        }
        $unnamed = array_diff_key(Employees::rows(), $exact);

        // ---- values: match to saved records, or use the administrator's choice
        $valueDecisions = (array) ($decisions['values'] ?? []);
        $valueList = [];
        $resolved = ['entity' => [], 'property' => [], 'department' => []];
        $unresolved = 0;
        foreach ($values as $kind => $list) {
            $table = self::VALUE_TABLES[$kind];
            // Spellings that differ only by "LLC", "Inc." or punctuation share one suggestion (the most used one).
            $groups = [];
            foreach ($list as $k => $info) {
                $base = self::baseKey((string) $k);
                $groups[$base] = isset($groups[$base]) && $groups[$base]['rows'] >= $info['rows'] ? $groups[$base] : ['rows' => $info['rows'], 'spelling' => (string) array_key_first($info['spellings'])];
            }
            foreach ($list as $k => $info) {
                arsort($info['spellings']);
                $spelling = (string) array_key_first($info['spellings']);
                $match = Organization::match($table, $spelling);
                $choice = $valueDecisions[$kind][$k] ?? null;
                $entry = ['kind' => $kind, 'key' => (string) $k, 'value' => $spelling, 'rows' => $info['rows'], 'matched' => $match,
                    'suggestion' => self::suggest($kind, $groups[self::baseKey((string) $k)]['spelling']), 'choice' => $choice];
                $fromSheet = $org['lookup'][$kind][$k] ?? null;
                if ($fromSheet) {
                    // Listed on the template's organization sheet
                    $resolved[$kind][$k] = $fromSheet;
                    $entry['status'] = 'template';
                } elseif ($match && (!$choice || ($choice['action'] ?? '') === 'auto')) {
                    $resolved[$kind][$k] = ['id' => $match, 'name' => Organization::get($table, $match)['name']];
                    $entry['status'] = 'matched';
                } elseif (($choice['action'] ?? '') === 'map' && Organization::get($table, (int) ($choice['id'] ?? 0))) {
                    $resolved[$kind][$k] = ['id' => (int) $choice['id'], 'name' => Organization::get($table, (int) $choice['id'])['name']];
                    $entry['status'] = 'mapped';
                } elseif (($choice['action'] ?? '') === 'new' && trim((string) ($choice['name'] ?? '')) !== '') {
                    $resolved[$kind][$k] = ['id' => 'new:' . $kind . ':' . $k, 'name' => Util::cleanText($choice['name'], 160)];
                    $entry['status'] = 'new';
                } elseif (($choice['action'] ?? '') === 'none') {
                    $resolved[$kind][$k] = ['id' => null, 'name' => null];
                    $entry['status'] = 'ignored';
                } else {
                    $entry['status'] = 'needs_choice';
                    $unresolved++;
                }
                $valueList[] = $entry;
            }
        }

        // ---- pass 2: match people
        $seenInFile = [];
        $planRows = [];
        $matchedIds = [];
        foreach ($parsed as $p) {
            $dec = (array) ($rowDecisions[(string) $p['row']] ?? []);
            $out = ['row' => $p['row'], 'name' => $p['display'], 'issues' => $p['issues'], 'action' => null, 'employee_id' => null,
                'match_by' => null, 'changes' => [], 'fields' => [], 'decision' => $dec ?: null];
            if ($p['error']) {
                $out['action'] = 'error';
                $out['issues'][] = $p['error'];
                $planRows[] = $out;
                continue;
            }
            $fileKey = $p['data']['hr_id'] ?? $p['data']['work_email'] ?? $p['key'];
            if (isset($seenInFile[$fileKey]) && ($dec['match'] ?? null) !== 'new') {
                $out['action'] = 'duplicate';
                $out['issues'][] = 'Same person as row ' . $seenInFile[$fileKey] . ' (only the first row is used)';
                $planRows[] = $out;
                continue;
            }
            $seenInFile[$fileKey] = $p['row'];

            // Who is this?
            $candidates = [];
            if (!empty($p['data']['hr_id']) && isset($byHr[$p['data']['hr_id']])) {
                $candidates = [$byHr[$p['data']['hr_id']]];
                $out['match_by'] = 'Employee ID';
            } elseif (!empty($p['data']['work_email']) && isset($byEmail[$p['data']['work_email']])) {
                $candidates = [$byEmail[$p['data']['work_email']]];
                $out['match_by'] = 'work email';
            } else {
                $candidates = array_values(array_unique(array_merge($byKey[$p['key']] ?? [], $p['alt_key'] ? ($byKey[$p['alt_key']] ?? []) : [])));
                $out['match_by'] = $candidates ? 'name' : null;
            }
            if (isset($dec['match'])) {
                if ($dec['match'] === 'new') {
                    $candidates = [];
                    $out['match_by'] = null;
                } elseif (Employees::row((int) $dec['match'])) {
                    $candidates = [(int) $dec['match']];
                    $out['match_by'] = 'your choice';
                }
            }
            $similar = !$candidates && !isset($dec['match']) && empty($dec['skip']) && ($p['data']['status'] !== 'terminated' || $includeTerminated)
                ? self::similar($p, $unnamed) : [];
            if (count($candidates) > 1 || $similar) {
                $out['action'] = 'ambiguous';
                $out['similar'] = (bool) $similar;
                $out['candidates'] = array_map(static fn ($cid) => ['id' => $cid, 'name' => Employees::legalName(Employees::row($cid)), 'code' => Employees::row($cid)['code'],
                    'past' => Employees::row($cid)['status'] === 'terminated'], $similar ?: $candidates);
                $out['issues'][] = $similar
                    ? 'Nobody saved has exactly this name, but one is close. Choose the saved person if it’s them (their name is corrected), or create a new person.'
                    : 'More than one saved person has this name. Choose who this is, or create a new person.';
                $planRows[] = $out;
                continue;
            }
            if ($candidates && isset($matchedIds[$candidates[0]])) {
                $out['action'] = 'duplicate';
                $out['issues'][] = 'Another row in this file is already ' . Employees::displayName(Employees::row($candidates[0])) . ' (only the first row is used)';
                $planRows[] = $out;
                continue;
            }

            // Resolve linked values for this row
            $data = $p['data'];
            $display = $p['display_fields'];
            $pending = false;
            foreach (['entity' => ['company', 'entity_id'], 'property' => ['division', 'property_id'], 'department' => ['department', 'department_id']] as $kind => [$f, $col]) {
                $raw = $p['raw'][$f] ?? null;
                if ($raw === null || $raw === '') {
                    continue;
                }
                $k = Organization::key((string) $raw);
                if (!array_key_exists($k, $resolved[$kind])) {
                    $pending = true;
                    continue;
                }
                if ($resolved[$kind][$k]['id'] !== null) {
                    $data[$col] = $resolved[$kind][$k]['id'];
                    $display[$col] = $resolved[$kind][$k]['name'];
                }
            }
            $out['fields'] = $display;
            $existingId = $candidates[0] ?? null;
            $saved = $existingId ? Employees::row($existingId) : null;
            if ($data['status'] === 'terminated' && empty($data['term_date']) && empty($saved['term_date']) && ($saved || $includeTerminated)) {
                $out['issues'][] = 'No last day in the file: it will be flagged to confirm';
            }

            if (!$existingId) {
                if ($data['status'] === 'terminated' && !$includeTerminated) {
                    $out['action'] = 'skip';
                    $out['skip_reason'] = 'Past employee who isn’t in Dwell Central yet. To add them, tick the box below';
                    $out['past_not_added'] = true;
                } elseif (!empty($dec['skip'])) {
                    $out['action'] = 'skip';
                    $out['skip_reason'] = 'Skipped by you';
                } else {
                    $out['action'] = 'create';
                    $out['data'] = $data;
                    if ($pending) {
                        $out['issues'][] = 'Waiting for a choice above (company, property or department)';
                    }
                }
                $planRows[] = $out;
                continue;
            }

            // Compare with the saved record. Blank cells never erase saved values.
            $before = $saved;
            $matchedIds[$existingId] = true;
            if ($data['status'] === 'terminated' && $before['status'] !== 'terminated' && empty($data['term_date']) && $before['term_date']) {
                $out['issues'][] = 'Their last day is ' . self::day($before['term_date']) . ': they stay on the team until it has passed';
                $data['status'] = $before['status'];
            } elseif ($data['status'] !== 'terminated' && $before['status'] === 'terminated') {
                $out['issues'][] = 'They’re in Past employees now: applying this brings them back to the team';
            }
            $out['employee_id'] = $existingId;
            $out['code'] = $before['code'];
            $changes = [];
            $set = [];
            foreach ($data as $field => $value) {
                if (in_array($field, ['birth_month', 'birth_day', 'birthday_status', 'birth_year', 'hire_status'], true) || $value === null || $value === '') {
                    continue;
                }
                $isNew = is_string($value) && str_starts_with($value, 'new:');
                if (!$isNew && (string) $before[$field] === (string) $value) {
                    continue;
                }
                if (in_array($field, ['first_name', 'last_name', 'preferred_name'], true) && mb_strtolower((string) $before[$field]) === mb_strtolower((string) $value)) {
                    continue; // only letter case differs; keep the saved spelling
                }
                $set[$field] = $value;
                $changes[] = ['field' => $field, 'label' => self::LABELS[$field] ?? $field, 'from' => self::show($field, $before[$field]), 'to' => $display[$field] ?? self::show($field, $value)];
            }
            // Hire date check: a new date carries its own check; for the same date an administrator's "ok" is kept.
            if (isset($set['hire_date'])) {
                $set['hire_status'] = $data['hire_status'];
            } elseif ($data['hire_date'] && $before['hire_status'] !== 'ok' && $data['hire_status'] === 'ok') {
                $set['hire_date'] = $data['hire_date'];
                $set['hire_status'] = 'ok';
                $changes[] = ['field' => 'hire_status', 'label' => 'Hire date check', 'from' => 'needs review', 'to' => 'ok'];
            }
            if ($data['hire_date'] && $before['hire_date'] && $data['hire_date'] < $before['hire_date']) {
                $out['issues'][] = 'The file has an earlier hire date than the saved record: it may be an older copy. Check before applying.';
            }
            // Rehire: a past employee is active again with a later hire date.
            if ($before['status'] === 'terminated' && $data['status'] !== 'terminated' && isset($set['hire_date'])
                && $before['hire_date'] && $before['hire_date'] < $data['hire_date'] && !$before['original_hire_date'] && empty($data['original_hire_date'])) {
                $set['original_hire_date'] = $before['hire_date'];
                $changes[] = ['field' => 'original_hire_date', 'label' => 'Original hire date', 'from' => '—', 'to' => self::day($before['hire_date'])];
                $out['issues'][] = 'Looks like a rehire: the earlier hire date is kept as the original hire date';
            }
            // Birthday
            if (isset($data['birth_month'])) {
                $same = $before['birth_month'] === $data['birth_month'] && $before['birth_day'] === $data['birth_day'];
                if ($data['birthday_status'] === 'needs_review' && $before['birthday_status'] === 'ok') {
                    $out['issues'][] = 'The file’s birthday looks wrong; the saved birthday is kept';
                } elseif (!$same || $before['birthday_status'] !== $data['birthday_status']) {
                    $set['birth_month'] = $data['birth_month'];
                    $set['birth_day'] = $data['birth_day'];
                    $set['birthday_status'] = $data['birthday_status'];
                    $changes[] = ['field' => 'birthday', 'label' => 'Birthday',
                        'from' => $before['birth_month'] ? Time::fmtMonthDay($before['birth_month'], $before['birth_day']) . ($before['birthday_status'] === 'needs_review' ? ' (needs review)' : '') : '—',
                        'to' => Time::fmtMonthDay($data['birth_month'], $data['birth_day']) . ($data['birthday_status'] === 'needs_review' ? ' (needs review)' : '')];
                }
                if ($storeYear && isset($data['birth_year']) && $data['birthday_status'] === 'ok' && $before['birth_year'] !== $data['birth_year']) {
                    $set['birth_year'] = $data['birth_year'];
                    $changes[] = ['field' => 'birth_year', 'label' => 'Birth year', 'from' => $before['birth_year'] ? 'saved' : '—', 'to' => 'updated'];
                }
            }
            if ($pending) {
                $out['issues'][] = 'Waiting for a choice above (company, property or department)';
            }
            $out['changes'] = $changes;
            $out['set'] = $set;
            if (!$changes) {
                $out['action'] = 'unchanged';
            } elseif (!empty($dec['skip'])) {
                $out['action'] = 'skip';
                $out['skip_reason'] = 'Skipped by you';
            } elseif ($before['verified_at'] && empty($dec['overwrite'])) {
                $out['action'] = 'protected';
                $out['issues'][] = 'This person’s record is verified. Tick “Approve changes” to apply them.';
            } else {
                $out['action'] = 'update';
                if ($before['verified_at']) {
                    $out['issues'][] = 'Verified record: changes approved by you';
                }
            }
            $planRows[] = $out;
        }

        // ---- people referred to by name or email: supervisors, dotted-line managers, property managers
        $fileByKey = [];
        foreach ($parsed as $p) {
            if (!$p['error']) {
                $fileByKey[$p['key']][] = $p['row'];
                if ($p['alt_key']) {
                    $fileByKey[$p['alt_key']][] = $p['row'];
                }
                if (!empty($p['data']['work_email'])) {
                    $fileByKey[$p['data']['work_email']][] = $p['row'];
                }
            }
        }
        $rowIndex = [];
        foreach ($planRows as $idx => $pr) {
            $rowIndex[$pr['row']] = $idx;
        }
        $kept = ['create', 'update', 'unchanged', 'protected'];
        /** A person (saved id, or "row:N" for someone this import creates), or null if not found / not unique. */
        $findPerson = static function (string $ref) use ($fileByKey, $rowIndex, &$planRows, $byEmail, $byKey, $kept) {
            $k = str_contains($ref, '@') ? strtolower(trim($ref)) : Util::nameKey($ref);
            $fileRows = array_values(array_unique($fileByKey[$k] ?? []));
            if (count($fileRows) === 1) {
                $t = $planRows[$rowIndex[$fileRows[0]]] ?? null;
                return $t && in_array($t['action'], $kept, true) ? ($t['employee_id'] ? (int) $t['employee_id'] : 'row:' . $t['row']) : null;
            }
            if ($fileRows) {
                return null;
            }
            $ids = str_contains($k, '@') ? (isset($byEmail[$k]) ? [$byEmail[$k]] : []) : array_values(array_unique($byKey[$k] ?? []));
            return count($ids) === 1 ? $ids[0] : null;
        };
        $personName = static fn ($target) => is_int($target) ? Employees::displayName(Employees::row($target)) : $planRows[$rowIndex[(int) substr($target, 4)]]['name'];
        /** Add a change to a saved person's row, which may have looked unchanged until now. */
        $addChange = static function (int $idx, string $field, string $from, string $to) use (&$planRows) {
            $planRows[$idx]['changes'][] = ['field' => $field, 'label' => self::LABELS[$field] ?? self::FIELDS[$field][0], 'from' => $from, 'to' => $to];
            if ($planRows[$idx]['action'] === 'unchanged') {
                $planRows[$idx]['action'] = Employees::row((int) $planRows[$idx]['employee_id'])['verified_at'] && empty($planRows[$idx]['decision']['overwrite']) ? 'protected' : 'update';
            }
        };

        $supervisorMissing = 0;
        foreach (['supervisor' => ['supervisor_id', 'supervisor_ref', 'Supervisor'], 'dotted_line' => ['dotted_line_id', 'dotted_ref', 'Dotted-line manager']] as $f => [$col, $refKey, $label]) {
            if (!isset($columns[$f])) {
                continue;
            }
            foreach ($parsed as $p) {
                $ref = trim((string) ($p['raw'][$f] ?? ''));
                if (!isset($rowIndex[$p['row']]) || $ref === '') {
                    continue;
                }
                $idx = $rowIndex[$p['row']];
                if (!in_array($planRows[$idx]['action'], $kept, true)) {
                    continue;
                }
                $target = $findPerson($ref);
                if ($target === null) {
                    $planRows[$idx]['issues'][] = "$label “{$ref}” wasn’t found (or matches more than one person)";
                    $supervisorMissing += $f === 'supervisor' ? 1 : 0;
                    continue;
                }
                if ($target === ($planRows[$idx]['employee_id'] ?: 'row:' . $p['row'])) {
                    $planRows[$idx]['issues'][] = "$label can’t be the person themselves";
                    continue;
                }
                $planRows[$idx][$refKey] = $target;
                $name = $personName($target);
                $planRows[$idx]['fields'][$col] = $name;
                $current = $planRows[$idx]['employee_id'] ? Employees::row((int) $planRows[$idx]['employee_id'])[$col] : null;
                if ($target !== $current && $planRows[$idx]['employee_id'] !== null) {
                    $addChange($idx, $col, $current ? Employees::displayName(Employees::row($current)) : '—', $name);
                }
            }
        }
        // Several people sharing the supervisor's role: "Also reports to", names separated by semicolons
        foreach (isset($columns['co_managers']) ? $parsed : [] as $p) {
            $refs = array_filter(array_map('trim', preg_split('/[;,\n&]+|\s+and\s+/i', (string) ($p['raw']['co_managers'] ?? '')) ?: []));
            $idx = $rowIndex[$p['row']] ?? null;
            if (!$refs || $idx === null || !in_array($planRows[$idx]['action'], $kept, true)) {
                continue;
            }
            $existing = $planRows[$idx]['employee_id'] ? (int) $planRows[$idx]['employee_id'] : null;
            $supervisor = $planRows[$idx]['supervisor_ref'] ?? ($existing ? Employees::row($existing)['supervisor_id'] : null);
            $targets = [];
            foreach ($refs as $ref) {
                $target = $findPerson($ref);
                if ($target === null) {
                    $planRows[$idx]['issues'][] = "Also reports to: “{$ref}” wasn’t found (or matches more than one person)";
                } elseif ($target !== $supervisor && $target !== ($existing ?? 'row:' . $p['row']) && !in_array($target, $targets, true)) {
                    $targets[] = $target;
                }
            }
            if ($targets && !$supervisor) {
                $planRows[$idx]['issues'][] = 'Also reports to needs a supervisor first (not imported)';
                continue;
            }
            $current = $existing ? (Employees::coManagers()[$existing] ?? []) : [];
            if (!$targets || (count($targets) === count($current) && !array_diff($targets, $current))) {
                continue;
            }
            $planRows[$idx]['co_refs'] = $targets;
            $names = implode(', ', array_map($personName, $targets));
            $planRows[$idx]['fields']['co_managers'] = $names;
            if ($existing) {
                $addChange($idx, 'co_managers', implode(', ', array_map($personName, $current)) ?: '—', $names);
            }
        }
        foreach ($org['records']['properties'] ?? [] as $i => $rec) {
            if (empty($rec['manager']) || $rec['action'] === 'error') {
                continue;
            }
            $target = $findPerson($rec['manager']);
            if ($target === null) {
                $org['records']['properties'][$i]['issues'][] = 'Property manager “' . $rec['manager'] . '” wasn’t found on the People sheet or in Dwell Central';
                continue;
            }
            $org['records']['properties'][$i]['manager_ref'] = $target;
            $current = $rec['id'] ? (Organization::get('properties', $rec['id'])['manager_id'] ?? null) : null;
            if ($target !== $current) {
                OrgSheets::addChange($org, 'properties', $i, 'manager_id', $current ? Employees::displayName(Employees::row($current)) : '—', $personName($target));
            }
        }
        // Who oversees each legal entity and department. The cell lists everyone; a label it leaves out is kept.
        foreach (array_keys(Organization::OVERSEEN) as $table) {
            foreach ($org['records'][$table] ?? [] as $i => $rec) {
                if (empty($rec['overseers']) || $rec['action'] === 'error') {
                    continue;
                }
                $current = $rec['id'] ? (Organization::get($table, $rec['id'])['overseers'] ?? []) : [];
                $labels = array_column($current, 'label', 'id');
                $refs = [];
                foreach ($rec['overseers'] as $o) {
                    $target = $findPerson($o['name']);
                    if ($target === null) {
                        $org['records'][$table][$i]['issues'][] = 'Overseen by: “' . $o['name'] . '” wasn’t found on the People sheet or in Dwell Central';
                    } else {
                        $refs[$target] = ['ref' => $target, 'label' => $o['label'] ?? (is_int($target) ? ($labels[$target] ?? null) : null)];
                    }
                }
                $refs = array_values($refs);
                if (!$refs || array_map(static fn ($r) => [$r['ref'], $r['label']], $refs) === array_map(static fn ($o) => [$o['id'], $o['label']], $current)) {
                    continue;
                }
                $org['records'][$table][$i]['overseer_refs'] = $refs;
                $list = static fn (array $names) => implode(', ', array_map(static fn ($n) => $n[0] . ($n[1] ? ' (' . $n[1] . ')' : ''), $names)) ?: '—';
                OrgSheets::addChange($org, $table, $i, 'overseers', $list(array_map(static fn ($o) => [$o['name'], $o['label']], $current)),
                    $list(array_map(static fn ($r) => [$personName($r['ref']), $r['label']], $refs)));
            }
        }

        // ---- people saved as current employees who are not in this file
        $missing = [];
        if (isset($columns['status'])) {
            $terminate = array_map('intval', (array) ($decisions['terminate_missing'] ?? []));
            foreach (Employees::rows() as $r) {
                if ($r['status'] !== 'terminated' && !isset($matchedIds[$r['id']])) {
                    $missing[] = ['id' => $r['id'], 'code' => $r['code'], 'name' => Employees::displayName($r), 'job_title' => $r['job_title'], 'term_date' => $r['term_date'],
                        'terminate' => in_array($r['id'], $terminate, true)];
                }
            }
        }

        $counts = array_fill_keys(['create', 'update', 'unchanged', 'protected', 'skip', 'error', 'duplicate', 'ambiguous'], 0);
        foreach ($planRows as $pr) {
            $counts[$pr['action']]++;
        }
        $review = 0;
        foreach ($planRows as $pr) {
            if (in_array($pr['action'], ['create', 'update'], true) && preg_grep('/needs review|looks wrong/i', $pr['issues'])) {
                $review++;
            }
        }
        $summary = $counts + [
            'rows'               => count($planRows),
            'values_unresolved'  => $unresolved,
            'missing_from_file'  => count($missing),
            'terminate_missing'  => count(array_filter($missing, static fn ($m) => $m['terminate'])),
            'needs_review'       => $review,
            'supervisor_missing' => $supervisorMissing,
            'org_changes'        => $org['counts']['create'] + $org['counts']['update'],
            'past_not_added'     => count(array_filter($planRows, static fn ($pr) => !empty($pr['past_not_added']))),
            // Everyone applying this moves to Past employees: rows that say so, and the ticked people who aren't in the file.
            'to_past'            => count(array_filter($planRows, static fn ($pr) => $pr['action'] === 'update' && ($pr['set']['status'] ?? null) === 'terminated'))
                + count(array_filter($missing, static fn ($m) => $m['terminate'] && !$m['term_date'])), // an upcoming last day is kept
        ];
        $ready = $unresolved === 0 && $counts['ambiguous'] === 0;
        $hashable = array_map(static fn ($pr) => [$pr['row'], $pr['action'], $pr['employee_id'], $pr['data'] ?? null, $pr['set'] ?? null, $pr['supervisor_ref'] ?? null, $pr['dotted_ref'] ?? null, $pr['co_refs'] ?? null], $planRows);
        $orgHash = [];
        foreach ($org['records'] as $table => $recs) {
            foreach ($recs as $rec) {
                $orgHash[] = [$table, $rec['row'], $rec['action'], $rec['id'], $rec['input'], $rec['manager_ref'] ?? null, $rec['links'], $rec['overseer_refs'] ?? null];
            }
        }
        $previous = Db::one("SELECT id, created_at, status FROM imports WHERE file_hash = ? AND id <> ? AND status = 'applied' ORDER BY id DESC LIMIT 1", [$imp['file_hash'], $imp['id']]);

        return [
            'id'          => (int) $imp['id'],
            'file_name'   => $imp['file_name'],
            'sheet'       => $sheet,
            'sheets'      => $sheets,
            'header_row'  => $headerIndex + 1,
            'columns'     => array_map(static fn ($f, $i) => ['field' => $f, 'label' => self::FIELDS[$f][0], 'index' => $i, 'header' => (string) $header[$i]], array_keys($columns), array_values($columns)),
            'headers'     => array_map(static fn ($h) => (string) $h, $header),
            'ignored'     => array_values(array_filter(array_map(static fn ($h, $i) => in_array($i, $columns, true) || trim((string) $h) === '' ? null : (string) $h, $header, array_keys($header)))),
            'values'      => $valueList,
            'rows'        => array_map(static function ($pr) {
                unset($pr['data'], $pr['set']);
                return $pr;
            }, $planRows),
            'missing'     => $missing,
            'summary'     => $summary,
            'ready'       => $ready,
            'decisions'   => $decisions,
            'hash'        => hash('sha256', Util::json([$hashable, $missing, $resolved, $orgHash])),
            'org'         => ['present' => $org['present'], 'records' => array_map(static fn ($recs) => array_map(static function ($r) {
                unset($r['input'], $r['links'], $r['overseers'], $r['overseer_refs']);
                $r['changes'] = array_map(static fn ($c) => $c + ['label' => OrgSheets::LABELS[$c['field']] ?? $c['field']], $r['changes']);
                return $r;
            }, $recs), $org['records']), 'counts' => $org['counts']],
            '_org'        => $org,
            'previously_applied' => $previous,
            '_rows'       => $planRows,
            '_resolved'   => $resolved,
        ];
    }

    /** Turn one spreadsheet row into clean values, issues and a matching key. */
    private static function normalizeRow(callable $cell, array $columns, bool $date1904, bool $storeYear, string $today): array
    {
        $issues = [];
        $raw = [];
        foreach (array_keys(self::FIELDS) as $f) {
            $v = $cell($f);
            if (is_float($v) && floor($v) === $v && $f !== 'birth' && !str_contains($f, 'date')) {
                $v = (string) (int) $v; // 750.0 → "750", 1099.0 → "1099"
            }
            $raw[$f] = is_string($v) ? Util::cleanText($v, 190) : $v;
        }

        // Names: "Brizeida "Brisa" Gonzalez Esquivel" → first Brizeida, preferred Brisa, last Gonzalez Esquivel
        $preferred = Util::nullable($raw['preferred_name'] ?? null);
        if (isset($columns['first_name'])) {
            $first = (string) ($raw['first_name'] ?? '');
            $last = (string) ($raw['last_name'] ?? '');
        } else {
            $full = (string) ($raw['name'] ?? '');
            if (preg_match('/["“”(]([^"“”()]+)["“”)]/u', $full, $m)) {
                $preferred = $preferred ?? trim($m[1]);
                $full = trim(preg_replace('/\s*["“”(][^"“”()]+["“”)]\s*/u', ' ', $full) ?? $full);
            }
            $full = preg_replace('/\s+/u', ' ', trim($full)) ?? '';
            $parts = explode(' ', $full, 2);
            $first = $parts[0] ?? '';
            $last = $parts[1] ?? '';
        }
        $caps = $first !== '' && mb_strtoupper($first . $last) === $first . $last && preg_match('/\p{L}/u', $first . $last);
        if ($caps) {
            $first = Util::titleCase($first);
            $last = Util::titleCase($last);
            if ($preferred) {
                $preferred = Util::titleCase($preferred);
            }
            $issues[] = 'Name was in capitals; saved as “' . trim("$first $last") . '”';
        }
        $display = trim(($preferred ?: $first) . ' ' . $last);
        $error = $first === '' ? 'No name in this row' : null;

        // Status
        $status = 'active';
        if (isset($columns['status'])) {
            $s = strtolower(trim((string) ($raw['status'] ?? '')));
            $status = match (true) {
                $s === '' => 'active',
                in_array($s, ['active', 'a', 'act', 'current', 'employed'], true) => 'active',
                in_array($s, ['terminated', 'term', 'termed', 'inactive', 't', 'separated', 'former', 'former employee', 'past', 'past employee', 'left'], true) => 'terminated',
                in_array($s, ['leave', 'on leave', 'loa', 'leave of absence'], true) => 'leave',
                default => '?',
            };
            if ($s === '') {
                $issues[] = 'No status; treated as active';
            }
            if ($status === '?') {
                $error = $error ?? 'Unknown status “' . $raw['status'] . '”';
                $status = 'active';
            }
        }

        $data = [
            'first_name' => $first,
            'last_name'  => $last,
            'status'     => $status,
        ];
        if ($preferred) {
            $data['preferred_name'] = $preferred;
        }
        if (!empty($raw['hr_id'])) {
            $data['hr_id'] = (string) $raw['hr_id'];
        }
        if (!empty($raw['work_email'])) {
            $email = Util::normalizeEmail($raw['work_email']);
            if ($email && Util::isValidEmail($email)) {
                $data['work_email'] = $email;
            } else {
                $issues[] = 'Work email “' . $raw['work_email'] . '” isn’t valid (not imported)';
            }
        }
        if (!empty($raw['job_title'])) {
            $data['job_title'] = (string) $raw['job_title'];
        }

        // Classification ("Vendor" and 1099 companies are contractors)
        $class = strtolower(trim((string) ($raw['classification'] ?? '')));
        $company = (string) ($raw['company'] ?? '');
        if ($class !== '') {
            $data['classification'] = match (true) {
                in_array($class, ['full time', 'full-time', 'fulltime', 'ft'], true) => 'full_time',
                in_array($class, ['part time', 'part-time', 'parttime', 'pt'], true) => 'part_time',
                in_array($class, ['vendor', 'contractor', 'independent contractor', '1099', '1099 contractor', '1099 independent contractor', 'contractor / vendor', 'contractor/vendor', 'contractor or vendor'], true) => 'contractor',
                in_array($class, ['temp', 'temporary', 'seasonal'], true) => 'temporary',
                default => 'other',
            };
        } elseif (preg_match('/\b1099\b/', $company)) {
            $data['classification'] = 'contractor';
        }

        // Dates
        $hire = SpreadsheetReader::toDate($raw['hire_date'] ?? null, $date1904);
        $orig = SpreadsheetReader::toDate($raw['original_hire_date'] ?? null, $date1904);
        $term = SpreadsheetReader::toDate($raw['term_date'] ?? null, $date1904);
        foreach (['hire_date' => $hire, 'original_hire_date' => $orig, 'term_date' => $term] as $f => $v) {
            if ($v !== null && str_starts_with($v, '0000')) {
                $issues[] = self::LABELS[$f] . ' has no year (not imported)';
                $$f = null;
            } elseif ($v === null && ($raw[$f] ?? null) !== null && trim((string) $raw[$f]) !== '') {
                $issues[] = self::LABELS[$f] . ' “' . $raw[$f] . '” wasn’t understood (not imported)';
            }
        }
        $hire = $hire !== null && str_starts_with($hire, '0000') ? null : $hire;
        $orig = $orig !== null && str_starts_with($orig, '0000') ? null : $orig;
        $term = $term !== null && str_starts_with($term, '0000') ? null : $term;
        $data['hire_date'] = $hire;
        $data['hire_status'] = $hire ? 'ok' : 'missing';
        if ($hire && $hire > Time::addDays($today, 120)) {
            $data['hire_status'] = 'needs_review';
            $issues[] = 'Hire date is far in the future (needs review)';
        } elseif ($hire && $hire > $today) {
            $issues[] = 'Starts on ' . $hire . ' (celebrations begin after the start date)';
        }
        if ($hire && $hire < '1950-01-01') {
            $data['hire_status'] = 'needs_review';
            $issues[] = 'Hire date is before 1950 (needs review)';
        }
        if ($orig && $hire && $orig < $hire) {
            $data['original_hire_date'] = $orig;
        }
        if ($term && $status !== 'terminated' && $term < $today) {
            $issues[] = 'Marked ' . lcfirst(Employees::STATUSES[$status]) . ', but the last day given (' . self::day($term) . ') has passed: that date isn’t imported. Check with HR';
        } elseif ($term) {
            $data['term_date'] = $term;
            if ($term >= $today) {
                $issues[] = 'Last day ' . self::day($term) . ': on the team through that day, then a past employee';
                $data['status'] = $status = $status === 'terminated' ? 'active' : $status;
            }
        }
        if (!empty($raw['placement_note'])) {
            $data['placement_note'] = (string) $raw['placement_note'];
        }

        // Birthday: month and day are kept; the year only checks plausibility (and is kept only if allowed)
        $birthRaw = $raw['birth'] ?? null;
        $birth = SpreadsheetReader::toDate($birthRaw, $date1904);
        if ($birth !== null) {
            [$by, $bm, $bd] = array_map('intval', explode('-', $birth));
            $data['birth_month'] = $bm;
            $data['birth_day'] = $bd;
            $data['birthday_status'] = 'ok';
            if ($by > 0) {
                $problem = null;
                if ($birth > $today) {
                    $problem = 'Birth date is in the future';
                } elseif ($hire && $birth >= $hire) {
                    $problem = 'Birth date is on or after the hire date';
                } elseif ($hire && Rules::serviceYears($birth, $hire) < 14) {
                    $problem = 'Would have been ' . Rules::serviceYears($birth, $hire) . ' when hired';
                } elseif (Rules::serviceYears($birth, $today) > 100) {
                    $problem = 'Would be over 100 years old';
                }
                if ($problem) {
                    $data['birthday_status'] = 'needs_review';
                    $issues[] = $problem . ': birthday needs review and won’t be celebrated until fixed';
                } elseif ($storeYear) {
                    $data['birth_year'] = $by;
                }
            }
        } elseif ($birthRaw !== null && trim((string) $birthRaw) !== '') {
            $issues[] = 'Birthday “' . $birthRaw . '” wasn’t understood (not imported)';
        } elseif (isset($columns['birth_month'], $columns['birth_day']) && (trim((string) ($raw['birth_month'] ?? '')) !== '' || trim((string) ($raw['birth_day'] ?? '')) !== '')) {
            // Template layout: separate month and day columns (no year).
            $m = self::monthNumber($raw['birth_month'] ?? null);
            $d = is_numeric($raw['birth_day'] ?? null) ? (int) $raw['birth_day'] : 0;
            if ($m && Rules::validMonthDay($m, $d)) {
                $data['birth_month'] = $m;
                $data['birth_day'] = $d;
                $data['birthday_status'] = 'ok';
            } else {
                $issues[] = 'Birthday “' . trim(($raw['birth_month'] ?? '') . ' ' . ($raw['birth_day'] ?? '')) . '” isn’t a real date (not imported)';
            }
        } elseif ((isset($columns['birth']) || isset($columns['birth_day'])) && $status !== 'terminated') {
            $issues[] = 'No birthday in the file';
        }

        $display_fields = [];
        foreach ($data as $f => $v) {
            $display_fields[$f] = self::show($f, $v);
        }
        if (isset($data['birth_month'])) {
            unset($display_fields['birth_month'], $display_fields['birth_day'], $display_fields['birthday_status'], $display_fields['birth_year']);
            $display_fields['birthday'] = Time::fmtMonthDay($data['birth_month'], $data['birth_day']) . ($data['birthday_status'] === 'needs_review' ? ' (needs review)' : '');
        }
        unset($display_fields['hire_status']);

        return [
            'data'           => $data,
            'raw'            => $raw,
            'display'        => $display,
            'display_fields' => $display_fields,
            'issues'         => $issues,
            'error'          => $error,
            'key'            => Util::nameKey($first . ' ' . $last),
            'alt_key'        => $preferred ? Util::nameKey($preferred . ' ' . $last) : null,
        ];
    }

    private static function day(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('F j, Y');
    }

    /**
     * Saved people whose name is nearly the one in this row: a letter or two different, a middle or second
     * last name on only one side, or a shortened first name (Dan / Daniel). A guess for a person to settle.
     * @return int[]
     */
    private static function similar(array $p, array $people): array
    {
        $found = [];
        foreach ($people as $r) {
            $saved = array_filter([Util::nameKey($r['first_name'] . ' ' . $r['last_name']), $r['preferred_name'] ? Util::nameKey($r['preferred_name'] . ' ' . $r['last_name']) : '']);
            foreach (array_filter([$p['key'], $p['alt_key']]) as $a) {
                foreach ($saved as $b) {
                    $aw = explode(' ', $a);
                    $bw = explode(' ', $b);
                    [$fa, $fb, $la, $lb] = [$aw[0], $bw[0], end($aw), end($bw)];
                    $close = min(strlen($a), strlen($b)) >= 8 && strlen($a) <= 200 && strlen($b) <= 200 && levenshtein($a, $b) <= 2;
                    $partial = $fa === $fb && min(count($aw), count($bw)) >= 2 && (!array_diff($aw, $bw) || !array_diff($bw, $aw));
                    $short = $la === $lb && min(strlen($fa), strlen($fb)) >= 3 && (str_starts_with($fa, $fb) || str_starts_with($fb, $fa));
                    if ($close || $partial || $short) {
                        $found[$r['id']] = (int) $r['id'];
                    }
                }
            }
        }
        return array_values($found);
    }

    /** "October", "Oct", "10" → 10 */
    private static function monthNumber(mixed $v): ?int
    {
        if (is_numeric($v)) {
            $n = (int) $v;
            return $n >= 1 && $n <= 12 ? $n : null;
        }
        $k = strtolower(substr(trim((string) $v), 0, 3));
        $i = array_search($k, ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);
        return $i === false ? null : $i + 1;
    }

    private static function show(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        return match ($field) {
            'status'         => Employees::STATUSES[$value] ?? (string) $value,
            'classification' => Employees::CLASSIFICATIONS[$value] ?? (string) $value,
            'entity_id'      => is_int($value) ? (Organization::get('entities', $value)['name'] ?? '?') : (string) $value,
            'property_id'    => is_int($value) ? (Organization::get('properties', $value)['name'] ?? '?') : (string) $value,
            'department_id'  => is_int($value) ? (Organization::get('departments', $value)['name'] ?? '?') : (string) $value,
            'supervisor_id', 'dotted_line_id' => is_int($value) ? (Employees::row($value) ? Employees::displayName(Employees::row($value)) : '?') : (string) $value,
            'term_date', 'hire_date', 'original_hire_date' => self::day((string) $value),
            default          => (string) $value,
        };
    }

    private static function baseKey(string $key): string
    {
        $base = preg_replace('/(llc|inc|corp|corporation|co|lp|llp|ltd|incorporated)$/', '', $key) ?? $key;
        return preg_match('/^1099/', $key) ? '1099' : ($base !== '' ? $base : $key);
    }

    /** A suggested record for a value nobody has matched yet. */
    private static function suggest(string $kind, string $value): array
    {
        $name = trim(preg_replace('/\s+/', ' ', preg_replace('/,(?=\S)/', ', ', $value) ?? $value) ?? $value);
        if ($kind === 'entity') {
            if (preg_match('/^1099/', $name)) {
                return ['name' => 'Independent contractors (1099)', 'kind' => 'contractor', 'brand_id' => null];
            }
            if (mb_strtoupper($name) === $name) {
                $name = preg_replace_callback('/\b(Llc|Inc|Lp|Llp|Pc|Co)\b\.?/', static fn ($m) => strtoupper($m[1]) === 'INC' ? 'Inc.' : strtoupper($m[1]), Util::titleCase($name)) ?? $name;
                $name = str_replace('Inc..', 'Inc.', $name);
            }
            $brand = null;
            foreach (Organization::all()['brands'] as $b) {
                if (str_contains(Organization::key($name), Organization::key($b['name']))) {
                    $brand = $b['id'];
                }
            }
            return ['name' => $name, 'kind' => 'employer', 'brand_id' => $brand];
        }
        if ($kind === 'property') {
            $k = Organization::key($name);
            $type = $k === 'corporate' ? 'office' : (in_array($k, ['landscape', 'landscaping', 'maintenance'], true) ? 'team' : 'property');
            return ['name' => $k === 'corporate' ? 'Corporate Office' : $name, 'kind' => $type, 'brand_id' => null];
        }
        return ['name' => $name];
    }

    // ---------------------------------------------------------------- 3. apply

    public static function apply(array $user, int $id, array $decisions, string $hash): array
    {
        $imp = self::load($id);
        if ($imp['status'] !== 'preview' || $imp['rows_json'] === null) {
            throw new AppError('This import has already been ' . ($imp['status'] === 'applied' ? 'applied' : 'closed') . '.');
        }
        $plan = self::plan($imp, $decisions);
        if (!hash_equals($plan['hash'], $hash)) {
            throw AppError::conflict('Something changed since you reviewed this import (a record was edited, or the choices changed). Please review the updated preview and apply again.', ['plan' => self::strip($plan)]);
        }
        if (!$plan['ready']) {
            throw new AppError('Some choices are still needed before this import can be applied.');
        }

        $result = Db::transaction(static function () use ($plan, $imp, $user, $decisions) {
            $source = 'import #' . $imp['id'];
            // New companies / properties / departments the administrator approved
            $created = [];
            $map = [];
            // The template's organization sheets first, so people can link to them
            [$orgCreated, $orgUpdated] = OrgSheets::apply($plan['_org'], $map);
            $problems = OrgSheets::applyLinks($plan['_org'], $map);
            foreach ($plan['values'] as $v) {
                $table = self::VALUE_TABLES[$v['kind']];
                if ($v['status'] === 'new') {
                    $choice = $v['choice'];
                    $input = ['name' => $choice['name']];
                    if ($v['kind'] === 'entity') {
                        $input += ['kind' => $choice['kind'] ?? 'employer', 'brand_id' => $choice['brand_id'] ?? null, 'aliases' => $v['value']];
                    } elseif ($v['kind'] === 'property') {
                        $input += ['kind' => $choice['kind'] ?? 'property', 'brand_id' => $choice['brand_id'] ?? null, 'aliases' => $v['value']];
                    } else {
                        $input += ['aliases' => $v['value']];
                    }
                    $existing = Organization::match($table, $choice['name']);
                    $map['new:' . $v['kind'] . ':' . $v['key']] = $existing ?: Organization::save($table, $input);
                    if ($existing) {
                        Organization::addAlias($table, $existing, $v['value']); // two spellings, one record
                    } else {
                        $created[] = Organization::KINDS[$table]['label'] . ': ' . $choice['name'];
                    }
                } elseif ($v['status'] === 'mapped') {
                    Organization::addAlias($table, (int) $v['choice']['id'], $v['value']);
                }
            }
            $fix = static fn ($value) => is_string($value) && isset($map[$value]) ? $map[$value] : $value;

            $ids = [];
            $counts = ['created' => 0, 'updated' => 0, 'terminated' => 0, 'supervisors' => 0, 'org_created' => $orgCreated, 'org_updated' => $orgUpdated];
            foreach ($plan['_rows'] as $pr) {
                if ($pr['action'] === 'create') {
                    $data = array_map($fix, $pr['data']);
                    $ids[$pr['row']] = Employees::save($data, $source);
                    $counts['created']++;
                } elseif ($pr['action'] === 'update') {
                    $set = array_map($fix, $pr['set'] ?? []);
                    if ($set) {
                        Employees::save(['id' => $pr['employee_id']] + $set, $source);
                    }
                    $counts['updated']++; // also when only who they report to changes, which is saved below
                    $ids[$pr['row']] = (int) $pr['employee_id'];
                } elseif (in_array($pr['action'], ['unchanged', 'protected'], true)) {
                    $ids[$pr['row']] = (int) $pr['employee_id'];
                }
            }
            $resolve = static fn ($ref) => is_int($ref) ? $ref : ($ids[(int) substr($ref, 4)] ?? null);
            // Who reports to whom, once everyone exists. One change can depend on another (two people trading
            // places would look like a loop halfway), so the ones that fail are tried again after the rest.
            $links = [];
            foreach ($plan['_rows'] as $pr) {
                $me = $pr['action'] === 'protected' ? null : ($ids[$pr['row']] ?? null);
                $in = [];
                foreach (['supervisor_ref' => 'supervisor_id', 'dotted_ref' => 'dotted_line_id'] as $refKey => $col) {
                    $target = isset($pr[$refKey]) ? $resolve($pr[$refKey]) : null;
                    if ($me && $target && $target !== $me && Employees::row($me)[$col] !== $target) {
                        $in[$col] = $target;
                    }
                }
                if ($me && !empty($pr['co_refs'])) {
                    $in['co_manager_ids'] = array_values(array_filter(array_map($resolve, $pr['co_refs'])));
                }
                if ($in) {
                    $links[] = [$pr['name'], ['id' => $me] + $in];
                }
            }
            do {
                $failed = [];
                foreach ($links as [$name, $in]) {
                    try {
                        Employees::save($in, $source);
                        $counts['supervisors'] += isset($in['supervisor_id']) ? 1 : 0;
                    } catch (AppError $e) {
                        $failed[] = [$name, $in, $e->getMessage()];
                    }
                }
                $progress = count($failed) < count($links);
                $links = array_map(static fn ($f) => [$f[0], $f[1]], $failed);
            } while ($failed && $progress);
            foreach ($failed as [$name, , $message]) {
                $problems[] = $name . ' (who they report to): ' . $message;
            }
            // Property managers named on the Properties sheet
            foreach ($plan['_org']['records']['properties'] ?? [] as $rec) {
                if (!isset($rec['manager_ref'], $map[$rec['ref']])) {
                    continue;
                }
                $managerId = $resolve($rec['manager_ref']);
                $propertyId = (int) $map[$rec['ref']];
                if ($managerId && (Organization::get('properties', $propertyId)['manager_id'] ?? null) !== $managerId) {
                    Organization::save('properties', ['id' => $propertyId, 'manager_id' => $managerId]);
                }
            }
            // Who oversees each legal entity and department
            foreach (array_keys(Organization::OVERSEEN) as $table) {
                foreach ($plan['_org']['records'][$table] ?? [] as $rec) {
                    if (!isset($rec['overseer_refs'], $map[$rec['ref']])) {
                        continue;
                    }
                    $list = array_filter(array_map(static fn ($o) => ['id' => $resolve($o['ref']), 'label' => $o['label']], $rec['overseer_refs']), static fn ($o) => $o['id'] !== null);
                    if ($list) {
                        Organization::save($table, ['id' => (int) $map[$rec['ref']], 'overseers' => array_values($list)]);
                    }
                }
            }
            // People not in the file, if the administrator says they have left. The file doesn't say when, so
            // their last day is left to confirm (one already on record is kept).
            foreach ($plan['missing'] as $m) {
                if ($m['terminate']) {
                    Employees::save(['id' => $m['id'], 'status' => 'terminated'], $source);
                    $counts['terminated']++;
                }
            }

            $summary = $plan['summary'] + ['applied' => $counts, 'created_records' => $created, 'problems' => $problems];
            Db::update('imports', [
                'status'     => 'applied',
                'applied_at' => Time::nowDb(),
                'applied_by' => $user['id'],
                'summary'    => Util::json($summary),
                'decisions'  => Util::json($decisions),
                'rows_json'  => null, // the personnel rows are not kept
            ], 'id = :id', ['id' => $imp['id']]);
            Audit::log('import_apply', 'import', (int) $imp['id'], sprintf(
                'Applied import of %s: %d added, %d updated, %d moved to Past employees; %d organization records added, %d updated',
                $imp['file_name'], $counts['created'], $counts['updated'], $counts['terminated'], $orgCreated, $orgUpdated
            ), $summary);
            return $summary;
        });
        Employees::flush();
        Organization::flush();
        return $result;
    }

    public static function discard(int $id): void
    {
        $imp = self::load($id);
        if ($imp['status'] !== 'preview') {
            return;
        }
        Db::update('imports', ['status' => 'discarded', 'rows_json' => null], 'id = :id', ['id' => $id]);
        Audit::log('import_discard', 'import', $id, 'Discarded import of ' . $imp['file_name']);
    }

    /** Previews nobody applied are erased after the retention period. */
    public static function purge(): int
    {
        $before = Time::now()->modify('-' . (int) Settings::get('import_retention_days') . ' days')->format('Y-m-d H:i:s');
        return Db::run("UPDATE imports SET status = 'discarded', rows_json = NULL WHERE status = 'preview' AND created_at < ?", [$before])->rowCount();
    }

    public static function list(): array
    {
        return array_map(static function ($r) {
            $r['id'] = (int) $r['id'];
            $r['summary'] = Util::decode($r['summary'], null);
            return $r;
        }, Db::all('SELECT i.id, i.file_name, i.sheet, i.status, i.summary, i.created_at, i.applied_at, u.name AS user_name
                    FROM imports i LEFT JOIN users u ON u.id = i.user_id ORDER BY i.id DESC LIMIT 50'));
    }

    /** The plan without internal fields (for API responses). */
    public static function strip(array $plan): array
    {
        unset($plan['_rows'], $plan['_resolved'], $plan['_org']);
        return $plan;
    }
}
