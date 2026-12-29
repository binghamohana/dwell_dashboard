<?php
declare(strict_types=1);

namespace Dwell\Org;

use Dwell\Core\AppError;
use Dwell\Core\Audit;
use Dwell\Core\Db;
use Dwell\Core\Time;
use Dwell\Core\Util;
use Dwell\Employees\Employees;

/**
 * Shared organization records: companies (brands), legal entities, properties/offices and
 * departments. Every module links to these by ID; spellings from spreadsheets are matched
 * through each record's aliases, so "EastGAte" and "EastGate" are the same property.
 *
 * How they fit together, for the org chart: an entity can be under the oversight of another; a
 * department can be a division of one entity; a property can be part of a property group. Entities and
 * departments can be overseen by several people at once (equals, not levels); a property has one manager.
 */
final class Organization
{
    public const KINDS = [
        'brands'      => ['label' => 'Company', 'fields' => ['name', 'color', 'sort', 'is_active']],
        'entities'    => ['label' => 'Legal entity', 'fields' => ['name', 'legal_name', 'kind', 'brand_id', 'oversight_entity_id', 'aliases', 'sort', 'is_active']],
        'properties'  => ['label' => 'Property', 'fields' => ['name', 'short_name', 'kind', 'brand_id', 'parent_id', 'address', 'manager_id', 'aliases', 'sort', 'is_active']],
        'departments' => ['label' => 'Department', 'fields' => ['name', 'entity_id', 'aliases', 'sort', 'is_active']],
    ];

    private const EMPLOYEE_COLUMN = ['brands' => 'brand_id', 'entities' => 'entity_id', 'properties' => 'property_id', 'departments' => 'department_id'];

    /** Audit-log subject type for each table (entries before this release used "entitie" and "propertie"). */
    public const SUBJECT = ['brands' => 'brand', 'entities' => 'entity', 'properties' => 'property', 'departments' => 'department'];

    /** Tables whose records can have overseers (org_overseers.subject). */
    public const OVERSEEN = ['entities' => 'entity', 'departments' => 'department'];

