<?php
declare(strict_types=1);

namespace Dwell\Employees;

use Dwell\Core\Access;
use Dwell\Core\AppError;
use Dwell\Core\Audit;
use Dwell\Core\Db;
use Dwell\Core\Time;
use Dwell\Core\Util;
use Dwell\Org\Organization;

/**
 * People leaving. The last day on a person's record (employees.term_date) decides everything: they are
 * on the team through that day and a past employee from the day after. Nobody has to press a button on
 * the day, and no background job has to run: settle() is called on every request.
 *
 * Records are archived, never deleted. A last day nobody knows stays blank and is flagged
 * ("Last day to confirm"); it is never filled in with a guess.
 *
 * The type of separation, the notes and the documents are confidential: only people given access to
 * separation records see them (Access: separations.view and separations.edit).
 */
final class Separations
{
    public const TYPES = [
        'resigned'       => 'Resigned',
        'terminated'     => 'Terminated',
        'contract_ended' => 'Contract completed',
        'other'          => 'Other',
    ];

    /** Move everyone whose last day has passed to Past employees. Returns how many moved. */
    public static function settle(): int
    {
        $due = Db::all("SELECT id, first_name, last_name, preferred_name, term_date FROM employees
                        WHERE status <> 'terminated' AND term_date IS NOT NULL AND term_date < ?", [Time::today()]);
        $moved = 0;
        foreach ($due as $r) {
            // Two requests at once: only the one that changes the row records it.
            if (Db::run("UPDATE employees SET status = 'terminated', updated_at = ? WHERE id = ? AND status <> 'terminated'", [Time::nowDb(), $r['id']])->rowCount()) {
                Audit::log('person_left', 'employee', (int) $r['id'],
                    'Moved to Past employees: ' . Employees::displayName($r) . ' (last day ' . self::day($r['term_date']) . ')', null, true);
                $moved++;
            }
        }
        if ($due) {
            Employees::flush();
            Organization::flush();
        }
        return $moved;
    }

    /**
     * Someone is leaving, or has left. With a last day of today or later they stay on the team until it has
     * passed; with an earlier one, or none ("to confirm"), they move now.
     */
    public static function leave(int $employeeId, ?string $lastDay): void
    {
        $r = self::person($employeeId);
        $lastDay = Util::nullable($lastDay);
        if ($lastDay !== null && $lastDay >= Time::today()) {
            Employees::save(['id' => $employeeId, 'status' => $r['status'] === 'terminated' ? 'active' : $r['status'], 'term_date' => $lastDay]);
        } else {
            Employees::save(['id' => $employeeId, 'status' => 'terminated', 'term_date' => $lastDay]);
        }
    }

    /**
     * They are staying after all (an upcoming last day is removed), or a past employee is back. With a new
     * start date it is a rehire: the first start date is kept, and the earlier period stays as history.
     */
    public static function stay(int $employeeId, ?string $newStart = null): void
    {
        $r = self::person($employeeId);
        $in = ['id' => $employeeId, 'status' => $r['status'] === 'terminated' ? 'active' : $r['status'], 'term_date' => null];
        $newStart = Util::nullable($newStart);
        if ($newStart !== null) {
            if ($r['status'] !== 'terminated') {
                throw new AppError('A new start date is for someone who left and came back.', 400, 'hire_date');
            }
            $after = $r['term_date'] ?? $r['hire_date'];
            if ($after && $newStart <= $after) {
                throw new AppError('The new start date must be after ' . self::day($after) . '.', 400, 'hire_date');
            }
            $in['hire_date'] = $newStart;
            if ($r['hire_date'] && !$r['original_hire_date']) {
                $in['original_hire_date'] = $r['hire_date'];
            }
        }
        Employees::save($in);
    }

    /**
     * Called by Employees::save() when a past employee is current again. A rehire keeps the earlier period
     * as history. A correction (they never left) keeps one only if something had been recorded about it.
     */
    public static function onReturn(array $before, bool $rehire): void
    {
        $open = self::open((int) $before['id']);
        if (!$rehire && (!$open || ($open['type'] === null && $open['notes'] === null))) {
            if ($open) {
                Db::run('DELETE FROM employee_separations WHERE id = ?', [$open['id']]);
            }
            return;
        }
        $name = static fn (string $table, string $column) => Organization::get($table, $before[$column])['name'] ?? null;
        $supervisor = $before['supervisor_id'] ? Employees::row((int) $before['supervisor_id']) : null;
        $data = [
            'returned_on'     => Time::today(),
            'was_mistake'     => $rehire ? 0 : 1,
            'start_date'      => $before['hire_date'],
            'last_day'        => $before['term_date'],
            'job_title'       => $before['job_title'],
            'entity_name'     => $name('entities', 'entity_id'),
            'department_name' => $name('departments', 'department_id'),
            'property_name'   => $name('properties', 'property_id'),
            'supervisor_name' => $supervisor ? Employees::displayName($supervisor) : null,
            'updated_at'      => Time::nowDb(),
        ];
        if ($open) {
            Db::update('employee_separations', $data, 'id = :id', ['id' => $open['id']]);
        } else {
            Db::insert('employee_separations', $data + ['employee_id' => $before['id'], 'created_at' => Time::nowDb()]);
        }
    }

    /** Record the confidential part: why they left, and notes. */
    public static function save(array $user, int $employeeId, array $in): void
    {
        $r = self::person($employeeId);
        if (array_key_exists('last_day', $in)) {
            $day = Util::nullable($in['last_day']);
            if ($r['status'] !== 'terminated' && $day === null) {
                throw new AppError('Please enter their last day.', 400, 'last_day');
            }
            if ($day !== null && !Time::isDate($day)) {
                throw new AppError('Please enter a valid date.', 400, 'last_day');
            }
        } elseif ($r['status'] !== 'terminated' && !$r['term_date']) {
            throw new AppError('Please enter their last day first.', 400, 'last_day');
        }
        $data = [];
        if (array_key_exists('type', $in)) {
            $data['type'] = Util::nullable($in['type']);
            if ($data['type'] !== null && !isset(self::TYPES[$data['type']])) {
                throw new AppError('Please pick from the list.', 400, 'type');
            }
        }
        if (array_key_exists('notes', $in)) {
            $data['notes'] = Util::nullable(Util::cleanText($in['notes'], 6000, true));
        }
        $stamp = ['updated_at' => Time::nowDb(), 'updated_by' => $user['id']];
        Db::transaction(static function () use ($employeeId, $r, $in, $data, $stamp) {
            if (array_key_exists('last_day', $in)) {
                self::leave($employeeId, $in['last_day']);
            }
            $open = self::open($employeeId);
            $changed = array_values(array_filter(array_keys($data), static fn ($k) => ($open[$k] ?? null) !== $data[$k]));
            if (!$changed) {
                return;
            }
            if ($open) {
                Db::update('employee_separations', $data + $stamp, 'id = :id', ['id' => $open['id']]);
            } else {
                Db::insert('employee_separations', $data + $stamp + ['employee_id' => $employeeId, 'created_at' => Time::nowDb()]);
            }
            // The log can be read by administrators without this access, so it never holds the values.
            Audit::log('separation_update', 'employee', $employeeId, 'Separation record updated: ' . Employees::displayName($r),
                array_fill_keys(array_map(static fn ($k) => 'separation_' . $k, $changed), ['changed' => true]));
        });
    }

    /** The current separation (or the one coming up), or null. */
    private static function open(int $employeeId): ?array
    {
        return Db::one('SELECT * FROM employee_separations WHERE employee_id = ? AND returned_on IS NULL ORDER BY id DESC LIMIT 1', [$employeeId]);
    }

    /** What this user may see about someone's separation, for their profile. */
    public static function forProfile(array $user, array $r): array
    {
        $out = ['earlier_periods' => []];
        $private = Access::can($user, 'separations.view');
        foreach (Db::all('SELECT * FROM employee_separations WHERE employee_id = ? AND returned_on IS NOT NULL ORDER BY COALESCE(last_day, returned_on) DESC, id DESC', [$r['id']]) as $s) {
            if ($s['was_mistake'] && !$private) {
                continue; // they never left: only the confidential notes about it were kept
            }
            $period = array_intersect_key($s, array_flip(['start_date', 'last_day', 'job_title', 'entity_name', 'department_name', 'property_name', 'supervisor_name', 'returned_on']))
                + ['was_mistake' => (bool) $s['was_mistake']];
            $out['earlier_periods'][] = $period + ($private ? ['type' => $s['type'], 'type_label' => self::TYPES[$s['type']] ?? null, 'notes' => $s['notes']] : []);
        }
        if ($private) {
            $open = $r['status'] === 'terminated' || $r['term_date'] ? self::open((int) $r['id']) : null;
            $out['separation'] = ['type' => $open['type'] ?? null, 'type_label' => self::TYPES[$open['type'] ?? ''] ?? null, 'notes' => $open['notes'] ?? null];
            $out['documents'] = Documents::list((int) $r['id']);
        }
        return $out;
    }

    /** The Past employees page: everyone who left, and everyone with a last day coming up. */
    public static function overview(array $user): array
    {
        Access::require($user, 'people.all');
        $private = Access::can($user, 'separations.view');
        $types = $docs = [];
        if ($private) {
            foreach (Db::all('SELECT employee_id, type FROM employee_separations WHERE returned_on IS NULL ORDER BY id') as $s) {
                $types[(int) $s['employee_id']] = $s['type'];
            }
            foreach (Db::all('SELECT employee_id, COUNT(*) AS n FROM employee_documents GROUP BY employee_id') as $d) {
                $docs[(int) $d['employee_id']] = (int) $d['n'];
            }
        }
        // Someone who left can keep a sign-in account by accident; administrators are told.
        $accounts = Access::can($user, 'users.manage')
            ? array_map('intval', array_column(Db::all('SELECT employee_id FROM users WHERE is_active = 1 AND employee_id IS NOT NULL'), 'employee_id')) : [];
        $past = $leaving = [];
        foreach (Employees::rows() as $r) {
            if ($r['status'] !== 'terminated' && !$r['term_date']) {
                continue;
            }
            $v = Employees::view($r, $user);
            if ($private) {
                $v['separation'] = ['type' => $types[$r['id']] ?? null, 'type_label' => self::TYPES[$types[$r['id']] ?? ''] ?? null];
                $v['documents'] = $docs[$r['id']] ?? 0;
            }
            if ($r['status'] === 'terminated') {
                $v['has_account'] = in_array($r['id'], $accounts, true);
                $past[] = $v;
            } else {
                $leaving[] = $v;
            }
        }
        // Unknown last days first (they need someone's attention), then the most recent.
        usort($past, static fn ($a, $b) => [$a['term_date'] === null ? 0 : 1, $b['term_date'] ?? '', $a['last_name']] <=> [$b['term_date'] === null ? 0 : 1, $a['term_date'] ?? '', $b['last_name']]);
        usort($leaving, static fn ($a, $b) => [$a['term_date'], $a['last_name']] <=> [$b['term_date'], $b['last_name']]);
        return ['past' => $past, 'leaving' => $leaving];
    }

    private static function person(int $id): array
    {
        $r = Employees::row($id);
        if (!$r) {
            throw AppError::notFound();
        }
        return $r;
    }

    private static function day(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('F j, Y');
    }
}
