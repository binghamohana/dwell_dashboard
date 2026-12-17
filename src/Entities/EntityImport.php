<?php
declare(strict_types=1);

namespace Dwell\Entities;

use Dwell\Core\AppError;
use Dwell\Core\Audit;
use Dwell\Core\Db;
use Dwell\Core\Time;
use Dwell\Core\Util;
use Dwell\Import\SpreadsheetReader;
use Dwell\Org\Organization;

/**
 * Loads the entity workbook (sheets Entities, Registrations, Guides, Deadlines, Ownership, Properties, Review).
 *
 * Preview lists what would change; Apply makes those changes. The workbook holds EINs, so the file is
 * never stored: Apply takes the same file again, works out the plan again against the records as they
 * are now, and refuses unless it matches the preview exactly (the hash ties the two together).
 *
 * Rules: entities are matched by name, then by any name the app knows them by, then by legal name.
 * A blank cell never erases anything, "Unknown" never replaces a known status, an import never turns
 * a confirmed ownership link back to pending, a deadline the app has already marked done keeps the
 * app's newer due date, review items already in the app are left as they are, and text that looks like a
 * password is never loaded into a renewal guide.
 */
final class EntityImport
{
    /** sheet => accepted sheet names (as keys), required fields, field => accepted column headers (as keys) */
    private const SHEETS = [
        'entities' => ['title' => 'Entities', 'names' => ['entities', 'entity', 'entitylist'], 'required' => ['name'], 'columns' => [
            'name' => ['entity', 'entityname', 'name'], 'legal_name' => ['legalname'], 'entity_type' => ['entitytype', 'type'],
            'status' => ['status'], 'formation_state' => ['formedin', 'stateofformation', 'formationstate', 'homestate'],
            'formation_date' => ['formationdate', 'dateformed', 'formed'], 'file_number' => ['filenumber', 'controlnumber', 'statefilenumber'],
            'ein' => ['ein', 'fein', 'taxid', 'federaltaxid', 'einortaxid'], 'ein_note' => ['einnote'], 'federal_start' => ['einstartdate', 'federalstartdate'],
            'dba' => ['dba'], 'sic' => ['sic'], 'naics' => ['naics'], 'principal_address' => ['principaloffice', 'principaladdress'],
            'mailing_address' => ['mailingaddress'], 'aliases' => ['alsoknownas', 'aliases', 'aka'], 'notes' => ['notes'],
        ]],
        'registrations' => ['title' => 'Registrations', 'names' => ['registrations', 'registration', 'jurisdictions'], 'required' => ['entity', 'jurisdiction'], 'columns' => [
            'entity' => ['entity'], 'kind' => ['type', 'kind'], 'jurisdiction' => ['jurisdiction', 'state'], 'agency' => ['agency'],
            'file_number' => ['filenumber', 'controlnumber', 'licensenumber'], 'account_number' => ['accountnumber'], 'registered_on' => ['registeredon', 'registrationdate'],
            'status' => ['status'], 'standing' => ['standing'], 'status_checked_on' => ['checkedon', 'statuscheckedon'], 'status_source' => ['statussource'],
            'registered_agent' => ['registeredagent'], 'agent_address' => ['agentaddress'], 'last_annual_filing' => ['lastannualfiling', 'lastannualregistration'],
            'expires_on' => ['expires', 'expireson'], 'record_url' => ['recordlink', 'record'], 'lookup_hint' => ['howtolookitup', 'lookup'],
            'handled_by' => ['handledby'], 'dba' => ['dba'], 'address' => ['location', 'address'], 'notes' => ['notes'],
        ]],
        'guides' => ['title' => 'Guides', 'names' => ['guides', 'guide', 'renewalguides', 'howtorenew'], 'required' => ['title'], 'columns' => [
            'title' => ['guide', 'title'], 'jurisdiction' => ['jurisdiction'], 'summary' => ['inshort', 'summary'], 'portal_name' => ['wheretostart', 'portal'],
            'portal_url' => ['startlink', 'portallink'], 'sign_in' => ['signin'], 'have_ready' => ['haveready'], 'steps' => ['steps'],
            'watch_out' => ['watchoutfor', 'watchout'], 'contact' => ['questions', 'contact'], 'source' => ['source'], 'checked_on' => ['checkedon'],
        ], 'read' => ['source' => 'note:500']],
        'deadlines' => ['title' => 'Deadlines', 'names' => ['deadlines', 'obligations', 'filings', 'duedates'], 'required' => ['entity', 'title'], 'columns' => [
            'entity' => ['entity'], 'title' => ['obligation', 'filing', 'title'], 'kind' => ['type', 'kind'], 'jurisdiction' => ['jurisdiction'],
            'frequency' => ['frequency'], 'due_rule' => ['duerule'], 'next_due_date' => ['nextduedate', 'nextdue', 'duedate'], 'window_opens' => ['windowopens'],
            'amount' => ['amount'], 'amount_verified' => ['amountverified'], 'amount_note' => ['amountnote'], 'file_url' => ['filepaylink', 'filelink', 'paylink'],
            'info_url' => ['rulesource', 'rulelink'], 'verified_on' => ['verifiedon'], 'handled_by' => ['handledby'], 'follow_up' => ['followup'],
            'follow_up_note' => ['followupnote'], 'reminder_days' => ['reminddaysbefore', 'reminderdays'], 'last_done_on' => ['lastdone', 'lastdoneon'],
            'guide' => ['guide', 'howtorenew'], 'notes' => ['notes'],
        ]],
        'ownership' => ['title' => 'Ownership', 'names' => ['ownership', 'owners', 'relationships'], 'required' => ['owner', 'owns'], 'columns' => [
            'owner' => ['owner'], 'owner_type' => ['ownertype'], 'owns' => ['owns', 'entity'], 'percent' => ['percent', 'share'],
            'role' => ['role'], 'status' => ['status'], 'source' => ['source'], 'note' => ['note', 'notes'],
        ]],
        'properties' => ['title' => 'Properties', 'names' => ['properties', 'property', 'propertylinks'], 'required' => ['entity', 'property'], 'columns' => [
            'entity' => ['entity'], 'property' => ['property'], 'role' => ['role'], 'status' => ['status'], 'note' => ['note', 'notes'],
        ]],
        'review' => ['title' => 'Review', 'names' => ['review', 'reviews', 'reviewlist', 'flags'], 'required' => ['title'], 'columns' => [
            'entity' => ['entity'], 'topic' => ['topic'], 'severity' => ['severity'], 'title' => ['issue', 'title'], 'detail' => ['details', 'detail'],
            'suggestion' => ['suggestednextstep', 'nextstep', 'suggestion'], 'source' => ['source'],
        ]],
    ];

