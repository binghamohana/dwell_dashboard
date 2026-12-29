<?php
declare(strict_types=1);

namespace Dwell\Entities;

use Dwell\Core\Access;
use Dwell\Core\AppError;
use Dwell\Core\Audit;
use Dwell\Core\Db;
use Dwell\Core\Time;
use Dwell\Core\Util;
use Dwell\Org\Organization;

/**
 * Business entities: legal details, registrations, recurring filings and how to renew them, ownership and
 * property links for the records in `entities`. Only executives and administrators given entity access reach any of this
 * (Access::can, checked by the router before every action).
 *
 * The screen loads everything at once (overview) and draws the map, list, due dates and review list
 * from it; each change is a small save, after which the screen loads the overview again.
 */
final class Entities
{
    public const TYPES = ['LLC', 'Corporation', 'Nonprofit corporation', 'Trust', 'Partnership', 'Other'];
    public const STATUSES = ['active' => 'Active', 'inactive' => 'Inactive', 'closed' => 'Closed', 'unknown' => 'Not confirmed'];
    public const REG_KINDS = ['home' => 'Home state', 'foreign' => 'Registered in another state', 'license' => 'Local license', 'account' => 'Tax or payroll account', 'other' => 'Other'];
    public const STANDINGS = ['good' => 'Good standing', 'attention' => 'Needs attention', 'bad' => 'Not in good standing', 'closed' => 'Closed', 'unknown' => 'Not verified'];
    public const OBL_KINDS = ['annual_registration' => 'Annual registration', 'annual_report' => 'Annual report', 'franchise_tax' => 'Franchise tax',
        'annual_tax' => 'Annual tax', 'license_renewal' => 'License renewal', 'agent_fee' => 'Registered agent fee', 'other' => 'Other'];
    public const FREQUENCIES = ['annual' => 'Every year', 'quarterly' => 'Every quarter', 'monthly' => 'Every month', 'one_time' => 'One time', 'other' => 'Other'];
    public const OWNER_KINDS = ['person' => 'Person', 'other' => 'Trust or outside company'];
    public const LINK_STATUSES = ['pending' => 'Pending', 'confirmed' => 'Confirmed'];
    public const PROPERTY_ROLES = ['owns' => 'Owns', 'operates' => 'Operates', 'manages' => 'Manages', 'other' => 'Other'];
    public const TOPICS = ['conflict' => 'Conflict', 'relationship' => 'Relationship', 'registration' => 'Registration', 'deadline' => 'Deadline',
        'missing' => 'Missing information', 'other' => 'Other'];
    public const SEVERITIES = ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];

    /** field => rule: text:MAX, note:MAX (several lines), date, url, bool, money, int:MIN:MAX:DEFAULT, enum:CONSTANT */
    public const PROFILE_SPEC = [
        'entity_type' => 'text:60', 'status' => 'enum:STATUSES', 'formation_state' => 'text:40', 'formation_date' => 'date', 'file_number' => 'text:60',
        'ein_note' => 'text:190', 'federal_start' => 'date', 'dba' => 'text:255', 'sic' => 'text:60', 'naics' => 'text:120',
        'principal_address' => 'text:255', 'mailing_address' => 'text:255', 'notes' => 'note:5000',
    ];
    public const REGISTRATION_SPEC = [
        'kind' => 'enum:REG_KINDS', 'jurisdiction' => 'text:80', 'agency' => 'text:120', 'file_number' => 'text:60', 'account_number' => 'text:60',
        'registered_on' => 'date',
        'status' => 'text:80', 'standing' => 'enum:STANDINGS', 'status_checked_on' => 'date', 'status_source' => 'text:190',
        'registered_agent' => 'text:190', 'agent_address' => 'text:255', 'last_annual_filing' => 'text:20', 'expires_on' => 'date',
        'record_url' => 'url', 'lookup_hint' => 'text:190', 'handled_by' => 'text:120', 'dba' => 'text:190', 'address' => 'text:255', 'notes' => 'note:5000',
    ];
    public const OBLIGATION_SPEC = [
        'title' => 'text:160', 'kind' => 'enum:OBL_KINDS', 'jurisdiction' => 'text:80', 'frequency' => 'enum:FREQUENCIES', 'due_rule' => 'note:500',
        'next_due_date' => 'date', 'window_opens' => 'date', 'amount' => 'money', 'amount_note' => 'text:255', 'amount_verified' => 'bool',
        'file_url' => 'url', 'info_url' => 'url', 'verified_on' => 'date', 'handled_by' => 'text:120', 'follow_up' => 'bool', 'follow_up_note' => 'note:500',
        'reminder_days' => 'int:0:365:30', 'last_done_on' => 'date', 'last_done_note' => 'text:255', 'is_active' => 'bool', 'notes' => 'note:5000',
    ];
    /** How to renew, shared by every entity with that filing. have_ready, steps and watch_out: one item per line. */
    public const GUIDE_SPEC = [
        'title' => 'text:160', 'jurisdiction' => 'text:80', 'summary' => 'note:500', 'portal_name' => 'text:120', 'portal_url' => 'url', 'sign_in' => 'note:500',
        'have_ready' => 'note:5000', 'steps' => 'note:8000', 'watch_out' => 'note:5000', 'contact' => 'note:1000', 'source' => 'note:500', 'checked_on' => 'date',
    ];
    public const RELATIONSHIP_SPEC = ['percent' => 'percent', 'role' => 'text:80', 'status' => 'enum:LINK_STATUSES', 'source' => 'text:190', 'note' => 'note:500'];
    public const PROPERTY_SPEC = ['role' => 'enum:PROPERTY_ROLES', 'status' => 'enum:LINK_STATUSES', 'note' => 'note:500'];
    public const REVIEW_SPEC = ['topic' => 'enum:TOPICS', 'severity' => 'enum:SEVERITIES', 'title' => 'text:255', 'detail' => 'note:5000',
        'suggestion' => 'note:500', 'source' => 'text:255'];

    public static function labels(): array
    {
        return [
            'types' => self::TYPES, 'statuses' => self::STATUSES, 'reg_kinds' => self::REG_KINDS, 'standings' => self::STANDINGS,
            'obl_kinds' => self::OBL_KINDS, 'frequencies' => self::FREQUENCIES, 'owner_kinds' => self::OWNER_KINDS,
            'link_statuses' => self::LINK_STATUSES, 'property_roles' => self::PROPERTY_ROLES, 'topics' => self::TOPICS, 'severities' => self::SEVERITIES,
        ];
    }

    // ---------------------------------------------------------------- reading

    /** Everything the Entities screen needs. EINs are masked; the full number needs entities.ein. */
    public static function overview(array $user): array
    {
        $today = Time::today();
        $entities = Db::all("SELECT e.id, e.name, e.legal_name, e.kind, e.brand_id, e.aliases, e.is_active,
                (SELECT COUNT(*) FROM employees x WHERE x.entity_id = e.id AND x.status <> 'terminated') AS people,
                p.entity_id AS profile_id, p.entity_type, p.status, p.formation_state, p.formation_date, p.file_number, p.ein, p.ein_note,
                p.federal_start, p.dba, p.sic, p.naics, p.principal_address, p.mailing_address, p.notes, p.updated_at AS profile_updated_at
            FROM entities e LEFT JOIN entity_profiles p ON p.entity_id = e.id
            WHERE e.kind <> 'contractor'
            ORDER BY e.name");
        foreach ($entities as &$e) {
            $e['id'] = (int) $e['id'];
            $e['brand_id'] = $e['brand_id'] === null ? null : (int) $e['brand_id'];
            $e['is_active'] = (bool) $e['is_active'];
            $e['people'] = (int) $e['people'];
            $e['has_profile'] = $e['profile_id'] !== null;
            $e['status'] = $e['status'] ?? 'unknown';
            $e['has_ein'] = $e['ein'] !== null;
            $e['ein_masked'] = self::mask($e['ein']);
            unset($e['ein'], $e['profile_id']);
        }
        unset($e);

        $registrations = Db::all("SELECT * FROM entity_registrations ORDER BY entity_id, FIELD(kind, 'home', 'foreign', 'license', 'account', 'other'), jurisdiction, id");
        foreach ($registrations as &$r) {
            $r['id'] = (int) $r['id'];
            $r['entity_id'] = (int) $r['entity_id'];
            unset($r['created_at']);
        }
        unset($r);

        $obligations = Db::all('SELECT * FROM entity_obligations ORDER BY next_due_date IS NULL, next_due_date, title, id');
        foreach ($obligations as &$o) {
            $o = self::obligationView($o, $today);
        }
        unset($o);

        $guides = Db::all('SELECT * FROM entity_guides ORDER BY title');
        foreach ($guides as &$g) {
            $g['id'] = (int) $g['id'];
            unset($g['created_at']);
        }
        unset($g);

        $owners = array_map(static fn ($w) => ['id' => (int) $w['id']] + $w, Db::all('SELECT id, name, kind, notes FROM entity_owners ORDER BY name'));

        $relationships = Db::all('SELECT id, child_id, parent_entity_id, parent_owner_id, percent, role, status, source, note, updated_at FROM entity_relationships ORDER BY id');
        foreach ($relationships as &$l) {
            foreach (['id', 'child_id', 'parent_entity_id', 'parent_owner_id'] as $k) {
                $l[$k] = $l[$k] === null ? null : (int) $l[$k];
            }
            $l['percent'] = $l['percent'] === null ? null : (float) $l['percent'];
        }
        unset($l);

        $links = Db::all('SELECT l.id, l.entity_id, l.property_id, COALESCE(p.name, l.property_name) AS property_name, l.role, l.status, l.note
                          FROM entity_property_links l LEFT JOIN properties p ON p.id = l.property_id ORDER BY l.id');
        foreach ($links as &$l) {
            $l['id'] = (int) $l['id'];
            $l['entity_id'] = (int) $l['entity_id'];
            $l['property_id'] = $l['property_id'] === null ? null : (int) $l['property_id'];
        }
        unset($l);

        $reviews = Db::all("SELECT r.id, r.entity_id, r.topic, r.severity, r.title, r.detail, r.suggestion, r.source, r.status, r.resolution,
                                   r.resolved_at, u.name AS resolved_by, r.created_at
                            FROM entity_reviews r LEFT JOIN users u ON u.id = r.resolved_by
                            ORDER BY r.status = 'resolved', FIELD(r.severity, 'high', 'medium', 'low'), r.id");
        foreach ($reviews as &$v) {
            $v['id'] = (int) $v['id'];
            $v['entity_id'] = $v['entity_id'] === null ? null : (int) $v['entity_id'];
        }
        unset($v);

        return [
            'today'          => $today,
            'can_edit'       => Access::can($user, 'entities.edit'),
            'entities'       => $entities,
            'registrations'  => $registrations,
            'obligations'    => $obligations,
            'guides'         => $guides,
            'owners'         => $owners,
            'relationships'  => $relationships,
            'property_links' => $links,
            'reviews'        => $reviews,
            'properties'     => array_map(static fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name']], Db::all('SELECT id, name FROM properties WHERE is_active = 1 ORDER BY name')),
            'brands'         => array_map(static fn ($b) => ['id' => (int) $b['id'], 'name' => $b['name'], 'color' => $b['color']], Db::all('SELECT id, name, color FROM brands ORDER BY sort, name')),
            'labels'         => self::labels(),
        ];
    }

    public static function obligationView(array $o, string $today): array
    {
        foreach (['id', 'entity_id', 'reminder_days'] as $k) {
            $o[$k] = (int) $o[$k];
        }
        foreach (['registration_id', 'guide_id'] as $k) {
            $o[$k] = $o[$k] === null ? null : (int) $o[$k];
        }
        foreach (['amount_verified', 'follow_up', 'is_active'] as $k) {
            $o[$k] = (bool) $o[$k];
        }
        $o['amount'] = $o['amount_cents'] === null ? null : ((int) $o['amount_cents']) / 100;
        $o['days'] = $o['next_due_date'] ? Time::diffDays($today, $o['next_due_date']) : null;
        $o['remind_on'] = $o['next_due_date'] ? Time::addDays($o['next_due_date'], -$o['reminder_days']) : null;
        unset($o['created_at'], $o['amount_cents']);
        return $o;
    }

    /** "••-•••6789" */
    public static function mask(?string $ein): ?string
    {
        if ($ein === null || $ein === '') {
            return null;
        }
        $digits = preg_replace('/\D/', '', $ein) ?? '';
        return strlen($digits) >= 4 ? '••-•••' . substr($digits, -4) : '••••';
    }

    /** The full EIN, on request. Every look is written to the audit log. */
    public static function ein(int $id): string
    {
        $row = Db::one('SELECT e.name, p.ein FROM entities e JOIN entity_profiles p ON p.entity_id = e.id WHERE e.id = ?', [$id]);
        if (!$row || $row['ein'] === null) {
            throw AppError::notFound('No EIN is recorded for that entity.');
        }
        Audit::log('entity_ein_view', 'entity', $id, 'Viewed the EIN of ' . $row['name']);
        return (string) $row['ein'];
    }

    /** Changes to one entity and its records (newest first). */
    public static function history(int $id): array
    {
        if (!Db::value("SELECT id FROM entities WHERE id = ? AND kind <> 'contractor'", [$id])) {
            throw AppError::notFound();
        }
        $rows = Db::all("SELECT id, actor, action, summary, details, created_at FROM audit_log
                         WHERE subject_type IN ('entity', 'entitie') AND subject_id = ? ORDER BY id DESC LIMIT 60", [$id]);
        foreach ($rows as &$r) {
            $r['details'] = Util::decode($r['details'], null);
        }
        return $rows;
    }

    /** True when an entity has anything the Entities module keeps (deleting it would delete those). */
    public static function hasRecords(int $id): bool
    {
        return (bool) (Db::value('SELECT COUNT(*) FROM entity_profiles WHERE entity_id = ?', [$id])
            + Db::value('SELECT COUNT(*) FROM entity_registrations WHERE entity_id = ?', [$id])
            + Db::value('SELECT COUNT(*) FROM entity_obligations WHERE entity_id = ?', [$id])
            + Db::value('SELECT COUNT(*) FROM entity_relationships WHERE child_id = ? OR parent_entity_id = ?', [$id, $id])
            + Db::value('SELECT COUNT(*) FROM entity_property_links WHERE entity_id = ?', [$id])
            + Db::value('SELECT COUNT(*) FROM entity_reviews WHERE entity_id = ?', [$id]));
    }

    // ---------------------------------------------------------------- entities

    /** Add or change an entity and its legal details. Fields that aren't sent are left as they are. */
    public static function save(array $in): int
    {
        $id = Util::intOrNull($in['id'] ?? null);
        $before = $id ? Db::one("SELECT * FROM entities WHERE id = ? AND kind <> 'contractor'", [$id]) : null;
        if ($id && !$before) {
            throw AppError::notFound();
        }
        $beforeProfile = $id ? Db::one('SELECT * FROM entity_profiles WHERE entity_id = ?', [$id]) : null;

        $core = [];
        if (!$before || array_key_exists('name', $in)) {
            $name = Util::cleanText($in['name'] ?? '', 160);
            if ($name === '') {
                throw new AppError('Please enter a name.', 400, 'name');
            }
            if (Db::value('SELECT id FROM entities WHERE name = ? AND id <> ?', [$name, $id ?? 0])) {
                throw new AppError('There is already an entity with that name.', 400, 'name');
            }
            $core['name'] = $name;
        }
        if (array_key_exists('legal_name', $in)) {
            $core['legal_name'] = Util::nullable(Util::cleanText($in['legal_name'], 190));
        }
        if (array_key_exists('aliases', $in)) {
            $core['aliases'] = self::aliases((string) $in['aliases']);
        }
        if (array_key_exists('brand_id', $in)) {
            $core['brand_id'] = Util::intOrNull($in['brand_id']);
            if ($core['brand_id'] && !Db::value('SELECT id FROM brands WHERE id = ?', [$core['brand_id']])) {
                throw new AppError('Unknown company.', 400, 'brand_id');
            }
        }
        if (array_key_exists('is_active', $in)) {
            $core['is_active'] = self::bool($in['is_active']);
        }

        $profile = self::normalize(self::PROFILE_SPEC, $in);
        if (!empty($in['ein_clear'])) {
            $profile['ein'] = null;
        } elseif (trim((string) ($in['ein'] ?? '')) !== '') {
            $profile['ein'] = self::ein9($in['ein'], 'ein');
        }

        $id = Db::transaction(static function () use ($id, $before, $beforeProfile, $core, $profile) {
            $now = Time::nowDb();
            if ($before) {
                if ($core) {
                    Db::update('entities', $core + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                }
            } else {
                $id = Db::insert('entities', $core + ['kind' => 'other', 'sort' => 0, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
            }
            if ($profile || !$beforeProfile) {
                if ($beforeProfile) {
                    Db::update('entity_profiles', $profile + ['updated_at' => $now], 'entity_id = :id', ['id' => $id]);
                } else {
                    Db::insert('entity_profiles', ['entity_id' => $id] + $profile + ['updated_at' => $now]);
                }
            }
            $name = $core['name'] ?? $before['name'];
            if ($before) {
                $changes = self::diff(($before ?? []) + ($beforeProfile ?? []), $core + $profile);
                if ($changes) {
                    Audit::log('entity_update', 'entity', $id, 'Entity updated: ' . $name, $changes);
                }
            } else {
                Audit::log('entity_create', 'entity', $id, 'Entity added: ' . $name);
            }
            return $id;
        });
        Organization::flush();
        return (int) $id;
    }

    public static function delete(int $id): void
    {
        $row = Db::one("SELECT * FROM entities WHERE id = ? AND kind <> 'contractor'", [$id]);
        if (!$row) {
            throw AppError::notFound();
        }
        if (Db::value('SELECT COUNT(*) FROM employees WHERE entity_id = ?', [$id])) {
            throw new AppError('People records (current or past) list this entity as their employer. Change their employer first, or set the entity to Closed instead.');
        }
        if (Db::value("SELECT COUNT(*) FROM user_scopes WHERE scope = 'entity' AND scope_id = ?", [$id])) {
            throw new AppError('A user’s access is tied to this entity (Users & access). Remove that first.');
        }
        $owned = (int) Db::value('SELECT COUNT(*) FROM entity_relationships WHERE parent_entity_id = ?', [$id]);
        Db::run('DELETE FROM entities WHERE id = ?', [$id]);
        Db::run("DELETE FROM org_overseers WHERE subject = 'entity' AND subject_id = ?", [$id]);
        Audit::log('entity_delete', 'entity', $id, 'Entity deleted: ' . $row['name'] . ($owned ? " (it was listed as an owner of $owned)" : ''));
        Organization::flush();
    }

    // ---------------------------------------------------------------- registrations, deadlines

    public static function saveRegistration(array $in): int
    {
        return self::saveChild('entity_registrations', self::REGISTRATION_SPEC, $in, 'registration', static function (array &$data, ?array $before) {
            if (($data['jurisdiction'] ?? ($before['jurisdiction'] ?? null)) === null) {
                throw new AppError('Please enter where it’s registered: a state, city or county.', 400, 'jurisdiction');
            }
        }, static fn (array $row) => $row['jurisdiction'] . ' registration');
    }

    public static function deleteRegistration(int $id): void
    {
        self::deleteChild('entity_registrations', $id, 'registration', static fn (array $row) => $row['jurisdiction'] . ' registration');
    }

    public static function saveObligation(array $in): int
    {
        return self::saveChild('entity_obligations', self::OBLIGATION_SPEC, $in, 'obligation', static function (array &$data, ?array $before, int $entityId) use ($in) {
            $title = $data['title'] ?? ($before['title'] ?? null);
            if ($title === null) {
                throw new AppError('Please name the filing or payment.', 400, 'title');
            }
            foreach (Db::all('SELECT id, title FROM entity_obligations WHERE entity_id = ? AND id <> ?', [$entityId, $before['id'] ?? 0]) as $o) {
                if (Organization::key($o['title']) === Organization::key($title)) {
                    throw new AppError('This entity already has a deadline with that name.', 400, 'title');
                }
            }
            if (array_key_exists('amount', $data)) {
                $data['amount_cents'] = $data['amount'];
                unset($data['amount']);
            }
            if (array_key_exists('registration_id', $in)) {
                $rid = Util::intOrNull($in['registration_id']);
                if ($rid && !Db::value('SELECT id FROM entity_registrations WHERE id = ? AND entity_id = ?', [$rid, $entityId])) {
                    throw new AppError('Pick one of this entity’s registrations.', 400, 'registration_id');
                }
                $data['registration_id'] = $rid;
            }
            if (array_key_exists('guide_id', $in)) {
                $gid = Util::intOrNull($in['guide_id']);
                if ($gid && !Db::value('SELECT id FROM entity_guides WHERE id = ?', [$gid])) {
                    throw new AppError('Pick a guide from the list.', 400, 'guide_id');
                }
                $data['guide_id'] = $gid;
            }
        }, static fn (array $row) => $row['title']);
    }

    public static function deleteObligation(int $id): void
    {
        self::deleteChild('entity_obligations', $id, 'obligation', static fn (array $row) => $row['title']);
    }

    /**
     * Record that a filing or payment was done. Recurring ones move to their next due date (and the
     * filing window with it); one-time ones are closed. Follow-up flags for the finished cycle are cleared.
     */
    public static function markDone(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $o = Db::one('SELECT o.*, e.name AS entity_name FROM entity_obligations o JOIN entities e ON e.id = o.entity_id WHERE o.id = ?', [$id]);
        if (!$o) {
            throw AppError::notFound();
        }
        $doneOn = self::date($in['done_on'] ?? '', 'done_on') ?? Time::today();
        if ($doneOn > Time::today()) {
            throw new AppError('The date it was done can’t be in the future.', 400, 'done_on');
        }
        $data = [
            'last_done_on'   => $doneOn,
            'last_done_note' => Util::nullable(Util::cleanText($in['note'] ?? '', 255)),
            'follow_up'      => 0,
            'follow_up_note' => null,
        ];
        $step = ['annual' => 12, 'quarterly' => 3, 'monthly' => 1][$o['frequency']] ?? null;
        if ($step && $o['next_due_date']) {
            $data['next_due_date'] = self::addMonths($o['next_due_date'], $step);
            if ($o['window_opens']) {
                $data['window_opens'] = self::addMonths($o['window_opens'], $step);
            }
        } elseif ($o['frequency'] === 'one_time') {
            $data['is_active'] = 0;
        }
        Db::update('entity_obligations', $data + ['updated_at' => Time::nowDb()], 'id = :id', ['id' => $id]);
        Audit::log('entity_obligation_done', 'entity', (int) $o['entity_id'], $o['title'] . ' marked done for ' . $o['entity_name']
            . (isset($data['next_due_date']) ? '; next due ' . $data['next_due_date'] : ''), self::diff($o, $data));
        return self::obligationView(Db::one('SELECT * FROM entity_obligations WHERE id = ?', [$id]), Time::today());
    }

    /** Same day of the month, $months later (the 31st becomes the last day of a shorter month). */
    public static function addMonths(string $date, int $months): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        $m += $months;
        $y += intdiv($m - 1, 12);
        $m = (($m - 1) % 12) + 1;
        $last = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
        return sprintf('%04d-%02d-%02d', $y, $m, min($d, $last));
    }

    // ---------------------------------------------------------------- how to renew

    /** Add or change a renewal guide. Filings point to it (saveObligation, or the workbook's Guide column). */
    public static function saveGuide(array $in): int
    {
        $id = Util::intOrNull($in['id'] ?? null);
        $before = $id ? Db::one('SELECT * FROM entity_guides WHERE id = ?', [$id]) : null;
        if ($id && !$before) {
            throw AppError::notFound();
        }
        $data = self::normalize(self::GUIDE_SPEC, $in);
        $title = array_key_exists('title', $data) ? $data['title'] : ($before['title'] ?? null);
        if ($title === null) {
            throw new AppError('Please name the guide.', 400, 'title');
        }
        foreach (Db::all('SELECT title FROM entity_guides WHERE id <> ?', [$id ?? 0]) as $g) {
            if (Organization::key($g['title']) === Organization::key($title)) {
                throw new AppError('There is already a guide with that name.', 400, 'title');
            }
        }
        foreach ($data as $field => $v) {
            if (self::looksLikePassword($v)) {
                throw new AppError('That looks like a password. Name the password-manager item instead: everyone with entity access can read guides.', 400, $field);
            }
        }
        $now = Time::nowDb();
        if ($before) {
            Db::update('entity_guides', $data + ['updated_at' => $now], 'id = :id', ['id' => $id]);
            $changes = self::diff($before, $data);
            if ($changes) {
                Audit::log('entity_guide_update', 'entity_guide', $id, 'Renewal guide updated: ' . $title, $changes);
            }
        } else {
            $id = Db::insert('entity_guides', $data + ['created_at' => $now, 'updated_at' => $now]);
            Audit::log('entity_guide_create', 'entity_guide', $id, 'Renewal guide added: ' . $title);
        }
        return (int) $id;
    }

    /** The filings that used the guide are kept, without one. */
    public static function deleteGuide(int $id): void
    {
        $row = Db::one('SELECT * FROM entity_guides WHERE id = ?', [$id]);
        if (!$row) {
            throw AppError::notFound();
        }
        $used = (int) Db::value('SELECT COUNT(*) FROM entity_obligations WHERE guide_id = ?', [$id]);
        Db::run('DELETE FROM entity_guides WHERE id = ?', [$id]);
        Audit::log('entity_guide_delete', 'entity_guide', $id, 'Renewal guide deleted: ' . $row['title'] . ($used ? " ($used filings used it)" : ''));
    }

    /** "Password: hunter2", but not "Password: in 1Password" or "reset the password if it fails". */
    public static function looksLikePassword(mixed $v): bool
    {
        return is_string($v) && preg_match('/\b(?:passwords?|passcode|pwd|pw|security (?:question|answer)s?)\s*[:=]\s*(?!.*1\s?password)\S/iu', $v) === 1;
    }

    // ---------------------------------------------------------------- ownership

    /**
     * Add or change who owns an entity. The owner is another entity (parent_entity_id), an existing
     * person or outside party (parent_owner_id), or a new one typed by name (owner_name + owner_kind).
     */
    public static function saveRelationship(array $in): int
    {
        $id = Util::intOrNull($in['id'] ?? null);
        $before = $id ? Db::one('SELECT * FROM entity_relationships WHERE id = ?', [$id]) : null;
        if ($id && !$before) {
            throw AppError::notFound();
        }
        $childId = $before ? (int) $before['child_id'] : self::entityId($in['child_id'] ?? null, 'child_id');
        $data = self::normalize(self::RELATIONSHIP_SPEC, $in);

        return (int) Db::transaction(static function () use ($id, $before, $childId, $in, $data) {
            $ownerChange = !$before || array_key_exists('parent_entity_id', $in) || array_key_exists('parent_owner_id', $in) || trim((string) ($in['owner_name'] ?? '')) !== '';
            if ($ownerChange) {
                [$parentEntity, $parentOwner] = self::resolveOwner($in);
                if ($parentEntity === $childId) {
                    throw new AppError('An entity can’t own itself.', 400, 'parent_entity_id');
                }
                if ($parentEntity && self::wouldCycle($childId, $parentEntity, $id)) {
                    throw new AppError('That would make a loop: ' . self::name($childId) . ' already owns ' . self::name($parentEntity) . ' (directly or through other entities).', 400, 'parent_entity_id');
                }
                $dupe = $parentEntity
                    ? Db::value('SELECT id FROM entity_relationships WHERE child_id = ? AND parent_entity_id = ? AND id <> ?', [$childId, $parentEntity, $id ?? 0])
                    : Db::value('SELECT id FROM entity_relationships WHERE child_id = ? AND parent_owner_id = ? AND id <> ?', [$childId, $parentOwner, $id ?? 0]);
                if ($dupe) {
                    throw new AppError('That owner is already listed for this entity. Change that link instead.', 400, 'parent_entity_id');
                }
                $data['parent_entity_id'] = $parentEntity;
                $data['parent_owner_id'] = $parentOwner;
            }
            $now = Time::nowDb();
            $label = self::ownerName($data['parent_entity_id'] ?? $before['parent_entity_id'] ?? null, $data['parent_owner_id'] ?? $before['parent_owner_id'] ?? null) . ' → ' . self::name($childId);
            if ($before) {
                Db::update('entity_relationships', $data + ['updated_at' => $now], 'id = :id', ['id' => $id]);
                Audit::log('entity_owner_link_update', 'entity', $childId, 'Ownership updated: ' . $label, self::diff($before, $data));
            } else {
                $id = Db::insert('entity_relationships', $data + ['child_id' => $childId, 'created_at' => $now, 'updated_at' => $now]);
                Audit::log('entity_owner_link_create', 'entity', $childId, 'Ownership added: ' . $label);
            }
            return $id;
        });
    }

    public static function deleteRelationship(int $id): void
    {
        $row = Db::one('SELECT * FROM entity_relationships WHERE id = ?', [$id]);
        if (!$row) {
            throw AppError::notFound();
        }
        $label = self::ownerName($row['parent_entity_id'], $row['parent_owner_id']) . ' → ' . self::name((int) $row['child_id']);
        Db::run('DELETE FROM entity_relationships WHERE id = ?', [$id]);
        Audit::log('entity_owner_link_delete', 'entity', (int) $row['child_id'], 'Ownership removed: ' . $label);
    }

    /** True if making $parentId an owner of $childId would create a loop ($childId already owns $parentId). */
    public static function wouldCycle(int $childId, int $parentId, ?int $ignoreLinkId = null): bool
    {
        $up = [];
        foreach (Db::all('SELECT id, child_id, parent_entity_id FROM entity_relationships WHERE parent_entity_id IS NOT NULL') as $r) {
            if ((int) $r['id'] !== $ignoreLinkId) {
                $up[(int) $r['child_id']][] = (int) $r['parent_entity_id'];
            }
        }
        $stack = [$parentId];
        $seen = [];
        while ($stack) {
            $n = array_pop($stack);
            if ($n === $childId) {
                return true;
            }
            if (isset($seen[$n])) {
                continue;
            }
            $seen[$n] = true;
            foreach ($up[$n] ?? [] as $p) {
                $stack[] = $p;
            }
        }
        return false;
    }

    /** @return array{0: ?int, 1: ?int} [parent entity id, owner id] */
    private static function resolveOwner(array $in): array
    {
        $entity = Util::intOrNull($in['parent_entity_id'] ?? null);
        if ($entity) {
            return [self::entityId($entity, 'parent_entity_id'), null];
        }
        $owner = Util::intOrNull($in['parent_owner_id'] ?? null);
        if ($owner) {
            if (!Db::value('SELECT id FROM entity_owners WHERE id = ?', [$owner])) {
                throw new AppError('Pick an owner from the list.', 400, 'parent_owner_id');
            }
            return [null, $owner];
        }
        $name = Util::cleanText($in['owner_name'] ?? '', 160);
        if ($name === '') {
            throw new AppError('Choose who owns it.', 400, 'parent_entity_id');
        }
        $existing = Db::value('SELECT id FROM entity_owners WHERE name = ?', [$name]);
        if ($existing) {
            return [null, (int) $existing];
        }
        return [null, self::saveOwner(['name' => $name, 'kind' => $in['owner_kind'] ?? 'person'])];
    }

    public static function saveOwner(array $in): int
    {
        $id = Util::intOrNull($in['id'] ?? null);
        $before = $id ? Db::one('SELECT * FROM entity_owners WHERE id = ?', [$id]) : null;
        if ($id && !$before) {
            throw AppError::notFound();
        }
        $data = [];
        if (!$before || array_key_exists('name', $in)) {
            $data['name'] = Util::cleanText($in['name'] ?? '', 160);
            if ($data['name'] === '') {
                throw new AppError('Please enter a name.', 400, 'name');
            }
            if (Db::value('SELECT id FROM entity_owners WHERE name = ? AND id <> ?', [$data['name'], $id ?? 0])) {
                throw new AppError('There is already an owner with that name.', 400, 'name');
            }
            if (Db::value('SELECT id FROM entities WHERE name = ?', [$data['name']])) {
                throw new AppError('There is an entity with that name. Choose it from the entity list instead.', 400, 'name');
            }
        }
        $data += self::normalize(['kind' => 'enum:OWNER_KINDS', 'notes' => 'note:2000'], $in);
        $now = Time::nowDb();
        if ($before) {
            Db::update('entity_owners', $data + ['updated_at' => $now], 'id = :id', ['id' => $id]);
            Audit::log('entity_owner_update', 'entity_owner', $id, 'Owner updated: ' . ($data['name'] ?? $before['name']), self::diff($before, $data));
        } else {
            $id = Db::insert('entity_owners', $data + ['created_at' => $now, 'updated_at' => $now]);
            Audit::log('entity_owner_create', 'entity_owner', $id, 'Owner added: ' . $data['name']);
        }
        return (int) $id;
    }

    public static function deleteOwner(int $id): void
    {
        $row = Db::one('SELECT * FROM entity_owners WHERE id = ?', [$id]);
        if (!$row) {
            throw AppError::notFound();
        }
        if (Db::value('SELECT COUNT(*) FROM entity_relationships WHERE parent_owner_id = ?', [$id])) {
            throw new AppError('They’re still listed as an owner. Remove those ownership links first.');
        }
        Db::run('DELETE FROM entity_owners WHERE id = ?', [$id]);
        Audit::log('entity_owner_delete', 'entity_owner', $id, 'Owner deleted: ' . $row['name']);
    }

    // ---------------------------------------------------------------- properties, review list

    public static function savePropertyLink(array $in): int
    {
        return self::saveChild('entity_property_links', self::PROPERTY_SPEC, $in, 'property', static function (array &$data, ?array $before, int $entityId) use ($in) {
            if ($before && !array_key_exists('property_id', $in) && !array_key_exists('property_name', $in)) {
                return;
            }
            $propertyId = Util::intOrNull($in['property_id'] ?? null);
            $name = Util::cleanText($in['property_name'] ?? '', 190);
            if ($propertyId) {
                $name = (string) Db::value('SELECT name FROM properties WHERE id = ?', [$propertyId]);
                if ($name === '') {
                    throw new AppError('Pick a property from the list.', 400, 'property_id');
                }
            } elseif ($name === '') {
                throw new AppError('Pick a property, or type its name or address.', 400, 'property_id');
            }
            foreach (Db::all('SELECT id, property_id, property_name FROM entity_property_links WHERE entity_id = ? AND id <> ?', [$entityId, $before['id'] ?? 0]) as $l) {
                if (($propertyId && (int) $l['property_id'] === $propertyId) || (!$propertyId && Organization::key($l['property_name']) === Organization::key($name))) {
                    throw new AppError('That property is already linked to this entity.', 400, 'property_id');
                }
            }
            $data['property_id'] = $propertyId;
            $data['property_name'] = $name;
        }, static fn (array $row) => $row['property_name']);
    }

    public static function deletePropertyLink(int $id): void
    {
        self::deleteChild('entity_property_links', $id, 'property', static fn (array $row) => $row['property_name']);
    }

    /** Add or change a review item; action "resolve" (with a resolution) or "reopen" changes its status. */
    public static function saveReview(array $user, array $in): int
    {
        $id = Util::intOrNull($in['id'] ?? null);
        $before = $id ? Db::one('SELECT * FROM entity_reviews WHERE id = ?', [$id]) : null;
        if ($id && !$before) {
            throw AppError::notFound();
        }
        // 'op', not 'action': the API uses the action parameter for the route name and strips it from the input.
        $action = (string) ($in['op'] ?? 'save');
        $now = Time::nowDb();
        if ($before && $action === 'resolve') {
            $data = ['status' => 'resolved', 'resolution' => Util::nullable(Util::cleanText($in['resolution'] ?? '', 500, true)), 'resolved_by' => (int) $user['id'], 'resolved_at' => $now];
        } elseif ($before && $action === 'reopen') {
            $data = ['status' => 'open', 'resolved_by' => null, 'resolved_at' => null];
        } else {
            $action = 'save';
            $data = self::normalize(self::REVIEW_SPEC, $in);
            if (array_key_exists('entity_id', $in)) {
                $data['entity_id'] = Util::intOrNull($in['entity_id']) ? self::entityId($in['entity_id']) : null;
            }
            if (($data['title'] ?? ($before['title'] ?? null)) === null) {
                throw new AppError('Please describe the issue.', 400, 'title');
            }
        }
        $entityId = array_key_exists('entity_id', $data) ? $data['entity_id'] : ($before['entity_id'] ?? null);
        $title = $data['title'] ?? $before['title'];
        if ($before) {
            Db::update('entity_reviews', $data + ['updated_at' => $now], 'id = :id', ['id' => $id]);
            $verb = ['resolve' => 'resolved', 'reopen' => 'reopened', 'save' => 'updated'][$action];
            Audit::log('entity_review_' . ($action === 'save' ? 'update' : $action), $entityId ? 'entity' : 'entity_review', $entityId ?: $id,
                'Review item ' . $verb . ': ' . $title, $action === 'save' ? self::diff($before, $data) : array_filter(['resolution' => $data['resolution'] ?? null]));
        } else {
            $data += ['fingerprint' => sha1('manual|' . Util::token(12)), 'created_at' => $now, 'updated_at' => $now];
            $id = Db::insert('entity_reviews', $data);
            Audit::log('entity_review_create', $entityId ? 'entity' : 'entity_review', $entityId ?: $id, 'Review item added: ' . $title);
        }
        return (int) $id;
    }

    // ---------------------------------------------------------------- shared helpers

    /**
     * Insert or update a row that belongs to one entity. $check may adjust $data and throws on problems.
     * @param callable(array &$data, ?array $before, int $entityId): void $check
     */
    private static function saveChild(string $table, array $spec, array $in, string $what, callable $check, callable $describe): int
    {
        $id = Util::intOrNull($in['id'] ?? null);
        $before = $id ? Db::one("SELECT * FROM $table WHERE id = ?", [$id]) : null;
        if ($id && !$before) {
            throw AppError::notFound();
        }
        $entityId = $before ? (int) $before['entity_id'] : self::entityId($in['entity_id'] ?? null);
        $data = self::normalize($spec, $in);
        $check($data, $before, $entityId);
        $now = Time::nowDb();
        $entity = self::name($entityId);
        if ($before) {
            Db::update($table, $data + ['updated_at' => $now], 'id = :id', ['id' => $id]);
            $changes = self::diff($before, $data);
            if ($changes) {
                Audit::log("entity_{$what}_update", 'entity', $entityId, ucfirst($describe($data + $before)) . ' updated for ' . $entity, $changes);
            }
        } else {
            $id = Db::insert($table, $data + ['entity_id' => $entityId, 'created_at' => $now, 'updated_at' => $now]);
            Audit::log("entity_{$what}_create", 'entity', $entityId, ucfirst($describe($data)) . ' added for ' . $entity);
        }
        return (int) $id;
    }

    private static function deleteChild(string $table, int $id, string $what, callable $describe): void
    {
        $row = Db::one("SELECT * FROM $table WHERE id = ?", [$id]);
        if (!$row) {
            throw AppError::notFound();
        }
        Db::run("DELETE FROM $table WHERE id = ?", [$id]);
        Audit::log("entity_{$what}_delete", 'entity', (int) $row['entity_id'], ucfirst($describe($row)) . ' removed from ' . self::name((int) $row['entity_id']));
    }

    /** Validate fields that were sent, by rule. Fields that weren't sent are left out (kept as they are). */
    public static function normalize(array $spec, array $in): array
    {
        $out = [];
        foreach ($spec as $field => $rule) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            $v = $in[$field];
            $r = explode(':', $rule);
            switch ($r[0]) {
                case 'text':
                    $out[$field] = Util::nullable(Util::cleanText($v, (int) $r[1]));
                    break;
                case 'note':
                    $out[$field] = Util::nullable(Util::cleanText($v, (int) $r[1], true));
                    break;
                case 'date':
                    $out[$field] = self::date($v, $field);
                    break;
                case 'url':
                    $out[$field] = self::url($v, $field);
                    break;
                case 'bool':
                    $out[$field] = self::bool($v);
                    break;
                case 'money':
                    $out[$field] = self::money($v, $field);
                    break;
                case 'percent':
                    $out[$field] = self::percent($v, $field);
                    break;
                case 'int':
                    $s = trim((string) $v);
                    if ($s === '') {
                        $out[$field] = (int) $r[3];
                    } elseif (!preg_match('/^\d+$/', $s) || (int) $s < (int) $r[1] || (int) $s > (int) $r[2]) {
                        throw new AppError("Enter a whole number from {$r[1]} to {$r[2]}.", 400, $field);
                    } else {
                        $out[$field] = (int) $s;
                    }
                    break;
                case 'enum':
                    $allowed = constant(self::class . '::' . $r[1]);
                    $s = (string) $v;
                    if ($s === '') {
                        break; // keep the current (or default) value
                    }
                    if (!isset($allowed[$s])) {
                        throw new AppError('Please choose one of the options.', 400, $field);
                    }
                    $out[$field] = $s;
                    break;
            }
        }
        return $out;
    }

    public static function date(mixed $v, string $field): ?string
    {
        $s = trim((string) ($v ?? ''));
        if ($s === '') {
            return null;
        }
        if (!Time::isDate($s)) {
            throw new AppError('Use a date like 2027-04-01.', 400, $field);
        }
        return $s;
    }

    /** Only http(s) addresses, so a link can never run script. */
    public static function url(mixed $v, string $field): ?string
    {
        $s = trim((string) ($v ?? ''));
        if ($s === '') {
            return null;
        }
        if (strlen($s) > 500 || !preg_match('#^https?://[^\s<>"\'`]+$#i', $s)) {
            throw new AppError('Use a full web address starting with https://', 400, $field);
        }
        return $s;
    }

    public static function money(mixed $v, string $field): ?int
    {
        $s = is_int($v) || is_float($v) ? (string) $v : str_replace([',', '$', ' '], '', trim((string) ($v ?? '')));
        if ($s === '') {
            return null;
        }
        if (!is_numeric($s) || (float) $s < 0 || (float) $s > 10000000) {
            throw new AppError('Enter an amount like 60 or 1,250.00.', 400, $field);
        }
        return (int) round((float) $s * 100);
    }

    public static function percent(mixed $v, string $field): ?float
    {
        $s = is_int($v) || is_float($v) ? (string) $v : str_replace(['%', ' '], '', trim((string) ($v ?? '')));
        if ($s === '') {
            return null;
        }
        if (!is_numeric($s) || (float) $s <= 0 || (float) $s > 100) {
            throw new AppError('Enter a share from 0 to 100 (or leave it blank).', 400, $field);
        }
        return round((float) $s, 3);
    }

    /** "123456789" or "12-3456789" → "12-3456789". */
    public static function ein9(mixed $v, string $field): string
    {
        $s = trim((string) $v);
        $digits = preg_replace('/\D/', '', $s) ?? '';
        if (strlen($digits) !== 9 || preg_match('/[^\d\s.\-]/', $s)) {
            throw new AppError('An EIN has 9 digits, like 12-3456789.', 400, $field);
        }
        return substr($digits, 0, 2) . '-' . substr($digits, 2);
    }

    public static function bool(mixed $v): int
    {
        return filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }

    /** One spelling per line, without repeats (compared ignoring case and punctuation). */
    public static function aliases(string $v): ?string
    {
        $out = [];
        $seen = [];
        foreach (preg_split('/\n+/', $v) ?: [] as $line) {
            $line = Util::cleanText($line, 120);
            $k = Organization::key($line);
            if ($k !== '' && !isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $line;
            }
        }
        return $out ? mb_substr(implode("\n", $out), 0, 1000) : null;
    }

    public static function entityId(mixed $v, string $field = 'entity_id'): int
    {
        $id = Util::intOrNull($v);
        if (!$id || !Db::value("SELECT id FROM entities WHERE id = ? AND kind <> 'contractor'", [$id])) {
            throw new AppError('Please choose an entity.', 400, $field);
        }
        return $id;
    }

    private static function name(int $entityId): string
    {
        return (string) Db::value('SELECT name FROM entities WHERE id = ?', [$entityId]);
    }

    private static function ownerName(mixed $entityId, mixed $ownerId): string
    {
        return $entityId ? self::name((int) $entityId) : (string) Db::value('SELECT name FROM entity_owners WHERE id = ?', [(int) $ownerId]);
    }

    /** Audit diff without the bookkeeping columns. */
    private static function diff(array $before, array $after): array
    {
        unset($after['updated_at'], $after['created_at']);
        return Audit::diff($before, $after);
    }
}