    private static ?array $cache = null;

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** Everything, keyed by type, each list ordered for display. */
    public static function all(): array
    {
        if (self::$cache === null) {
            $out = [];
            $overseers = [];
            foreach (Db::all('SELECT o.subject, o.subject_id, o.employee_id, o.label, e.first_name, e.last_name, e.preferred_name, e.status
                              FROM org_overseers o JOIN employees e ON e.id = o.employee_id ORDER BY o.subject, o.subject_id, o.sort, e.last_name') as $o) {
                $overseers[$o['subject']][(int) $o['subject_id']][] = ['id' => (int) $o['employee_id'], 'name' => Employees::displayName($o),
                    'label' => $o['label'], 'left' => $o['status'] === 'terminated'];
            }
            $managers = [];
            foreach (Db::all('SELECT id, first_name, last_name, preferred_name, status FROM employees WHERE id IN (SELECT manager_id FROM properties WHERE manager_id IS NOT NULL)') as $m) {
                $managers[(int) $m['id']] = ['id' => (int) $m['id'], 'name' => Employees::displayName($m), 'left' => $m['status'] === 'terminated'];
            }
            foreach (array_keys(self::KINDS) as $table) {
                $col = self::EMPLOYEE_COLUMN[$table];
                // Entities kept only as business records (added under Entities, nobody employed, current or former).
                $extra = $table === 'entities' ? ", (t.kind = 'other' AND EXISTS (SELECT 1 FROM entity_profiles p WHERE p.entity_id = t.id)
                    AND NOT EXISTS (SELECT 1 FROM employees x WHERE x.entity_id = t.id)) AS business_only" : '';
                $rows = Db::all("SELECT t.*, (SELECT COUNT(*) FROM employees e WHERE e.$col = t.id AND e.status <> 'terminated') AS people$extra
                                 FROM $table t ORDER BY t.is_active DESC, t.sort, t.name");
                foreach ($rows as &$r) {
                    $r['id'] = (int) $r['id'];
                    $r['is_active'] = (bool) $r['is_active'];
                    $r['people'] = (int) $r['people'];
                    $r['sort'] = (int) $r['sort'];
                    if (array_key_exists('business_only', $r)) {
                        $r['business_only'] = (bool) $r['business_only'];
                    }
                    foreach (['brand_id', 'manager_id', 'parent_id', 'entity_id', 'oversight_entity_id'] as $fk) {
                        if (array_key_exists($fk, $r)) {
                            $r[$fk] = $r[$fk] === null ? null : (int) $r[$fk];
                        }
                    }
                    if (isset(self::OVERSEEN[$table])) {
                        $r['overseers'] = $overseers[self::OVERSEEN[$table]][$r['id']] ?? [];
                    }
                    if (array_key_exists('manager_id', $r)) {
                        $r['manager'] = $managers[$r['manager_id']] ?? null;
                    }
                    unset($r['created_at'], $r['updated_at']);
                }
                $out[$table] = $rows;
            }
            self::$cache = $out;
        }
        return self::$cache;
    }

    public static function byId(string $table): array
    {
        $out = [];
        foreach (self::all()[$table] as $r) {
            $out[$r['id']] = $r;
        }
        return $out;
    }

    public static function get(string $table, ?int $id): ?array
    {
        return $id ? (self::byId($table)[$id] ?? null) : null;
    }

    /** A property and, when it is a group, every property in it. */
    public static function propertyGroup(int $id): array
    {
        $ids = [$id];
        foreach (self::all()['properties'] as $p) {
            if ($p['parent_id'] === $id) {
                $ids[] = $p['id'];
            }
        }
        return $ids;
    }

    public static function save(string $table, array $input): int
    {
        if (!isset(self::KINDS[$table])) {
            throw new AppError('Unknown record type.');
        }
        $id = Util::intOrNull($input['id'] ?? null);
        $before = $id ? Db::one("SELECT * FROM $table WHERE id = ?", [$id]) : null;
        if ($id && !$before) {
            throw AppError::notFound();
        }
        $data = [];
        foreach (self::KINDS[$table]['fields'] as $f) {
            if (!array_key_exists($f, $input) && $before) {
                continue;
            }
            $v = $input[$f] ?? null;
            switch ($f) {
                case 'name':
                    $data[$f] = Util::cleanText($v, $table === 'brands' || $table === 'departments' ? 120 : 160);
                    if ($data[$f] === '') {
                        throw new AppError('Please enter a name.', 400, 'name');
                    }
                    $dupe = Db::value("SELECT id FROM $table WHERE name = ? AND id <> ?", [$data[$f], $id ?? 0]);
                    if ($dupe) {
                        throw new AppError('There is already one with that name.', 400, 'name');
                    }
                    break;
                case 'color':
                    $v = strtoupper(trim((string) $v));
                    if (!preg_match('/^#[0-9A-F]{6}$/', $v)) {
                        throw new AppError('Pick a color like #113263.', 400, 'color');
                    }
                    $data[$f] = $v;
                    break;
                case 'kind':
                    $allowed = $table === 'entities' ? ['employer', 'contractor', 'other'] : ['property', 'office', 'team', 'other'];
                    $data[$f] = in_array($v, $allowed, true) ? $v : $allowed[0];
                    break;
                case 'brand_id':
                    $data[$f] = Util::intOrNull($v);
                    if ($data[$f] && !Db::value('SELECT id FROM brands WHERE id = ?', [$data[$f]])) {
                        throw new AppError('Unknown company.', 400, 'brand_id');
                    }
                    break;
                case 'manager_id':
                    $data[$f] = Util::intOrNull($v);
                    if ($data[$f] && !Db::value('SELECT id FROM employees WHERE id = ?', [$data[$f]])) {
                        throw new AppError('Unknown person.', 400, 'manager_id');
                    }
                    break;
                case 'entity_id':
                    $data[$f] = Util::intOrNull($v);
                    if ($data[$f] && !Db::value('SELECT id FROM entities WHERE id = ?', [$data[$f]])) {
                        throw new AppError('Unknown legal entity.', 400, 'entity_id');
                    }
                    break;
                case 'parent_id':
                    $data[$f] = Util::intOrNull($v);
                    if ($data[$f]) {
                        $parent = Db::one('SELECT id, name, parent_id FROM properties WHERE id = ?', [$data[$f]]);
                        if (!$parent || $data[$f] === $id) {
                            throw new AppError('Please pick another property.', 400, 'parent_id');
                        }
                        // One level only: a group holds properties, not other groups.
                        if ($parent['parent_id'] || ($id && Db::value('SELECT id FROM properties WHERE parent_id = ? LIMIT 1', [$id]))) {
                            throw new AppError('A property group can’t be inside another group.', 400, 'parent_id');
                        }
                    }
                    break;
                case 'oversight_entity_id':
                    $data[$f] = Util::intOrNull($v);
                    for ($up = $data[$f], $i = 0; $up && $i < 50; $i++) {
                        $row = Db::one('SELECT id, oversight_entity_id FROM entities WHERE id = ?', [$up]);
                        if (!$row || $up === $id) {
                            throw new AppError($row ? 'That would put this entity under itself.' : 'Unknown legal entity.', 400, 'oversight_entity_id');
                        }
                        $up = $row['oversight_entity_id'] ? (int) $row['oversight_entity_id'] : null;
                    }
                    break;
                case 'aliases':
                    $lines = array_filter(array_map(static fn ($l) => Util::cleanText($l, 120), preg_split('/\n+/', (string) $v) ?: []));
                    $data[$f] = $lines ? mb_substr(implode("\n", array_unique($lines)), 0, 1000) : null;
                    break;
                case 'sort':
                    $data[$f] = max(-999, min(999, (int) $v));
                    break;
                case 'is_active':
                    $data[$f] = $v === null ? 1 : (filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
                    break;
                default:
                    $data[$f] = Util::nullable(Util::cleanText($v, $f === 'address' ? 255 : 190));
            }
        }
        // Overseers stay as they are when the input doesn't mention them.
        $overseers = isset(self::OVERSEEN[$table]) && array_key_exists('overseers', $input) ? self::cleanOverseers($input['overseers']) : null;
        $data['updated_at'] = Time::nowDb();
        return Db::transaction(static function () use ($table, $id, $before, $data, $overseers) {
            if ($id) {
                $changes = Audit::diff($before, $data);
                if ($overseers !== null && ($diff = self::saveOverseers($table, $id, $overseers))) {
                    $changes['overseers'] = $diff;
                }
                Db::update($table, $data, 'id = :id', ['id' => $id]);
                Audit::log('org_update', self::SUBJECT[$table], $id, self::KINDS[$table]['label'] . ' updated: ' . ($data['name'] ?? $before['name']), $changes);
            } else {
                $data['created_at'] = Time::nowDb();
                $id = Db::insert($table, $data);
                if ($overseers) {
                    self::saveOverseers($table, $id, $overseers);
                }
                Audit::log('org_create', self::SUBJECT[$table], $id, self::KINDS[$table]['label'] . ' added: ' . $data['name']);
            }
            self::flush();
            return $id;
        });
    }

    /** [[id, label], …] from input: real people, each once. */
    private static function cleanOverseers(mixed $in): array
    {
        $out = [];
        foreach ((array) $in as $o) {
            $eid = Util::intOrNull(is_array($o) ? ($o['id'] ?? null) : $o);
            if (!$eid || isset($out[$eid])) {
                continue;
            }
            if (!Db::value('SELECT id FROM employees WHERE id = ?', [$eid])) {
                throw new AppError('Please pick people from the list.', 400, 'overseers');
            }
            $out[$eid] = ['id' => $eid, 'label' => Util::nullable(Util::cleanText(is_array($o) ? ($o['label'] ?? '') : '', 80))];
        }
        return array_values($out);
    }

    /** Replace a record's overseers. Returns the change for the audit log, or null when nothing changed. */
    private static function saveOverseers(string $table, int $id, array $overseers): ?array
    {
        $subject = self::OVERSEEN[$table];
        $show = static function () use ($subject, $id): ?string {
            $rows = Db::all('SELECT e.first_name, e.last_name, e.preferred_name, o.label FROM org_overseers o JOIN employees e ON e.id = o.employee_id
                             WHERE o.subject = ? AND o.subject_id = ? ORDER BY o.sort', [$subject, $id]);
            return implode(', ', array_map(static fn ($r) => Employees::displayName($r) . ($r['label'] ? ' (' . $r['label'] . ')' : ''), $rows)) ?: null;
        };
        $from = $show();
        Db::run('DELETE FROM org_overseers WHERE subject = ? AND subject_id = ?', [$subject, $id]);
        foreach ($overseers as $i => $o) {
            Db::insert('org_overseers', ['subject' => $subject, 'subject_id' => $id, 'employee_id' => $o['id'], 'label' => $o['label'], 'sort' => $i]);
        }
        $to = $show();
        return $from === $to ? null : ['from' => $from, 'to' => $to];
    }

    public static function delete(string $table, int $id): void
    {
        if (!isset(self::KINDS[$table])) {
            throw new AppError('Unknown record type.');
        }
        $row = Db::one("SELECT * FROM $table WHERE id = ?", [$id]);
        if (!$row) {
            throw AppError::notFound();
        }
        $col = self::EMPLOYEE_COLUMN[$table];
        $used = (int) Db::value("SELECT COUNT(*) FROM employees WHERE $col = ?", [$id]);
        if ($table === 'brands') {
            $used += (int) Db::value('SELECT COUNT(*) FROM entities WHERE brand_id = ?', [$id]) + (int) Db::value('SELECT COUNT(*) FROM properties WHERE brand_id = ?', [$id]);
        }
        if ($table === 'properties') {
            $used += (int) Db::value('SELECT COUNT(*) FROM employee_properties WHERE property_id = ?', [$id])
                + (int) Db::value('SELECT COUNT(*) FROM entity_property_links WHERE property_id = ?', [$id])
                + (int) Db::value('SELECT COUNT(*) FROM properties WHERE parent_id = ?', [$id]);
        }
        if ($table === 'entities') {
            $used += (int) Db::value("SELECT COUNT(*) FROM user_scopes WHERE scope = 'entity' AND scope_id = ?", [$id])
                + (int) Db::value('SELECT COUNT(*) FROM departments WHERE entity_id = ?', [$id])
                + (int) Db::value('SELECT COUNT(*) FROM entities WHERE oversight_entity_id = ?', [$id]);
            // Business records (Entities module) would be deleted with it, and this page can't show them.
            if (\Dwell\Entities\Entities::hasRecords($id)) {
                throw new AppError('This entity has business records (registrations, deadlines, ownership or review items) under Entities. Delete it there, or turn off “Active” instead.');
            }
        }
        if ($used) {
            throw new AppError('This is still linked to people or other records. Turn off “Active” instead, so history is kept.');
        }
        if (isset(self::OVERSEEN[$table])) {
            Db::run('DELETE FROM org_overseers WHERE subject = ? AND subject_id = ?', [self::OVERSEEN[$table], $id]);
        }
        Db::run("DELETE FROM $table WHERE id = ?", [$id]);
        Audit::log('org_delete', self::SUBJECT[$table], $id, self::KINDS[$table]['label'] . ' deleted: ' . $row['name']);
        self::flush();
    }

    /** Comparable form of a spelling: "GROVE PARK RENEWAL,INC." → "groveparkrenewalinc". */
    public static function key(string $value): string
    {
        $value = mb_strtolower(trim($value));
        if (preg_match('/^\d+\.0+$/', $value)) {
            $value = (string) (int) $value; // 750.0 from a spreadsheet number cell
        }
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? '';
    }

    /** Find a record by name, short name or alias. */
    public static function match(string $table, ?string $value): ?int
    {
        $k = self::key((string) $value);
        if ($k === '') {
            return null;
        }
        foreach (self::all()[$table] as $r) {
            $names = array_merge([$r['name'], $r['short_name'] ?? '', $r['legal_name'] ?? ''], preg_split('/\n/', (string) ($r['aliases'] ?? '')) ?: []);
            foreach ($names as $n) {
                if ($n !== '' && self::key($n) === $k) {
                    return $r['id'];
                }
            }
        }
        return null;
    }

    /** Remember an extra spelling for a record (used when an import maps a new value). */
    public static function addAlias(string $table, int $id, string $alias): void
    {
        $row = Db::one("SELECT name, aliases FROM $table WHERE id = ?", [$id]);
        if (!$row || self::match($table, $alias) === $id) {
            return;
        }
        $aliases = array_filter(preg_split('/\n/', (string) $row['aliases']) ?: []);
        $aliases[] = Util::cleanText($alias, 120);
        Db::update($table, ['aliases' => mb_substr(implode("\n", array_unique($aliases)), 0, 1000), 'updated_at' => Time::nowDb()], 'id = :id', ['id' => $id]);
        self::flush();
    }
}