    /** How each field's cells are read (anything not listed is one line of text). */
    private const READ = [
        'formation_date' => 'date', 'federal_start' => 'date', 'registered_on' => 'date', 'status_checked_on' => 'date', 'expires_on' => 'date',
        'next_due_date' => 'date', 'window_opens' => 'date', 'verified_on' => 'date', 'last_done_on' => 'date', 'checked_on' => 'date',
        'record_url' => 'url', 'file_url' => 'url', 'info_url' => 'url', 'portal_url' => 'url', 'amount' => 'money', 'percent' => 'percent', 'ein' => 'ein',
        'amount_verified' => 'bool', 'follow_up' => 'bool', 'reminder_days' => 'days',
        'notes' => 'note:5000', 'detail' => 'note:5000', 'due_rule' => 'note:500', 'follow_up_note' => 'note:500', 'note' => 'note:500',
        'suggestion' => 'note:500', 'aliases' => 'note:1000', 'summary' => 'note:500', 'sign_in' => 'note:500', 'have_ready' => 'note:5000',
        'steps' => 'note:8000', 'watch_out' => 'note:5000', 'contact' => 'note:1000',
    ];
    private const LENGTHS = [
        'name' => 160, 'entity_type' => 60, 'formation_state' => 40, 'file_number' => 60, 'account_number' => 60, 'sic' => 60, 'naics' => 120,
        'principal_address' => 255, 'mailing_address' => 255, 'jurisdiction' => 80, 'agency' => 120, 'status' => 80, 'registered_agent' => 190,
        'agent_address' => 255, 'last_annual_filing' => 20, 'handled_by' => 120, 'address' => 255, 'title' => 255, 'amount_note' => 255,
        'role' => 80, 'source' => 190, 'owner' => 160, 'owns' => 160, 'guide' => 160, 'portal_name' => 120,
    ];

    /** Field names as the preview shows them. */
    private const LABELS = [
        'legal_name' => 'Legal name', 'aliases' => 'Also known as', 'entity_type' => 'Entity type', 'status' => 'Status', 'formation_state' => 'Formed in',
        'formation_date' => 'Formation date', 'file_number' => 'File number', 'ein' => 'EIN', 'ein_note' => 'EIN note', 'federal_start' => 'EIN start date',
        'dba' => 'DBA', 'sic' => 'SIC', 'naics' => 'NAICS', 'principal_address' => 'Principal office', 'mailing_address' => 'Mailing address', 'notes' => 'Notes',
        'kind' => 'Type', 'jurisdiction' => 'Jurisdiction', 'agency' => 'Agency', 'account_number' => 'Account number', 'registered_on' => 'Registered on', 'standing' => 'Standing',
        'status_checked_on' => 'Checked on', 'status_source' => 'Status source', 'registered_agent' => 'Registered agent', 'agent_address' => 'Agent address',
        'last_annual_filing' => 'Last annual filing', 'expires_on' => 'Expires', 'record_url' => 'Record link', 'lookup_hint' => 'How to look it up',
        'handled_by' => 'Handled by', 'address' => 'Location', 'title' => 'Obligation', 'frequency' => 'Frequency', 'due_rule' => 'Due rule',
        'next_due_date' => 'Next due date', 'window_opens' => 'Window opens', 'amount_cents' => 'Amount', 'amount_verified' => 'Amount verified',
        'amount_note' => 'Amount note', 'file_url' => 'File / pay link', 'info_url' => 'Rule source', 'verified_on' => 'Verified on', 'follow_up' => 'Follow up',
        'follow_up_note' => 'Follow-up note', 'reminder_days' => 'Remind days before', 'last_done_on' => 'Last done', 'percent' => 'Percent', 'role' => 'Role',
        'source' => 'Source', 'note' => 'Note', 'property_id' => 'Property record', 'guide' => 'How to renew', 'summary' => 'In short',
        'portal_name' => 'Where to start', 'portal_url' => 'Start link', 'sign_in' => 'Sign in', 'have_ready' => 'Have ready', 'steps' => 'Steps',
        'watch_out' => 'Watch out for', 'contact' => 'Questions', 'checked_on' => 'Checked on',
    ];

    private const PREVIEW_LIMIT = 300;

    private array $ops = [];
    private array $changes = [];
    private array $warnings = [];
    private array $errors = [];
    private array $counts = [];
    private array $found = [];
    private bool $date1904 = false;
    /** @var array<int, array> entities in the app, by id */
    private array $db = [];
    /** name, legal name or alias key from the Entities sheet → "e:ID" (in the app) or "n:KEY" (new) */
    private array $refs = [];
    /** "n:KEY" → name, for the preview */
    private array $newNames = [];
    /** guide title key → [ref, title]: "g:ID" (in the app) or "ng:KEY" (new) */
    private array $guides = [];

    // ---------------------------------------------------------------- entry points

    /** What importing this file would change. Nothing is saved, and the file is not kept. */
    public static function preview(array $file): array
    {
        [$book, $name] = self::read($file);
        $plan = self::plan($book);
        $more = max(0, count($plan->changes) - self::PREVIEW_LIMIT);
        return [
            'file'         => $name,
            'sheets'       => $plan->sheetSummary(),
            'changes'      => array_slice($plan->changes, 0, self::PREVIEW_LIMIT),
            'more_changes' => $more,
            'warnings'     => array_slice($plan->warnings, 0, 300),
            'more_warnings' => max(0, count($plan->warnings) - 300),
            'errors'       => $plan->errors,
            'ready'        => !$plan->errors && $plan->ops,
            'hash'         => $plan->hash(),
        ];
    }

    /** Make the changes the preview showed. $hash is the preview's; anything different is refused. */
    public static function apply(array $file, string $hash): array
    {
        [$book, $name] = self::read($file);
        $plan = self::plan($book);
        if ($plan->errors) {
            throw new AppError('This file has problems that stop the import. Preview it again to see them.');
        }
        if (!$plan->ops) {
            throw new AppError('There is nothing to change: the app already matches this file.');
        }
        if (!hash_equals($plan->hash(), $hash)) {
            throw AppError::conflict('The file or the entity records have changed since the preview. Please preview the file again before applying it.');
        }
        $done = Db::transaction(static fn () => $plan->run());
        Organization::flush();
        Audit::log('entity_import', 'entity_import', null, sprintf('Entity workbook imported: %s (%d added, %d updated)', $name, $done['created'], $done['updated']),
            ['file' => $name, 'sheets' => $plan->sheetSummary()]);
        return $done + ['sheets' => $plan->sheetSummary()];
    }

    /** @return array{0: array, 1: string} the workbook and the file's name */
    private static function read(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new AppError(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'That file is larger than the server allows.' : 'The upload didn’t arrive. Please try again.');
        }
        $tmp = (string) $file['tmp_name'];
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp)) {
            throw new AppError('The upload didn’t arrive. Please try again.');
        }
        $name = Util::cleanText(basename((string) ($file['name'] ?? 'entities.xlsx')), 190);
        try {
            if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xlsx') {
                throw new AppError('Please upload the entity workbook as an Excel .xlsx file.');
            }
            $book = SpreadsheetReader::read($tmp, $name);
        } finally {
            @unlink($tmp); // the workbook holds EINs: it is never kept
        }
        return [$book, $name];
    }

    private static function plan(array $book): self
    {
        Organization::flush();
        $p = new self();
        $p->date1904 = (bool) $book['date1904'];
        foreach (Db::all("SELECT * FROM entities ORDER BY id") as $e) {
            $p->db[(int) $e['id']] = $e;
        }
        $sheets = $p->sheets($book['sheets']);
        if (!$sheets && !$p->errors) {
            $p->errors[] = 'No sheet in this file looks like the entity workbook. It needs at least one of these sheets: ' . implode(', ', array_column(self::SHEETS, 'title')) . '.';
        }
        if ($p->errors) {
            return $p;
        }
        $p->entities($sheets['entities'] ?? null);
        isset($sheets['registrations']) && $p->registrations($sheets['registrations']);
        $p->guides($sheets['guides'] ?? null);
        isset($sheets['deadlines']) && $p->deadlines($sheets['deadlines']);
        isset($sheets['ownership']) && $p->ownership($sheets['ownership']);
        isset($sheets['properties']) && $p->properties($sheets['properties']);
        isset($sheets['review']) && $p->reviews($sheets['review']);
        return $p;
    }

    private function hash(): string
    {
        return hash('sha256', Util::json($this->ops));
    }

    private function sheetSummary(): array
    {
        $out = [];
        foreach (self::SHEETS + ['owners' => ['title' => 'New owners (people and outside parties)']] as $key => $cfg) {
            if ($key === 'owners' && empty($this->counts['owners'])) {
                continue;
            }
            $out[] = ['key' => $key, 'name' => $cfg['title'], 'sheet' => $this->found[$key] ?? ($key === 'owners' ? 'Ownership' : null)]
                + ($this->counts[$key] ?? []) + ['create' => 0, 'update' => 0, 'unchanged' => 0, 'skipped' => 0];
        }
        return $out;
    }

    // ---------------------------------------------------------------- reading sheets

    /** Find each known sheet and its header row. @return array<string, array{title: string, labels: array, rows: array, read: array, blank: array}> */
    private function sheets(array $book): array
    {
        $out = [];
        foreach ($book as $title => $rows) {
            $k = Organization::key((string) $title);
            foreach (self::SHEETS as $key => $cfg) {
                if (isset($out[$key]) || !in_array($k, $cfg['names'], true)) {
                    continue;
                }
                $header = $this->header($rows, $cfg);
                if ($header === null) {
                    $this->errors[] = sprintf('Sheet “%s”: no header row with the columns it needs (%s).', $title, implode(', ', array_map(
                        static fn ($f) => '“' . ucfirst(str_replace('_', ' ', $cfg['columns'][$f][0])) . '”', $cfg['required'])));
                    continue 2;
                }
                [$at, $cols, $labels] = $header;
                $list = [];
                for ($i = $at + 1, $n = count($rows); $i < $n; $i++) {
                    $row = [];
                    $any = false;
                    foreach ($cols as $field => $c) {
                        $row[$field] = $rows[$i][$c] ?? null;
                        $any = $any || self::text($row[$field]) !== '';
                    }
                    if ($any) {
                        $list[] = [$i + 1, $row];
                    }
                }
                $out[$key] = ['title' => (string) $title, 'labels' => $labels, 'rows' => $list, 'read' => $cfg['read'] ?? [],
                    'blank' => array_fill_keys(array_keys($cfg['columns']), null)];
                $this->found[$key] = (string) $title;
                continue 2;
            }
        }
        return $out;
    }

    /** @return array{0: int, 1: array<string, int>, 2: array<string, string>}|null header row index, field → column, field → header text */
    private function header(array $rows, array $cfg): ?array
    {
        for ($i = 0, $n = min(10, count($rows)); $i < $n; $i++) {
            $cols = [];
            $labels = [];
            foreach ($rows[$i] as $c => $cell) {
                $k = Organization::key(self::text($cell));
                foreach ($cfg['columns'] as $field => $accepted) {
                    if (!isset($cols[$field]) && in_array($k, $accepted, true)) {
                        $cols[$field] = $c;
                        $labels[$field] = self::text($cell);
                        break;
                    }
                }
            }
            if (count(array_intersect_key(array_flip($cfg['required']), $cols)) === count($cfg['required'])) {
                return [$i, $cols, $labels];
            }
        }
        return null;
    }

    /** One row's cells → values (null when blank or the sheet has no such column). A cell that can't be read is left out, with a warning. */
    private function cells(array $sheet, int $line, array $row): array
    {
        $out = $sheet['blank'];
        foreach ($row as $field => $raw) {
            $text = self::text($raw);
            if ($text === '') {
                continue;
            }
            $rule = explode(':', $sheet['read'][$field] ?? self::READ[$field] ?? 'text');
            $number = is_int($raw) || is_float($raw);
            try {
                $out[$field] = match ($rule[0]) {
                    'date'    => self::date($raw, $this->date1904),
                    'url'     => Entities::url($text, $field),
                    'money'   => Entities::money($number ? $raw : $text, $field),
                    'percent' => Entities::percent($number ? $raw : $text, $field),
                    'ein'     => Entities::ein9($number ? str_pad($text, 9, '0', STR_PAD_LEFT) : $text, $field),
                    'bool'    => self::yesNo($text),
                    'days'    => self::days($text),
                    'note'    => Util::nullable(Util::cleanText($text, (int) $rule[1], true)),
                    default   => Util::nullable(Util::cleanText($text, self::LENGTHS[$field] ?? 190)),
                };
            } catch (AppError) {
                $label = $sheet['labels'][$field] ?? $field;
                $this->warn($sheet, $line, match ($rule[0]) {
                    'date'    => "“{$label}” isn’t a full date",
                    'url'     => "“{$label}” isn’t a web address starting with https://",
                    'money'   => "“{$label}” isn’t an amount",
                    'percent' => "“{$label}” isn’t a share from 0 to 100",
                    'ein'     => "“{$label}” doesn’t have 9 digits",
                    'bool'    => "“{$label}” should be Yes or No",
                    'days'    => "“{$label}” should be a number of days from 0 to 365",
                    default   => "“{$label}” couldn’t be read",
                } . '; left out');
            }
        }
        return $out;
    }

    private static function text(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if (is_float($v) && floor($v) === $v && abs($v) < 1e15) {
            return (string) (int) $v;
        }
        return trim((string) $v);
    }

    private static function date(mixed $raw, bool $date1904): string
    {
        $d = SpreadsheetReader::toDate($raw, $date1904);
        if ($d === null || str_starts_with($d, '0000')) {
            throw new AppError('date');
        }
        return $d;
    }

    private static function yesNo(string $s): int
    {
        $k = Organization::key($s);
        if (in_array($k, ['yes', 'y', 'true', '1', 'x'], true)) {
            return 1;
        }
        if (in_array($k, ['no', 'n', 'false', '0'], true)) {
            return 0;
        }
        throw new AppError('bool');
    }

    private static function days(string $s): int
    {
        if (!preg_match('/^\d+$/', $s) || (int) $s > 365) {
            throw new AppError('days');
        }
        return (int) $s;
    }

    /** A choice from a list, by its value or its label (ignoring case and punctuation). */
    private function choice(array $sheet, int $line, string $field, ?string $text, array $labels, array $extra = []): ?string
    {
        if ($text === null) {
            return null;
        }
        $map = [];
        foreach ($labels as $value => $label) {
            $map[Organization::key((string) $value)] = (string) $value;
            $map[Organization::key((string) $label)] = (string) $value;
        }
        foreach ($extra as $label => $value) {
            $map[Organization::key((string) $label)] = $value;
        }
        $k = Organization::key($text);
        if (isset($map[$k])) {
            return $map[$k];
        }
        $this->warn($sheet, $line, '“' . ($sheet['labels'][$field] ?? $field) . "” isn’t one of the options (“{$text}”); left out");
        return null;
    }

    private function warn(array $sheet, int $line, string $message): void
    {
        $this->warnings[] = "{$sheet['title']} row {$line}: {$message}.";
    }

    private function skip(string $key, array $sheet, int $line, string $why): void
    {
        $this->warn($sheet, $line, $why . '; row skipped');
        $this->count($key, 'skipped');
    }

    private function count(string $key, string $what): void
    {
        $this->counts[$key][$what] = ($this->counts[$key][$what] ?? 0) + 1;
    }

    /** The entity a row names: one from the Entities sheet, else one in the app. Null (with a warning) if neither. */
    private function entityRef(string $key, array $sheet, int $line, ?string $text): ?string
    {
        if ($text === null) {
            $this->skip($key, $sheet, $line, 'no entity named');
            return null;
        }
        $ref = $this->resolve($text);
        if ($ref === null) {
            $this->skip($key, $sheet, $line, "“{$text}” isn’t on the Entities sheet or in the app");
        }
        return $ref;
    }

    private function resolve(string $text): ?string
    {
        $k = Organization::key($text);
        if ($k === '') {
            return null;
        }
        if (isset($this->refs[$k])) {
            return $this->refs[$k];
        }
        $id = Organization::match('entities', $text);
        return $id !== null && isset($this->db[$id]) && $this->db[$id]['kind'] !== 'contractor' ? "e:$id" : null;
    }

    private function nameOf(?string $ref): string
    {
        if ($ref === null) {
            return '';
        }
        return str_starts_with($ref, 'e:') ? (string) ($this->db[(int) substr($ref, 2)]['name'] ?? '') : ($this->newNames[$ref] ?? '');
    }

    private static function inApp(?string $ref): ?int
    {
        return $ref !== null && str_starts_with($ref, 'e:') ? (int) substr($ref, 2) : null;
    }

    /** Equal, treating numbers by value ("67.000" = 67) and null only equal to null. */
    private static function same(mixed $old, mixed $new): bool
    {
        if ($old === null || $new === null) {
            return $old === $new;
        }
        if (is_numeric($old) && is_numeric($new) && (is_int($new) || is_float($new))) {
            return abs((float) $old - (float) $new) < 0.0005;
        }
        return (string) $old === (string) $new;
    }

    /**
     * Fields that differ from the record in the app. Blank cells were dropped already; "unknown" never
     * replaces a known value of the fields listed in $weak.
     */
    private static function changed(?array $before, array $data, array $weak = []): array
    {
        $out = [];
        foreach ($data as $f => $v) {
            $old = $before[$f] ?? null;
            if (in_array($f, $weak, true) && $v === 'unknown' && $old !== null && $old !== 'unknown') {
                continue;
            }
            if (!$before || !self::same($old, $v)) {
                $out[$f] = $v;
            }
        }
        return $out;
    }

    private static function present(array $v, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (($v[$f] ?? null) !== null) {
                $out[$f] = $v[$f];
            }
        }
        return $out;
    }

    /** A line in the preview. Values are shown except the EIN. */
    private function change(string $key, string $action, string $label, ?array $before = null, array $data = []): void
    {
        $fields = [];
        foreach ($data as $f => $v) {
            if (!isset(self::LABELS[$f])) {
                continue;
            }
            $old = $before[$f] ?? null;
            $fields[] = $f === 'ein'
                ? ['label' => 'EIN', 'from' => $old === null ? '' : '(hidden)', 'to' => '(hidden)']
                : ['label' => self::LABELS[$f], 'from' => self::show($f, $old), 'to' => self::show($f, $v)];
        }
        $this->changes[] = ['sheet' => self::SHEETS[$key]['title'] ?? 'Ownership', 'action' => $action, 'label' => $label] + ($action === 'update' ? ['fields' => $fields] : []);
        $this->count($key, $action);
    }

    private static function show(string $f, mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        if ($f === 'amount_cents') {
            $v = (int) $v;
            return '$' . number_format($v / 100, $v % 100 ? 2 : 0);
        }
        if (in_array($f, ['amount_verified', 'follow_up'], true)) {
            return $v ? 'Yes' : 'No';
        }
        if ($f === 'percent') {
            return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.') . '%';
        }
        $s = str_replace("\n", ' · ', (string) $v);
        return mb_strlen($s) > 90 ? mb_substr($s, 0, 89) . '…' : $s;
    }

    // ---------------------------------------------------------------- planning, sheet by sheet

    private const PROFILE_FIELDS = ['entity_type', 'status', 'formation_state', 'formation_date', 'file_number', 'ein', 'ein_note', 'federal_start',
        'dba', 'sic', 'naics', 'principal_address', 'mailing_address', 'notes'];

    private function entities(?array $sheet): void
    {
        if ($sheet === null) {
            return;
        }
        $profiles = [];
        foreach (Db::all('SELECT * FROM entity_profiles') as $p) {
            $profiles[(int) $p['entity_id']] = $p;
        }
        $used = [];
        $seen = [];
        $names = [];
        foreach ($sheet['rows'] as [$line, $row]) {
            $v = $this->cells($sheet, $line, $row);
            $name = $v['name'];
            if ($name === null) {
                $this->skip('entities', $sheet, $line, 'no entity name');
                continue;
            }
            $v['status'] = $this->choice($sheet, $line, 'status', $v['status'], Entities::STATUSES,
                ['dissolved' => 'closed', 'terminated' => 'closed', 'revoked' => 'closed', 'withdrawn' => 'closed', 'notverified' => 'unknown']);
            $id = $this->match($name, $v['legal_name']);
            $k = Organization::key($name);
            if ($id !== null && $this->db[$id]['kind'] === 'contractor') {
                $this->skip('entities', $sheet, $line, 'it matches the contractors record, which isn’t a business entity');
                continue;
            }
            if ($id !== null && isset($used[$id])) {
                $this->skip('entities', $sheet, $line, "it matches the same entity as row {$used[$id]}");
                continue;
            }
            if ($id === null && isset($seen[$k])) {
                $this->skip('entities', $sheet, $line, "same name as row {$seen[$k]}");
                continue;
            }
            $aliases = array_values(array_filter(array_map('trim', preg_split('/\n+/', (string) $v['aliases']) ?: []), static fn ($a) => $a !== ''));
            $profile = self::present($v, self::PROFILE_FIELDS);

            if ($id === null) {
                $ref = "n:$k";
                $seen[$k] = $line;
                $this->newNames[$ref] = $name;
                $core = ['name' => $name, 'legal_name' => $v['legal_name'],
                    'aliases' => Entities::aliases(implode("\n", self::newAliases([$name, (string) $v['legal_name']], [], $aliases))),
                    'is_active' => ($profile['status'] ?? null) === 'closed' ? 0 : 1];
                $this->ops[] = ['op' => 'entity', 'ref' => $ref, 'id' => null, 'core' => $core, 'profile' => $profile];
                $this->change('entities', 'create', $name);
            } else {
                $ref = "e:$id";
                $used[$id] = $line;
                $before = $this->db[$id];
                $core = [];
                if ($v['legal_name'] !== null && $v['legal_name'] !== $before['legal_name']) {
                    $core['legal_name'] = $v['legal_name'];
                }
                $existing = array_values(array_filter(preg_split('/\n/', (string) $before['aliases']) ?: [], static fn ($a) => trim($a) !== ''));
                $add = self::newAliases([$before['name'], (string) ($core['legal_name'] ?? $before['legal_name'])], $existing, array_merge([$name], $aliases));
                if ($add) {
                    $core['aliases'] = Entities::aliases(implode("\n", array_merge($existing, $add)));
                }
                $pBefore = $profiles[$id] ?? null;
                $pChanges = self::changed($pBefore, $profile, ['status']);
                if (!$pBefore && !$pChanges) {
                    $pChanges = ['status' => 'unknown']; // every entity on the sheet gets a profile
                }
                if ($pBefore && isset($pChanges['ein']) && $pBefore['ein'] !== null) {
                    $this->warn($sheet, $line, "the EIN differs from the one recorded for {$before['name']}; it will be replaced, so check it first");
                }
                if (!$core && !$pChanges) {
                    $this->count('entities', 'unchanged');
                } else {
                    $this->ops[] = ['op' => 'entity', 'ref' => $ref, 'id' => $id, 'core' => $core, 'profile' => $pChanges];
                    $this->change('entities', 'update', $before['name'], $before + ($pBefore ?? []), $core + $pChanges);
                }
            }
            $names[] = [$ref, $name, $v['legal_name'], $aliases];
        }
        // Names first, then legal names, then other spellings: the first one listed wins.
        foreach ([1, 2, 3] as $i) {
            foreach ($names as $n) {
                foreach ($i === 3 ? $n[3] : [(string) $n[$i]] as $label) {
                    $kk = Organization::key($label);
                    if ($kk !== '' && !isset($this->refs[$kk])) {
                        $this->refs[$kk] = $n[0];
                    }
                }
            }
        }
    }

    /** The app's entity for a row: same name, then a name the app knows it by, then the legal name. */
    private function match(string $name, ?string $legal): ?int
    {
        $k = Organization::key($name);
        foreach ($this->db as $id => $e) {
            if (Organization::key($e['name']) === $k) {
                return $id;
            }
        }
        return Organization::match('entities', $name) ?? ($legal !== null ? Organization::match('entities', $legal) : null);
    }

    /** Spellings in $candidates not already covered by $names or $existing (compared as keys). */
    private static function newAliases(array $names, array $existing, array $candidates): array
    {
        $have = [];
        foreach (array_merge($names, $existing) as $n) {
            $have[Organization::key((string) $n)] = true;
        }
        $out = [];
        foreach ($candidates as $c) {
            $k = Organization::key($c);
            if ($k !== '' && !isset($have[$k]) && !str_contains($c, '(')) {
                $have[$k] = true;
                $out[] = $c;
            }
        }
        return $out;
    }

    private const REG_FIELDS = ['kind', 'jurisdiction', 'agency', 'file_number', 'account_number', 'registered_on', 'status', 'standing', 'status_checked_on', 'status_source',
        'registered_agent', 'agent_address', 'last_annual_filing', 'expires_on', 'record_url', 'lookup_hint', 'handled_by', 'dba', 'address', 'notes'];

    private function registrations(array $sheet): void
    {
        $db = [];
        foreach (Db::all('SELECT * FROM entity_registrations ORDER BY id') as $r) {
            $db[(int) $r['entity_id']][] = $r;
        }
        $matched = [];
        $seen = [];
        foreach ($sheet['rows'] as [$line, $row]) {
            $v = $this->cells($sheet, $line, $row);
            $ref = $this->entityRef('registrations', $sheet, $line, $v['entity']);
            if ($ref === null) {
                continue;
            }
            if ($v['jurisdiction'] === null) {
                $this->skip('registrations', $sheet, $line, 'no jurisdiction');
                continue;
            }
            $v['kind'] = $this->choice($sheet, $line, 'kind', $v['kind'], Entities::REG_KINDS, ['foreign registration' => 'foreign', 'license' => 'license']);
            $v['standing'] = $this->choice($sheet, $line, 'standing', $v['standing'], Entities::STANDINGS, ['not in good standing' => 'bad']);
            $v['dba'] = $v['dba'] === null ? null : mb_substr($v['dba'], 0, 190);
            $data = self::present($v, self::REG_FIELDS);
            $jk = Organization::key($v['jurisdiction']);
            $fk = Organization::key((string) $v['file_number']);
            $seenKey = "$ref|{$v['kind']}|$jk|$fk";
            if (isset($seen[$seenKey])) {
                $this->skip('registrations', $sheet, $line, "same registration as row {$seen[$seenKey]}");
                continue;
            }
            $seen[$seenKey] = $line;

            $before = null;
            $eid = self::inApp($ref);
            if ($eid !== null) {
                // Same entity, jurisdiction and type; file numbers either equal or one of them blank.
                $cands = array_values(array_filter($db[$eid] ?? [], static fn ($r) => !isset($matched[(int) $r['id']])
                    && Organization::key($r['jurisdiction']) === $jk && ($v['kind'] === null || $r['kind'] === $v['kind'])
                    && ($fk === '' || $r['file_number'] === null || Organization::key($r['file_number']) === $fk)));
                if (count($cands) > 1) {
                    $byFile = $fk === '' ? [] : array_values(array_filter($cands, static fn ($r) => Organization::key((string) $r['file_number']) === $fk));
                    $byPlace = $v['address'] === null ? [] : array_values(array_filter($cands, static fn ($r) => Organization::key((string) $r['address']) === Organization::key($v['address'])));
                    $cands = count($byFile) === 1 ? $byFile : (count($byPlace) === 1 ? $byPlace : $cands);
                }
                if (count($cands) > 1) {
                    $this->skip('registrations', $sheet, $line, "more than one {$v['jurisdiction']} registration in the app could be this one; update it in the app instead");
                    continue;
                }
                $before = $cands[0] ?? null;
            }
            $label = $this->nameOf($ref) . ' — ' . $v['jurisdiction'] . ($v['file_number'] !== null ? ' ' . $v['file_number'] : '');
            if ($before) {
                $matched[(int) $before['id']] = true;
                $changes = self::changed($before, $data, ['standing']);
                if (!$changes) {
                    $this->count('registrations', 'unchanged');
                    continue;
                }
                $this->ops[] = ['op' => 'registration', 'entity' => $ref, 'id' => (int) $before['id'], 'data' => $changes];
                $this->change('registrations', 'update', $label, $before, $changes);
            } else {
                $this->ops[] = ['op' => 'registration', 'entity' => $ref, 'id' => null, 'data' => $data + ['kind' => 'other']];
                $this->change('registrations', 'create', $label);
            }
        }
    }

    /** Matched by title. Deadlines name a guide from this sheet, or one already in the app. */
    private function guides(?array $sheet): void
    {
        $db = [];
        foreach (Db::all('SELECT * FROM entity_guides ORDER BY id') as $g) {
            $db[Organization::key($g['title'])] = $g;
            $this->guides[Organization::key($g['title'])] = ['g:' . $g['id'], $g['title']];
        }
        $seen = [];
        foreach ($sheet['rows'] ?? [] as [$line, $row]) {
            $v = $this->cells($sheet, $line, $row);
            if ($v['title'] === null) {
                $this->skip('guides', $sheet, $line, 'no guide named');
                continue;
            }
            $v['title'] = mb_substr($v['title'], 0, 160);
            $k = Organization::key($v['title']);
            if (isset($seen[$k])) {
                $this->skip('guides', $sheet, $line, "same guide as row {$seen[$k]}");
                continue;
            }
            $seen[$k] = $line;
            foreach ($v as $f => $text) {
                if (Entities::looksLikePassword($text)) {
                    $this->warn($sheet, $line, '“' . ($sheet['labels'][$f] ?? $f) . '” looks like it has a password in it; left out (name the password-manager item instead)');
                    $v[$f] = null;
                }
            }
            $data = self::present($v, array_keys(Entities::GUIDE_SPEC));
            $before = $db[$k] ?? null;
            if ($before) {
                $changes = self::changed($before, $data);
                if (!$changes) {
                    $this->count('guides', 'unchanged');
                    continue;
                }
                $this->ops[] = ['op' => 'guide', 'ref' => 'g:' . $before['id'], 'id' => (int) $before['id'], 'data' => $changes];
                $this->change('guides', 'update', $before['title'], $before, $changes);
            } else {
                $this->guides[$k] = ["ng:$k", $v['title']];
                $this->ops[] = ['op' => 'guide', 'ref' => "ng:$k", 'id' => null, 'data' => $data];
                $this->change('guides', 'create', $v['title']);
            }
        }
    }

    private const OBL_FIELDS = ['title', 'kind', 'jurisdiction', 'frequency', 'due_rule', 'next_due_date', 'window_opens', 'amount_cents', 'amount_verified',
        'amount_note', 'file_url', 'info_url', 'verified_on', 'handled_by', 'follow_up', 'follow_up_note', 'reminder_days', 'last_done_on', 'notes'];

    private function deadlines(array $sheet): void
    {
        $db = [];
        foreach (Db::all('SELECT * FROM entity_obligations ORDER BY id') as $o) {
            $db[(int) $o['entity_id']][Organization::key($o['title'])] ??= $o;
        }
        $seen = [];
        $kept = 0;
        foreach ($sheet['rows'] as [$line, $row]) {
            $v = $this->cells($sheet, $line, $row);
            $ref = $this->entityRef('deadlines', $sheet, $line, $v['entity']);
            if ($ref === null) {
                continue;
            }
            if ($v['title'] === null) {
                $this->skip('deadlines', $sheet, $line, 'no obligation named');
                continue;
            }
            $v['title'] = mb_substr($v['title'], 0, 160);
            $v['kind'] = $this->choice($sheet, $line, 'kind', $v['kind'], Entities::OBL_KINDS, ['agent fee' => 'agent_fee', 'renewal' => 'license_renewal']);
            $v['frequency'] = $this->choice($sheet, $line, 'frequency', $v['frequency'], Entities::FREQUENCIES, ['yearly' => 'annual', 'once' => 'one_time']);
            $v['amount_cents'] = $v['amount'];
            $data = self::present($v, self::OBL_FIELDS);
            $guide = $v['guide'] === null ? null : ($this->guides[Organization::key($v['guide'])] ?? null);
            if ($v['guide'] !== null && $guide === null) {
                $this->warn($sheet, $line, "no guide named “{$v['guide']}” on the Guides sheet or in the app; left out");
            }
            $tk = Organization::key($v['title']);
            if (isset($seen["$ref|$tk"])) {
                $this->skip('deadlines', $sheet, $line, "same obligation as row {$seen["$ref|$tk"]}");
                continue;
            }
            $seen["$ref|$tk"] = $line;
            $eid = self::inApp($ref);
            $before = $eid !== null ? ($db[$eid][$tk] ?? null) : null;
            $label = $this->nameOf($ref) . ' — ' . $v['title'];
            if ($before) {
                // Marked done in the app since: keep the app's newer cycle rather than the file's.
                if (isset($data['next_due_date']) && $before['last_done_on'] !== null && $before['next_due_date'] !== null && $data['next_due_date'] < $before['next_due_date']) {
                    unset($data['next_due_date'], $data['window_opens'], $data['follow_up'], $data['follow_up_note']);
                    $kept++;
                }
                if (isset($data['last_done_on']) && $before['last_done_on'] !== null && $data['last_done_on'] <= $before['last_done_on']) {
                    unset($data['last_done_on']);
                }
                $changes = self::changed($before, $data);
                $had = $before['guide_id'] !== null ? 'g:' . $before['guide_id'] : null;
                $link = $guide !== null && $guide[0] !== $had ? $guide : null;
                if (!$changes && !$link) {
                    $this->count('deadlines', 'unchanged');
                    continue;
                }
                $this->ops[] = ['op' => 'obligation', 'entity' => $ref, 'id' => (int) $before['id'], 'data' => $changes, 'guide' => $link[0] ?? null,
                    'jurisdiction' => $v['jurisdiction'] ?? $before['jurisdiction']];
                $titles = array_column($this->guides, 1, 0);
                $this->change('deadlines', 'update', $label, $before + ['guide' => $titles[$had] ?? null], $changes + ($link ? ['guide' => $link[1]] : []));
            } else {
                $this->ops[] = ['op' => 'obligation', 'entity' => $ref, 'id' => null, 'data' => $data + ['kind' => 'other', 'frequency' => 'annual'],
                    'guide' => $guide[0] ?? null, 'jurisdiction' => $v['jurisdiction']];
                $this->change('deadlines', 'create', $label);
            }
        }
        if ($kept) {
            $this->warnings[] = sprintf('%s: %d %s already marked done in the app, so the app’s later due %s kept.', $sheet['title'], $kept,
                $kept === 1 ? 'deadline was' : 'deadlines were', $kept === 1 ? 'date is' : 'dates are');
        }
    }

    private function ownership(array $sheet): void
    {
        $owners = [];
        foreach (Db::all('SELECT * FROM entity_owners') as $o) {
            $owners[Organization::key($o['name'])] = $o;
        }
        $links = [];
        $up = [];
        foreach (Db::all('SELECT * FROM entity_relationships ORDER BY id') as $r) {
            $parent = $r['parent_entity_id'] !== null ? 'e:' . $r['parent_entity_id'] : 'o:' . $r['parent_owner_id'];
            $links['e:' . $r['child_id'] . '|' . $parent] = $r;
            if ($r['parent_entity_id'] !== null) {
                $up['e:' . $r['child_id']][] = $parent;
            }
        }
        $newOwners = [];
        $seen = [];
        foreach ($sheet['rows'] as [$line, $row]) {
            $v = $this->cells($sheet, $line, $row);
            if ($v['owner'] === null) {
                $this->skip('ownership', $sheet, $line, 'no owner named');
                continue;
            }
            $child = $this->entityRef('ownership', $sheet, $line, $v['owns']);
            if ($child === null) {
                continue;
            }
            $asEntity = $this->resolve($v['owner']);
            $type = $this->choice($sheet, $line, 'owner_type', $v['owner_type'], ['entity' => 'Entity', 'person' => 'Person', 'other' => 'Other'],
                ['individual' => 'person', 'trust' => 'other', 'outside party' => 'other']) ?? ($asEntity !== null ? 'entity' : 'person');
            $status = $this->choice($sheet, $line, 'status', $v['status'], Entities::LINK_STATUSES);
            $data = self::present(['status' => $status] + $v, ['percent', 'role', 'status', 'source', 'note']);

            if ($type === 'entity') {
                if ($asEntity === null) {
                    $this->skip('ownership', $sheet, $line, "the owner “{$v['owner']}” isn’t on the Entities sheet or in the app (for a person or outside party, set Owner type to Person or Other)");
                    continue;
                }
                if ($asEntity === $child) {
                    $this->skip('ownership', $sheet, $line, 'an entity can’t own itself');
                    continue;
                }
                if ($this->reaches($up, $asEntity, $child)) {
                    $this->skip('ownership', $sheet, $line, "{$this->nameOf($child)} already owns {$this->nameOf($asEntity)} (directly or through others), so this would make a loop");
                    continue;
                }
                $parent = $asEntity;
                $parentName = $this->nameOf($asEntity);
            } else {
                if ($asEntity !== null) {
                    $this->skip('ownership', $sheet, $line, "“{$v['owner']}” is an entity; set Owner type to Entity");
                    continue;
                }
                $ok = Organization::key($v['owner']);
                if (isset($owners[$ok])) {
                    $parent = 'o:' . $owners[$ok]['id'];
                    $parentName = $owners[$ok]['name'];
                } else {
                    $parent = "no:$ok";
                    $parentName = $v['owner'];
                    if (!isset($newOwners[$ok])) {
                        $newOwners[$ok] = true;
                        $this->ops[] = ['op' => 'owner', 'ref' => $parent, 'data' => ['name' => $v['owner'], 'kind' => $type === 'other' ? 'other' : 'person']];
                        $this->changes[] = ['sheet' => 'Ownership', 'action' => 'create', 'label' => 'New owner: ' . $v['owner'] . ($type === 'other' ? ' (outside party)' : ' (person)')];
                        $this->count('owners', 'create');
                    }
                }
            }
            if (isset($seen["$child|$parent"])) {
                $this->skip('ownership', $sheet, $line, "same link as row {$seen["$child|$parent"]}");
                continue;
            }
            $seen["$child|$parent"] = $line;
            $label = $parentName . ' owns ' . $this->nameOf($child) . (isset($data['percent']) ? ' (' . self::show('percent', $data['percent']) . ')' : '');
            $before = $links["$child|$parent"] ?? null;
            if ($before) {
                if ($before['status'] === 'confirmed') {
                    unset($data['status']); // an import never turns a confirmed link back to pending
                }
                $changes = self::changed($before, $data);
                if (!$changes) {
                    $this->count('ownership', 'unchanged');
                    continue;
                }
                $this->ops[] = ['op' => 'relationship', 'id' => (int) $before['id'], 'child' => $child, 'parent' => $parent, 'data' => $changes];
                $this->change('ownership', 'update', $label, $before, $changes);
            } else {
                if (str_starts_with($parent, 'e:') || str_starts_with($parent, 'n:')) {
                    $up[$child][] = $parent;
                }
                $this->ops[] = ['op' => 'relationship', 'id' => null, 'child' => $child, 'parent' => $parent, 'data' => $data];
                $this->change('ownership', 'create', $label);
            }
        }
    }

    /** True if walking up the ownership links from $from reaches $to. */
    private function reaches(array $up, string $from, string $to): bool
    {
        $stack = [$from];
        $seen = [];
        while ($stack) {
            $n = array_pop($stack);
            if ($n === $to) {
                return true;
            }
            if (isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            array_push($stack, ...($up[$n] ?? []));
        }
        return false;
    }

    private function properties(array $sheet): void
    {
        $db = [];
        foreach (Db::all('SELECT * FROM entity_property_links ORDER BY id') as $l) {
            $db[(int) $l['entity_id']][] = $l;
        }
        $seen = [];
        foreach ($sheet['rows'] as [$line, $row]) {
            $v = $this->cells($sheet, $line, $row);
            $ref = $this->entityRef('properties', $sheet, $line, $v['entity']);
            if ($ref === null) {
                continue;
            }
            if ($v['property'] === null) {
                $this->skip('properties', $sheet, $line, 'no property named');
                continue;
            }
            $propertyId = Organization::match('properties', $v['property']);
            $name = $propertyId !== null ? (string) Db::value('SELECT name FROM properties WHERE id = ?', [$propertyId]) : $v['property'];
            $pk = $propertyId !== null ? "p:$propertyId" : 'n:' . Organization::key($name);
            if (isset($seen["$ref|$pk"])) {
                $this->skip('properties', $sheet, $line, "same property as row {$seen["$ref|$pk"]}");
                continue;
            }
            $seen["$ref|$pk"] = $line;
            $role = $this->choice($sheet, $line, 'role', $v['role'], Entities::PROPERTY_ROLES);
            $status = $this->choice($sheet, $line, 'status', $v['status'], Entities::LINK_STATUSES);
            $data = self::present(['role' => $role, 'status' => $status, 'note' => $v['note']], ['role', 'status', 'note']);
            $eid = self::inApp($ref);
            $before = null;
            foreach ($eid !== null ? ($db[$eid] ?? []) : [] as $l) {
                if (($propertyId !== null && (int) $l['property_id'] === $propertyId)
                    || Organization::key($l['property_name']) === Organization::key($name) || Organization::key($l['property_name']) === Organization::key($v['property'])) {
                    $before = $l;
                    break;
                }
            }
            $label = $this->nameOf($ref) . ' — ' . $name;
            if ($before) {
                if ($before['status'] === 'confirmed') {
                    unset($data['status']);
                }
                if ($propertyId !== null && $before['property_id'] === null) {
                    $data['property_id'] = $propertyId;
                }
                $changes = self::changed($before, $data);
                if (!$changes) {
                    $this->count('properties', 'unchanged');
                    continue;
                }
                $this->ops[] = ['op' => 'property', 'entity' => $ref, 'id' => (int) $before['id'], 'data' => $changes];
                $this->change('properties', 'update', $label, $before, $changes);
            } else {
                $this->ops[] = ['op' => 'property', 'entity' => $ref, 'id' => null, 'data' => $data + ['property_id' => $propertyId, 'property_name' => $name]];
                $this->change('properties', 'create', $label . ($propertyId === null ? ' (no property record yet)' : ''));
            }
        }
    }

    private function reviews(array $sheet): void
    {
        $existing = array_flip(array_column(Db::all('SELECT fingerprint FROM entity_reviews'), 'fingerprint'));
        $seen = [];
        foreach ($sheet['rows'] as [$line, $row]) {
            $v = $this->cells($sheet, $line, $row);
            if ($v['title'] === null) {
                $this->skip('review', $sheet, $line, 'no issue described');
                continue;
            }
            $fingerprint = sha1(Organization::key((string) $v['entity']) . '|' . Organization::key($v['title']));
            if (isset($existing[$fingerprint])) {
                $this->count('review', 'unchanged'); // already in the app (perhaps resolved there): left as it is
                continue;
            }
            if (isset($seen[$fingerprint])) {
                $this->skip('review', $sheet, $line, "same item as row {$seen[$fingerprint]}");
                continue;
            }
            $seen[$fingerprint] = $line;
            $ref = $v['entity'] !== null ? $this->resolve($v['entity']) : null;
            $title = $v['title'];
            if ($v['entity'] !== null && $ref === null) {
                $title = mb_substr($v['entity'] . ': ' . $title, 0, 255); // not an entity the app knows: kept as a general item
            }
            $data = ['topic' => $this->choice($sheet, $line, 'topic', $v['topic'], Entities::TOPICS) ?? 'other',
                'severity' => $this->choice($sheet, $line, 'severity', $v['severity'], Entities::SEVERITIES) ?? 'medium',
                'title' => $title, 'detail' => $v['detail'], 'suggestion' => $v['suggestion'], 'source' => $v['source'], 'fingerprint' => $fingerprint];
            $this->ops[] = ['op' => 'review', 'entity' => $ref, 'data' => $data];
            $this->change('review', 'create', ($ref !== null ? $this->nameOf($ref) . ': ' : '') . $v['title']);
        }
    }

    // ---------------------------------------------------------------- applying

    /** Make the planned changes (inside the caller's transaction), each written to the audit log. */
    private function run(): array
    {
        $now = Time::nowDb();
        $ids = [];
        $owners = [];
        $guides = [];
        $created = 0;
        $updated = 0;
        $toLink = [];
        $entity = static function (?string $ref) use (&$ids): ?int {
            if ($ref === null) {
                return null;
            }
            return str_starts_with($ref, 'e:') ? (int) substr($ref, 2) : ($ids[$ref] ?? throw new \LogicException("Unresolved entity $ref"));
        };
        foreach ($this->ops as $op) {
            $id = $op['id'] ?? null;
            switch ($op['op']) {
                case 'entity':
                    if ($id === null) {
                        $id = Db::insert('entities', $op['core'] + ['kind' => 'other', 'sort' => 0, 'created_at' => $now, 'updated_at' => $now]);
                        Db::insert('entity_profiles', ['entity_id' => $id] + $op['profile'] + ['updated_at' => $now]);
                        $ids[$op['ref']] = $id;
                        Audit::log('entity_create', 'entity', $id, 'Entity added from the workbook: ' . $op['core']['name']);
                        $created++;
                        break;
                    }
                    $before = Db::one('SELECT * FROM entities WHERE id = ?', [$id]);
                    $profile = Db::one('SELECT * FROM entity_profiles WHERE entity_id = ?', [$id]);
                    if ($op['core']) {
                        Db::update('entities', $op['core'] + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                    }
                    if ($profile) {
                        Db::update('entity_profiles', $op['profile'] + ['updated_at' => $now], 'entity_id = :id', ['id' => $id]);
                    } else {
                        Db::insert('entity_profiles', ['entity_id' => $id] + $op['profile'] + ['updated_at' => $now]);
                    }
                    Audit::log('entity_update', 'entity', $id, 'Entity updated from the workbook: ' . $before['name'], Audit::diff($before + ($profile ?? []), $op['core'] + $op['profile']));
                    $updated++;
                    break;

                case 'registration':
                    $eid = $entity($op['entity']);
                    if ($id === null) {
                        $id = Db::insert('entity_registrations', $op['data'] + ['entity_id' => $eid, 'created_at' => $now, 'updated_at' => $now]);
                        Audit::log('entity_registration_create', 'entity', $eid, $op['data']['jurisdiction'] . ' registration added from the workbook');
                        $created++;
                    } else {
                        $before = Db::one('SELECT * FROM entity_registrations WHERE id = ?', [$id]);
                        Db::update('entity_registrations', $op['data'] + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                        Audit::log('entity_registration_update', 'entity', $eid, $before['jurisdiction'] . ' registration updated from the workbook', Audit::diff($before, $op['data']));
                        $updated++;
                    }
                    break;

                case 'guide':
                    if ($id === null) {
                        $guides[$op['ref']] = Db::insert('entity_guides', $op['data'] + ['created_at' => $now, 'updated_at' => $now]);
                        Audit::log('entity_guide_create', 'entity_guide', $guides[$op['ref']], 'Renewal guide added from the workbook: ' . $op['data']['title']);
                        $created++;
                    } else {
                        $before = Db::one('SELECT * FROM entity_guides WHERE id = ?', [$id]);
                        Db::update('entity_guides', $op['data'] + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                        Audit::log('entity_guide_update', 'entity_guide', $id, 'Renewal guide updated from the workbook: ' . $before['title'], Audit::diff($before, $op['data']));
                        $updated++;
                    }
                    break;

                case 'obligation':
                    $eid = $entity($op['entity']);
                    if ($op['guide'] !== null) {
                        $op['data']['guide_id'] = str_starts_with($op['guide'], 'g:') ? (int) substr($op['guide'], 2) : $guides[$op['guide']];
                    }
                    if ($id === null) {
                        $id = Db::insert('entity_obligations', $op['data'] + ['entity_id' => $eid, 'created_at' => $now, 'updated_at' => $now]);
                        Audit::log('entity_obligation_create', 'entity', $eid, $op['data']['title'] . ' added from the workbook');
                        $created++;
                    } else {
                        $before = Db::one('SELECT * FROM entity_obligations WHERE id = ?', [$id]);
                        Db::update('entity_obligations', $op['data'] + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                        Audit::log('entity_obligation_update', 'entity', $eid, $before['title'] . ' updated from the workbook', Audit::diff($before, $op['data']));
                        $updated++;
                    }
                    $toLink[] = [$id, $eid, $op['jurisdiction'], $op['data']['kind'] ?? null];
                    break;

                case 'owner':
                    $owners[$op['ref']] = Db::insert('entity_owners', $op['data'] + ['created_at' => $now, 'updated_at' => $now]);
                    Audit::log('entity_owner_create', 'entity_owner', $owners[$op['ref']], 'Owner added from the workbook: ' . $op['data']['name']);
                    $created++;
                    break;

                case 'relationship':
                    $child = $entity($op['child']);
                    $p = $op['parent'];
                    $parentEntity = str_starts_with($p, 'o:') || str_starts_with($p, 'no:') ? null : $entity($p);
                    $parentOwner = str_starts_with($p, 'o:') ? (int) substr($p, 2) : (str_starts_with($p, 'no:') ? $owners[$p] : null);
                    $label = ($parentEntity !== null ? Db::value('SELECT name FROM entities WHERE id = ?', [$parentEntity]) : Db::value('SELECT name FROM entity_owners WHERE id = ?', [$parentOwner]))
                        . ' → ' . Db::value('SELECT name FROM entities WHERE id = ?', [$child]);
                    if ($id === null) {
                        Db::insert('entity_relationships', $op['data'] + ['child_id' => $child, 'parent_entity_id' => $parentEntity, 'parent_owner_id' => $parentOwner, 'created_at' => $now, 'updated_at' => $now]);
                        Audit::log('entity_owner_link_create', 'entity', $child, 'Ownership added from the workbook: ' . $label);
                        $created++;
                    } else {
                        $before = Db::one('SELECT * FROM entity_relationships WHERE id = ?', [$id]);
                        Db::update('entity_relationships', $op['data'] + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                        Audit::log('entity_owner_link_update', 'entity', $child, 'Ownership updated from the workbook: ' . $label, Audit::diff($before, $op['data']));
                        $updated++;
                    }
                    break;

                case 'property':
                    $eid = $entity($op['entity']);
                    if ($id === null) {
                        Db::insert('entity_property_links', $op['data'] + ['entity_id' => $eid, 'created_at' => $now, 'updated_at' => $now]);
                        Audit::log('entity_property_create', 'entity', $eid, 'Property link added from the workbook: ' . $op['data']['property_name']);
                        $created++;
                    } else {
                        $before = Db::one('SELECT * FROM entity_property_links WHERE id = ?', [$id]);
                        Db::update('entity_property_links', $op['data'] + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                        Audit::log('entity_property_update', 'entity', $eid, 'Property link updated from the workbook: ' . $before['property_name'], Audit::diff($before, $op['data']));
                        $updated++;
                    }
                    break;

                case 'review':
                    $eid = $entity($op['entity']);
                    $rid = Db::insert('entity_reviews', $op['data'] + ['entity_id' => $eid, 'created_at' => $now, 'updated_at' => $now]);
                    Audit::log('entity_review_create', $eid !== null ? 'entity' : 'entity_review', $eid ?? $rid, 'Review item added from the workbook: ' . $op['data']['title']);
                    $created++;
                    break;
            }
        }
        // Tie each deadline to the registration it belongs to, when that's clear.
        foreach ($toLink as [$oid, $eid, $jurisdiction, $kind]) {
            if ($jurisdiction === null || Db::value('SELECT registration_id FROM entity_obligations WHERE id = ?', [$oid])) {
                continue;
            }
            $kind ??= Db::value('SELECT kind FROM entity_obligations WHERE id = ?', [$oid]);
            $regs = array_values(array_filter(Db::all('SELECT id, kind, jurisdiction FROM entity_registrations WHERE entity_id = ? ORDER BY id', [$eid]),
                static fn ($r) => Organization::key($r['jurisdiction']) === Organization::key($jurisdiction)));
            if (count($regs) > 1) {
                $prefer = in_array($kind, ['license_renewal', 'annual_tax'], true) ? ['license'] : ['home', 'foreign'];
                $regs = array_values(array_filter($regs, static fn ($r) => in_array($r['kind'], $prefer, true)));
            }
            if (count($regs) === 1) {
                Db::update('entity_obligations', ['registration_id' => (int) $regs[0]['id']], 'id = :id', ['id' => $oid]);
            }
        }
        return ['created' => $created, 'updated' => $updated];
    }
}
