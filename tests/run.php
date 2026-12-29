<?php
// Dwell Central acceptance tests. Needs a separate, disposable test database:
//   DC_DB_NAME=dwell_test php tests/run.php
// Every run drops and recreates all tables in that database.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
if (!str_contains((string) getenv('DC_DB_NAME'), 'test')) {
    exit("Refusing to run: set DC_DB_NAME to a database whose name contains \"test\" (it is wiped).\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

use Dwell\Api\Router;
use Dwell\Celebrations\Celebrations;
use Dwell\Celebrations\Rules;
use Dwell\Core\Access;
use Dwell\Core\App;
use Dwell\Core\AppError;
use Dwell\Core\Auth;
use Dwell\Core\Db;
use Dwell\Core\Mailer;
use Dwell\Core\Migrations;
use Dwell\Core\Settings;
use Dwell\Core\Time;
use Dwell\Employees\Documents;
use Dwell\Employees\Employees;
use Dwell\Entities\Entities;
use Dwell\Entities\EntityImport;
use Dwell\Import\Importer;
use Dwell\Import\OrgSheets;
use Dwell\Import\SpreadsheetReader;
use Dwell\Notifications\Notifier;
use Dwell\Org\Organization;

App::setConfig('mail.transport', 'log');
$pass = 0;
$fail = 0;
$section = '';
function section(string $name): void { global $section; $section = $name; echo "\n$name\n"; }
function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ $label\n"; } else { $fail++; echo "  ✗ $label\n"; }
}
function eq($a, $b, string $label): void
{
    ok($a === $b, $label . ($a === $b ? '' : ' (got ' . var_export($a, true) . ', expected ' . var_export($b, true) . ')'));
}
function throws(callable $fn, string $label, ?int $status = null): void
{
    try {
        $fn();
        ok(false, $label . ' (no error)');
    } catch (AppError $e) {
        ok($status === null || $e->status === $status, $label . ($status !== null && $e->status !== $status ? " (status {$e->status})" : ''));
    }
}
function reset_db(): void
{
    $pdo = Db::pdo();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $pdo->exec("DROP TABLE `$t`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $sql = (string) file_get_contents(DC_ROOT . '/sql/schema.sql');
    foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', $sql)))) as $st) {
        $pdo->exec($st);
    }
    Migrations::run();
    Settings::flush();
    Organization::flush();
    Employees::flush();
}
function at(string $localDateTime): void
{
    Time::$frozenNow = (new DateTimeImmutable($localDateTime, new DateTimeZone('America/New_York')))->setTimezone(new DateTimeZone('UTC'));
}
function user(string $email, string $role, ?int $employeeId = null, array $extra = []): array
{
    $id = Db::insert('users', ['email' => $email, 'name' => ucfirst(strtok($email, '@')), 'role' => $role, 'employee_id' => $employeeId,
        'password_hash' => password_hash('correct horse battery', PASSWORD_DEFAULT), 'created_at' => Time::nowDb(), 'updated_at' => Time::nowDb()] + $extra);
    Access::flush();
    return Db::one('SELECT * FROM users WHERE id = ?', [$id]);
}
function person(array $in): int
{
    static $n = 0;
    $n++;
    $in += ['first_name' => 'Person' . $n, 'last_name' => 'Test', 'status' => 'active', 'hire_date' => '2020-01-15', 'classification' => 'full_time'];
    $id = Employees::save($in, 'test');
    Employees::flush();
    return $id;
}
function owner_of(int $id): ?int
{
    Employees::flush();
    return Employees::owner(Employees::row($id))['id'];
}
function count_n(string $where = '1=1', array $p = []): int
{
    return (int) Db::value("SELECT COUNT(*) FROM notifications WHERE $where", $p);
}

reset_db();
at('2026-10-13 10:00');
$admin = user('admin@test.dev', 'system_admin', null, ['alerts' => 1]);
Auth::actAs($admin);

// ===================================================================== date rules
section('Birthday, anniversary and service-year rules');
eq(Rules::occurrence(2, 29, 2027, 'feb28'), '2027-02-28', 'Feb 29 birthday is celebrated on Feb 28 in a non-leap year');
eq(Rules::occurrence(2, 29, 2027, 'mar1'), '2027-03-01', '…or on Mar 1 when the policy says so');
eq(Rules::occurrence(2, 29, 2028, 'feb28'), '2028-02-29', 'Feb 29 is used in leap years');
eq(Rules::serviceYears('2020-03-15', '2026-03-14'), 5, 'Service years: day before the anniversary');
eq(Rules::serviceYears('2020-03-15', '2026-03-15'), 6, 'Service years: on the anniversary');
eq(Rules::serviceYears('2026-11-01', '2026-10-13'), null, 'No service years before the start date');
eq(Rules::serviceYears('2024-02-29', '2025-02-27', 'feb28'), 0, 'Leap-day hire: not yet a year on Feb 27');
eq(Rules::serviceYears('2024-02-29', '2025-02-28', 'feb28'), 1, 'Leap-day hire: one year on Feb 28 of a non-leap year');
eq(Rules::anniversaryDates('2021-10-21', '2026-10-01', '2026-10-31'), [['date' => '2026-10-21', 'years' => 5]], 'Anniversary date and years');
eq(Rules::anniversaryDates('2026-10-05', '2026-10-01', '2026-10-31'), [], 'The hire date itself is not an anniversary');
eq(Rules::birthdayDates(1, 2, '2026-12-20', '2027-01-10'), ['2027-01-02'], 'Birthday ranges cross the new year');
ok(Rules::validMonthDay(2, 29) && !Rules::validMonthDay(2, 30) && !Rules::validMonthDay(13, 1), 'Month/day validation (Feb 29 allowed, Feb 30 not)');

// ===================================================================== organization & people
$brand = (int) Db::value("SELECT id FROM brands WHERE name = 'Dwell Communities'");
$entity = Organization::save('entities', ['name' => 'Dwell Communities, LLC', 'brand_id' => $brand]);
$contractors = Organization::save('entities', ['name' => 'Independent contractors (1099)', 'kind' => 'contractor']);
$maple = Organization::save('properties', ['name' => 'Maple Commons', 'aliases' => "MAPLE\nMaple Cmns"]);
$oak = Organization::save('properties', ['name' => 'Oak Hill']);
eq(Organization::match('properties', 'maple cmns'), $maple, 'Property spellings match through aliases');
eq(Organization::match('properties', '  MAPLE  '), $maple, 'Matching ignores case and spacing');

$ceo = person(['first_name' => 'Cara', 'last_name' => 'Chief', 'work_email' => 'cara@test.dev', 'entity_id' => $entity, 'property_id' => $oak]);
$rm = person(['first_name' => 'Rhea', 'last_name' => 'Regional', 'work_email' => 'rhea@test.dev', 'supervisor_id' => $ceo, 'entity_id' => $entity]);
$pm = person(['first_name' => 'Pat', 'last_name' => 'Manager', 'work_email' => 'pat@test.dev', 'supervisor_id' => $rm, 'property_id' => $maple, 'entity_id' => $entity]);
$tech = person(['first_name' => 'Tess', 'last_name' => 'Tech', 'supervisor_id' => $pm, 'property_id' => $maple, 'birth_month' => 10, 'birth_day' => 16, 'birthday_status' => 'ok', 'hire_date' => '2021-10-20', 'entity_id' => $entity]);
$other = person(['first_name' => 'Otto', 'last_name' => 'Other', 'supervisor_id' => $rm, 'property_id' => $oak, 'birth_month' => 10, 'birth_day' => 20, 'birthday_status' => 'ok', 'entity_id' => $entity]);
Db::update('properties', ['manager_id' => $pm], 'id = :id', ['id' => $maple]);
Organization::flush();

section('Celebrations: only real, confirmed dates for active people');
$ev = Celebrations::events('2026-10-01', '2026-10-31');
$has = static fn (array $events, int $id, string $type) => (bool) array_filter($events, static fn ($e) => $e['employee_id'] === $id && $e['type'] === $type);
ok($has($ev, $tech, 'birthday') && $has($ev, $tech, 'anniversary'), 'Active person with confirmed dates gets a birthday and an anniversary');
eq(array_values(array_filter($ev, static fn ($e) => $e['employee_id'] === $tech && $e['type'] === 'anniversary'))[0]['years'] ?? null, 5, 'Anniversary counts completed years (5)');
$noBday = person(['first_name' => 'Nora', 'last_name' => 'Nodate', 'supervisor_id' => $pm, 'hire_date' => null]);
$review = person(['first_name' => 'Rex', 'last_name' => 'Review', 'supervisor_id' => $pm, 'birth_month' => 10, 'birth_day' => 18, 'birthday_status' => 'needs_review']);
$ev = Celebrations::events('2026-01-01', '2026-12-31');
ok(!array_filter($ev, static fn ($e) => $e['employee_id'] === $noBday), 'Missing birthday and hire date never create an event');
ok(!$has($ev, $review, 'birthday'), 'A birthday marked “needs review” is not celebrated');
$gone = person(['first_name' => 'Gina', 'last_name' => 'Gone', 'status' => 'terminated', 'term_date' => '2026-06-01', 'birth_month' => 10, 'birth_day' => 14, 'birthday_status' => 'ok']);
$leave = person(['first_name' => 'Lee', 'last_name' => 'Leave', 'status' => 'leave', 'birth_month' => 10, 'birth_day' => 14, 'birthday_status' => 'ok']);
$ev = Celebrations::events('2026-10-01', '2026-10-31');
ok(!$has($ev, $gone, 'birthday') && !$has($ev, $leave, 'birthday'), 'Past employees and people on leave are excluded');
$vendor = person(['first_name' => 'Vic', 'last_name' => 'Vendor', 'entity_id' => $contractors, 'classification' => 'contractor', 'birth_month' => 10, 'birth_day' => 22, 'birthday_status' => 'ok', 'supervisor_id' => $pm]);
ok(!$has(Celebrations::events('2026-10-01', '2026-10-31'), $vendor, 'birthday'), 'Contractors are not celebrated by default');
Settings::set('celebrate_contractors', true);
ok($has(Celebrations::events('2026-10-01', '2026-10-31'), $vendor, 'birthday'), '…and are once the setting allows it');
Settings::set('celebrate_contractors', false);
$newbie = person(['first_name' => 'Nia', 'last_name' => 'New', 'hire_date' => '2026-10-20', 'birth_month' => 10, 'birth_day' => 15, 'birthday_status' => 'ok']);
ok(!$has(Celebrations::events('2026-10-01', '2026-10-31'), $newbie, 'birthday'), 'No birthday before someone’s start date');
$rehire = person(['first_name' => 'Rita', 'last_name' => 'Rehire', 'hire_date' => '2024-10-25', 'original_hire_date' => '2015-10-25', 'supervisor_id' => $pm]);
$ann = array_values(array_filter(Celebrations::events('2026-10-01', '2026-10-31'), static fn ($e) => $e['employee_id'] === $rehire));
eq($ann[0]['years'] ?? null, 2, 'Rehire: anniversary counts from the most recent hire date');
Settings::set('anniversary_from', 'original_hire_date');
$ann = array_values(array_filter(Celebrations::events('2026-10-01', '2026-10-31'), static fn ($e) => $e['employee_id'] === $rehire));
eq($ann[0]['years'] ?? null, 11, '…or from the original hire date when the policy says so');
Settings::set('anniversary_from', 'hire_date');

// ===================================================================== owners
section('Celebration owners and routing');
eq(owner_of($tech), $pm, 'Owner defaults to the direct supervisor');
eq(owner_of($pm), $rm, 'A property manager’s owner is their supervisor');
Employees::save(['id' => $tech, 'supervisor_id' => $rm]);
eq(owner_of($tech), $rm, 'Changing the supervisor changes the owner');
$specs = Notifier::eventSpecs('day_of', '2026-10-16', '2026-10-16', '2026-10-16');
ok((bool) array_filter($specs, static fn ($s) => $s['to']['email'] === 'rhea@test.dev' && $s['items'][0]['employee_id'] === $tech), 'Reassignment updates email routing');
Employees::save(['id' => $tech, 'supervisor_id' => $pm]);
Employees::save(['id' => $pm, 'work_email' => null]);
eq(owner_of($tech), $rm, 'Supervisor without email: the next manager up (property manager is the same person)');
Employees::save(['id' => $pm, 'work_email' => 'pat@test.dev']);
$sup2 = person(['first_name' => 'Sam', 'last_name' => 'Sup', 'status' => 'terminated', 'term_date' => '2026-09-01', 'supervisor_id' => $rm, 'work_email' => 'sam@test.dev']);
$orphan = person(['first_name' => 'Ola', 'last_name' => 'Orphan', 'supervisor_id' => $sup2, 'property_id' => $maple, 'birth_month' => 10, 'birth_day' => 17, 'birthday_status' => 'ok']);
eq(owner_of($orphan), $pm, 'Vacant supervisor: the property manager takes over');
Db::update('properties', ['manager_id' => null], 'id = :id', ['id' => $maple]);
Organization::flush();
eq(owner_of($orphan), $rm, 'No property manager: the next manager up the chain');
Settings::set('owner_escalate', false);
eq(owner_of($orphan), null, 'With escalation off and nobody else: no owner');
Settings::set('owner_escalate', true);
Db::update('properties', ['manager_id' => $pm], 'id = :id', ['id' => $maple]);
Organization::flush();
Employees::save(['id' => $other, 'celebration_owner_id' => $pm]);
eq(owner_of($other), $pm, 'An assigned owner overrides the supervisor');
Employees::save(['id' => $pm, 'status' => 'leave']);
eq(owner_of($other), $rm, 'An assigned owner who is unavailable falls back to the supervisor');
Employees::save(['id' => $pm, 'status' => 'active']);
$lonely = person(['first_name' => 'Lou', 'last_name' => 'Lonely', 'birth_month' => 10, 'birth_day' => 15, 'birthday_status' => 'ok']);
eq(owner_of($lonely), null, 'Nobody to celebrate them: no owner');

// ===================================================================== notifications
section('Notifications: test mode, idempotency, alerts, retries');
eq(Notifier::mode(), 'test', 'Celebration emails start in TEST mode');
at('2026-10-13 07:30');
ok(isset(Notifier::runDaily()['skipped']), 'Nothing happens before the send time (8:00 AM Eastern)');
at('2026-10-13 08:05');
$r = Notifier::runDaily();
ok(!isset($r['skipped']) && $r['mode'] === 'test', 'The daily check runs after the send time');
$first = count_n();
ok($first > 0, "It prepared messages ($first)");
eq(count_n("mode = 'live'"), 0, 'Test mode never creates live messages');
eq(count_n("mode = 'test' AND to_email IS NOT NULL"), 0, 'With no test inbox chosen, nothing is delivered (recorded only)');
eq(count_n("status = 'held'"), $first, 'Every test message is held');
ok(Db::value("SELECT COUNT(*) FROM notifications WHERE subject NOT LIKE '[TEST]%'") === 0, 'Test messages are labelled [TEST]');
ok(isset(Notifier::runDaily()['skipped']), 'A second run the same day does nothing');
Notifier::runDaily(true);
eq(count_n(), $first, 'A forced re-run creates no duplicates');
$missing = Db::one("SELECT * FROM notifications WHERE kind = 'owner_missing'");
ok($missing && $missing['intended_email'] === 'admin@test.dev', 'Celebrations without an owner alert the designated administrator');
ok(str_contains($missing['body_text'], 'Lou Lonely'), 'The alert names the person');
at('2026-10-14 08:05');
Notifier::runDaily();
eq((int) Db::value("SELECT COUNT(*) FROM notification_items ni JOIN notifications n ON n.id = ni.notification_id WHERE n.kind = 'owner_missing' AND ni.employee_id = ?", [$lonely]), 1, 'The same missing owner is not alerted again the next day');
$dayOf = Db::one("SELECT * FROM notifications WHERE kind = 'advance' AND intended_email = 'pat@test.dev' AND idem_key LIKE ?", ['%birthday:' . $tech . ':2026-10-16%']);
ok((bool) $dayOf, 'Advance reminder (3 days before) goes to the owner');
ok(!preg_match('/\b(19|20)\d\d\b/', (string) Db::value("SELECT GROUP_CONCAT(body_text) FROM notifications WHERE kind IN ('advance','day_of') AND idem_key LIKE '%birthday%'")), 'Birthday emails contain no year of birth');

Settings::set('test_user_id', (int) $admin['id']);
at('2026-10-16 08:05');
Notifier::runDaily();
$t = Db::one("SELECT * FROM notifications WHERE kind = 'day_of' AND idem_key LIKE ?", ['test:day_of:birthday:' . $tech . ':2026-10-16%']);
ok($t && $t['to_email'] === 'admin@test.dev' && $t['intended_email'] === 'pat@test.dev', 'With a test inbox: delivered to the administrator, addressed to the real owner');
ok($t && $t['status'] === 'sent' && str_contains($t['body_html'], 'NOT sent to'), 'The test copy says who it would have gone to');
eq($t['subject'] ?? '', '[TEST] Today Is Tess’s Birthday!', 'Day-of subject');

throws(static fn () => Notifier::setMode($admin, 'live', 'yes'), 'Going live needs the typed confirmation');
Notifier::setMode($admin, 'live', 'GO LIVE');
eq(Notifier::mode(), 'live', 'An administrator can switch to live');
ok((bool) Db::value("SELECT id FROM audit_log WHERE action = 'notify_mode'"), 'Switching modes is audited');
Notifier::runDaily(true);
$live = Db::one("SELECT * FROM notifications WHERE mode = 'live' AND kind = 'day_of' AND intended_email = 'pat@test.dev'");
ok($live && $live['to_email'] === 'pat@test.dev', 'Live messages go to the real owner');
$liveCount = count_n("mode = 'live'");
Notifier::runDaily(true);
eq(count_n("mode = 'live'"), $liveCount, 'Live runs are idempotent too');

// Failures and retries
App::setConfig('mail.transport', 'fail');
at('2026-10-17 08:05');
Notifier::runDaily();
$f = Db::one("SELECT * FROM notifications WHERE mode = 'live' AND status = 'pending' AND attempts > 0 ORDER BY id DESC");
ok($f && str_contains((string) $f['last_error'], 'Simulated'), 'A failed delivery stays queued with the error');
for ($i = 0; $i < 6; $i++) {
    at('2026-10-17 ' . sprintf('%02d', 9 + $i * 2) . ':05');
    Mailer::sendDue();
}
eq(Db::value('SELECT status FROM notifications WHERE id = ?', [$f['id']]), 'failed', 'After ' . Mailer::MAX_ATTEMPTS . ' attempts it is marked failed');
App::setConfig('mail.transport', 'log');
eq(Notifier::alertFailures() > 0, true, 'Administrators are alerted about persistent failures');
eq((int) Db::value("SELECT COUNT(*) FROM notifications WHERE kind = 'failure_alert'"), 1, 'One alert per batch');
eq(Notifier::alertFailures(), 0, 'The same failure is not alerted twice');
Mailer::retry((int) $f['id']);
eq(Db::value('SELECT status FROM notifications WHERE id = ?', [$f['id']]), 'sent', 'Retry delivers once the mail server works');

// Monthly summary
$nova = person(['first_name' => 'Nova', 'last_name' => 'November', 'supervisor_id' => $pm, 'property_id' => $maple, 'birth_month' => 11, 'birth_day' => 5, 'birthday_status' => 'ok']);
Notifier::setMode($admin, 'test');
Settings::set('test_user_id', 0);
Db::run('UPDATE users SET org_report = 1 WHERE id = ?', [$admin['id']]);
$exec = user('exec@test.dev', 'executive', null, ['org_report' => 1]);
$mgrNoReport = user('pat@test.dev', 'manager', $pm, ['org_report' => 1]);
at('2026-11-01 08:10');
Notifier::runDaily();
$monthly = Db::all("SELECT * FROM notifications WHERE kind = 'monthly' AND mode = 'test'");
ok(count($monthly) > 0, 'Monthly summaries are prepared on the 1st');
eq($monthly[0]['subject'], '[TEST] November Employee Celebrations - Dwell Communities', 'Monthly subject matches the brief');
$orgReports = array_column(Db::all("SELECT intended_email FROM notifications WHERE kind = 'org_report'"), 'intended_email');
sort($orgReports);
eq($orgReports, ['admin@test.dev', 'exec@test.dev'], 'Organization-wide report only goes to opted-in executives and administrators');
foreach ($monthly as $m) {
    $items = Db::all('SELECT employee_id FROM notification_items WHERE notification_id = ?', [$m['id']]);
    $ownerEmp = (int) $m['recipient_employee_id'];
    $allOwned = array_reduce($items, static fn ($c, $i) => $c && owner_of((int) $i['employee_id']) === $ownerEmp, true);
    if (!$allOwned) {
        ok(false, 'Monthly summary lists only the recipient’s own people');
        break;
    }
}
ok(isset($allOwned) && $allOwned, 'Each monthly summary lists only people the recipient is responsible for');
$patMonthly = Db::one("SELECT * FROM notifications WHERE kind = 'monthly' AND intended_email = 'pat@test.dev'");
ok($patMonthly && str_contains($patMonthly['body_text'], 'Nova November') && !str_contains($patMonthly['body_text'], '2026-11'), 'The supervisor’s summary lists their person, with no year of birth');

// ===================================================================== access control
section('Access: server-enforced, per role');
Settings::set('test_user_id', 0);
$mgr = Db::one('SELECT * FROM users WHERE email = ?', ['pat@test.dev']);
$vis = Access::visibleIds($mgr);
ok(in_array($tech, $vis, true) && in_array($orphan, $vis, true) && in_array($pm, $vis, true), 'A manager sees their team and their property');
ok(!in_array($ceo, $vis, true) && !in_array($rm, $vis, true), 'A manager does not see other teams or their own boss');
ok(in_array($other, $vis, true), 'A manager sees people they are the assigned celebration owner for');
ok(!in_array($gone, $vis, true), 'Managers never see past employees');
throws(static fn () => Router::dispatch('people.get', 'GET', ['id' => $ceo], $mgr), 'Changing the ID in the URL is refused (manager → CEO)', 404);
throws(static fn () => Router::dispatch('people.list', 'GET', [], null), 'Signed-out requests are refused', 401);
$execUser = Db::one('SELECT * FROM users WHERE email = ?', ['exec@test.dev']);
eq(count(Router::dispatch('people.list', 'GET', ['status' => 'all'], $execUser)['people']), count(Employees::rows()), 'Executives see the whole organization');
$execView = Router::dispatch('people.get', 'GET', ['id' => $tech], $execUser)['person'];
ok(!array_key_exists('notes', $execView) && !array_key_exists('birth_year', $execView), 'Executives don’t receive internal notes or birth years');
$emp = user('emp@test.dev', 'employee', $tech);
$empView = Router::dispatch('people.get', 'GET', ['id' => $pm], $emp)['person'];
ok(!array_key_exists('birthday', $empView) && !array_key_exists('hire_date', $empView), 'Employees see basic directory fields only');
throws(static fn () => Router::dispatch('dashboard', 'GET', [], $emp), 'Employees can’t open the celebrations dashboard', 403);
$adminOnly = 0;
$blocked = 0;
foreach (Router::routes() as $action => [$method, $perm]) {
    if ($perm === 'public') {
        continue;
    }
    try {
        Router::dispatch($action, $method, [], null);
    } catch (AppError $e) {
        $blocked += $e->status === 401 ? 1 : 0;
    }
    if (!in_array($perm, ['auth', 'people.view', 'people.dates', 'celebrations.view', 'celebrations.status'], true)) {
        $adminOnly++;
        try {
            Router::dispatch($action, $method, [], $mgr);
            ok(false, "Manager reached admin action $action");
        } catch (AppError $e) {
            if ($e->status !== 403) {
                ok(false, "Manager on $action got {$e->status}");
            }
        }
    }
}
eq($blocked, count(array_filter(Router::routes(), static fn ($r) => $r[1] !== 'public')), 'Every non-public API action refuses signed-out requests');
ok($adminOnly > 15, "Managers are refused all $adminOnly administrator actions");
$link = \Dwell\Core\Users::link((int) $mgr['id'], true);
$acct = (int) Db::value("SELECT id FROM notifications WHERE kind = 'account' ORDER BY id DESC LIMIT 1");
throws(static fn () => Router::dispatch('notifications.get', 'GET', ['id' => $acct], $execUser), 'Executives can’t open invitation or reset emails', 404);
ok(!array_filter(Router::dispatch('notifications.list', 'GET', [], $execUser)['notifications'], static fn ($n) => $n['kind'] === 'account'), 'Account emails are hidden from executives’ history');
$shown = Router::dispatch('notifications.get', 'GET', ['id' => $acct], $admin)['notification'];
ok(!str_contains($shown['body_html'], substr($link['url'], -48)) && str_contains($shown['body_html'], '[link hidden]'), 'Sign-in links are never shown again, even to administrators');
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'forged';
throws(static fn () => Auth::checkCsrf(), 'Changes without the CSRF token are refused', 403);
throws(static fn () => Auth::login('admin@test.dev', 'wrong password'), 'Wrong password is refused', 401);
throws(static fn () => Employees::save(['id' => $rm, 'supervisor_id' => $tech]), 'Reporting loops are refused');

// ===================================================================== audit & birth year
section('Audit log and personal data');
Employees::save(['id' => $tech, 'birth_month' => 10, 'birth_day' => 19, 'birthday_status' => 'ok', 'job_title' => 'Lead Tech']);
$log = json_decode((string) Db::value("SELECT details FROM audit_log WHERE action = 'person_update' AND subject_id = ? ORDER BY id DESC LIMIT 1", [$tech]), true);
ok(($log['birth_day'] ?? null) === ['changed' => true] && ($log['job_title']['to'] ?? null) === 'Lead Tech', 'Audit log records changes but not birthday values');
Employees::save(['id' => $tech, 'birth_year' => 1990]);
eq(Employees::row($tech)['birth_year'], null, 'Birth year is not stored unless the setting allows it');
Settings::set('store_birth_year', true);
Employees::save(['id' => $tech, 'birth_year' => 1990]);
Employees::flush();
eq(Employees::row($tech)['birth_year'], 1990, 'With the setting on, the year is kept');
Router::dispatch('settings.save', 'POST', ['settings' => ['store_birth_year' => false]], $admin);
Employees::flush();
eq(Employees::row($tech)['birth_year'], null, 'Turning the setting off erases stored years');

// ===================================================================== spreadsheet import
section('Spreadsheet import');
$zip = class_exists(ZipArchive::class);
if (!$zip) {
    echo "  (no zip extension in this PHP: the same import tests run from .csv files instead)\n";
}
function make_xlsx(array $rows): string
{
    if (!class_exists(ZipArchive::class)) {
        $path = tempnam(sys_get_temp_dir(), 'dcc') . '.csv';
        $fh = fopen($path, 'w');
        foreach ($rows as $row) {
            fputcsv($fh, array_values($row));
        }
        fclose($fh);
        return $path;
    }
    // A sheet map (name => rows) builds a workbook with several sheets; a plain list is one sheet.
    $sheets = array_is_list($rows) ? ['Staff' => $rows] : $rows;
    $strings = [];
    $xml = [];
    foreach ($sheets as $name => $sheetRows) {
        $sheet = '';
        foreach ($sheetRows as $ri => $row) {
            $sheet .= '<row r="' . ($ri + 1) . '">';
            foreach (array_values($row) as $ci => $v) {
                if ($v === null) {
                    continue;
                }
                $ref = chr(65 + $ci) . ($ri + 1);
                if (is_int($v) || is_float($v)) {
                    $sheet .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
                } else {
                    $strings[] = htmlspecialchars((string) $v, ENT_XML1);
                    $sheet .= '<c r="' . $ref . '" t="s"><v>' . (count($strings) - 1) . '</v></c>';
                }
            }
            $sheet .= '</row>';
        }
        $xml[$name] = $sheet;
    }
    $path = tempnam(sys_get_temp_dir(), 'dcx') . '.xlsx';
    $z = new ZipArchive();
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $sheetTags = $rels = '';
    $n = 0;
    foreach ($xml as $name => $sheet) {
        $n++;
        $sheetTags .= '<sheet name="' . htmlspecialchars((string) $name, ENT_XML1) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rels .= '<Relationship Id="rId' . $n . '" Type="worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $z->addFromString("xl/worksheets/sheet$n.xml", '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheet . '</sheetData></worksheet>');
    }
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheetTags . '</sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
    $z->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . implode('', array_map(static fn ($s) => "<si><t>$s</t></si>", $strings)) . '</sst>');
    $z->close();
    return $path;
}
function serial(string $date): int { return (int) ((new DateTimeImmutable($date))->diff(new DateTimeImmutable('1899-12-30'))->days); }
function upload(array $rows): int
{
    global $admin;
    $path = make_xlsx($rows);
    return Importer::upload($admin, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $path, 'name' => 'staff.' . pathinfo($path, PATHINFO_EXTENSION), 'size' => filesize($path)]);
}
function plan_rows(array $plan): array
{
    $out = [];
    foreach ($plan['rows'] as $r) {
        $out[$r['name']] = $out[$r['name']] ?? $r; // first row with that name
    }
    return $out;
}

eq(SpreadsheetReader::toDate(45000), '2023-03-15', 'Excel date serials are read correctly');
eq(SpreadsheetReader::toDate('10/13/2026'), '2026-10-13', 'US-style text dates are read');
eq(SpreadsheetReader::toDate('Oct 9'), '0000-10-09', 'Month/day-only text keeps no year');
$header = [['Name', 'Employment Data'], ['Employee Name', 'Employee Status', 'Term Date', 'Company Name', 'Division', 'Client Hire Date', 'Classification', 'Birth', 'Supervisor']];
$rows = array_merge($header, [
    ['WANDA WELLS', 'ACTIVE', null, 'DWELL COMMUNITIES, LLC', 'Maple', serial('2019-04-01'), 'Full Time', serial('1988-05-12'), 'Pat Manager'],
    ['Bea "Bee" Baker', 'ACTIVE', null, 'DWELL COMMUNITIES, LLC', 'Brand New Place', serial('2024-11-11'), 'Full Time', serial('2025-03-31'), null],
    ['Fred Former', 'Terminated', serial('2024-01-05'), 'DWELL COMMUNITIES, LLC', 'Maple', serial('2018-01-01'), 'Full Time', serial('1970-02-02'), null],
    ['Tess Tech', 'ACTIVE', null, 'DWELL COMMUNITIES, LLC', 'Maple', serial('2021-10-20'), 'Full Time', null, null],
    ['Wanda Wells', 'ACTIVE', null, 'DWELL COMMUNITIES, LLC', 'Maple', serial('2019-04-01'), 'Full Time', serial('1988-05-12'), null],
]);
$id = upload($rows);
$plan = Importer::preview($id);
$pr = plan_rows($plan);
eq($pr['Wanda Wells']['action'] ?? null, 'create', 'New person is created (ALL CAPS name tidied to “Wanda Wells”)');
eq($pr['Bee Baker']['action'] ?? null, 'create', 'Nickname in quotes becomes the preferred name');
ok(in_array('Birth date is on or after the hire date: birthday needs review and won’t be celebrated until fixed', $pr['Bee Baker']['issues'], true), 'Impossible birth date is flagged for review');
eq($pr['Fred Former']['action'] ?? null, 'skip', 'Past employees not already in Dwell Central are skipped');
eq($pr['Tess Tech']['action'] ?? null, 'unchanged', 'Blank cells never erase saved data (Tess keeps her birthday)');
ok((bool) array_filter($plan['rows'], static fn ($r) => $r['action'] === 'duplicate'), 'Duplicate rows in the file are detected');
ok(!$plan['ready'] && $plan['summary']['values_unresolved'] === 1, 'An unknown property must be matched or created before applying');
$dec = $plan['decisions'];
$dec['values']['property'][Organization::key('Brand New Place')] = ['action' => 'new', 'name' => 'Brand New Place', 'kind' => 'property'];
$plan = Importer::preview($id, $dec);
ok($plan['ready'], 'After the choice the import is ready');
Employees::save(['id' => $tech, 'job_title' => 'Edited meanwhile']);
throws(static fn () => Importer::apply($admin, $id, $dec, 'stale-hash'), 'A plan that changed since review can’t be applied', 409);
$plan = Importer::preview($id, $dec);
$sum = Importer::apply($admin, $id, $dec, $plan['hash']);
eq($sum['applied']['created'], 2, 'Apply adds the two new people');
Employees::flush();
$wanda = (int) Db::value("SELECT id FROM employees WHERE first_name = 'Wanda'");
eq(Employees::row($wanda)['supervisor_id'], $pm, 'Supervisor names in the file are linked to records');
eq(Employees::row($wanda)['birth_year'], null, 'The import checks the birth year but does not keep it');
eq(Db::value('SELECT rows_json FROM imports WHERE id = ?', [$id]), null, 'The uploaded rows are erased once applied');
eq(Organization::match('properties', 'Brand New Place') !== null, true, 'The new property was created');

// Verified records are protected
Employees::setVerified($wanda, true);
$rows2 = array_merge($header, [['Wanda Wells', 'ACTIVE', null, 'DWELL COMMUNITIES, LLC', 'Oak Hill', serial('2019-04-01'), 'Part Time', serial('1988-05-12'), 'Pat Manager']]);
$id2 = upload($rows2);
$plan2 = Importer::preview($id2, ['values' => ['property' => [Organization::key('Oak Hill') => ['action' => 'map', 'id' => $oak]]]]);
$w = plan_rows($plan2)['Wanda Wells'];
eq($w['action'], 'protected', 'Changes to a verified record are held back');
Importer::apply($admin, $id2, $plan2['decisions'], $plan2['hash']);
Employees::flush();
eq(Employees::row($wanda)['classification'], 'full_time', 'Applying without approval leaves the verified record unchanged');
$id3 = upload($rows2);
$dec3 = ['rows' => [(string) $w['row'] => ['overwrite' => true]]];
$plan3 = Importer::preview($id3, $dec3);
eq(plan_rows($plan3)['Wanda Wells']['action'], 'update', 'Ticking “Approve changes” turns it into an update');
Importer::apply($admin, $id3, $dec3, $plan3['hash']);
Employees::flush();
eq(Employees::row($wanda)['classification'], 'part_time', 'Approved changes are applied');
eq(Employees::row($wanda)['property_id'], $oak, 'Remembered spelling (“Oak Hill”) matched automatically the second time');

// Ambiguous names need a decision
person(['first_name' => 'Wanda', 'last_name' => 'Wells', 'hire_date' => '2010-01-01']);
$id4 = upload(array_merge($header, [['Wanda Wells', 'ACTIVE', null, 'DWELL COMMUNITIES, LLC', 'Maple', serial('2019-04-01'), 'Part Time', null, null]]));
$plan4 = Importer::preview($id4);
eq(plan_rows($plan4)['Wanda Wells']['action'], 'ambiguous', 'Two saved people with the same name: the import asks which one');
ok(!$plan4['ready'], 'It can’t be applied until someone chooses');
Importer::discard($id4);
eq(Db::value('SELECT rows_json FROM imports WHERE id = ?', [$id4]), null, 'Discarding erases the uploaded rows');

// ===================================================================== setup workbook (template)
section('Setup workbook: organization sheets + people in one upload');
if (!$zip) {
    echo "  (skipped: multi-sheet workbooks need the zip extension)\n";
} else {
    $tplPath = DC_ROOT . '/public/assets/templates/Dwell-Central-template.xlsx';
    $tmp = tempnam(sys_get_temp_dir(), 'tpl');
    copy($tplPath, $tmp);
    $blank = Importer::preview(Importer::upload($admin, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'name' => 'Dwell-Central-template.xlsx', 'size' => filesize($tmp)]));
    ok($blank['org']['present'] && $blank['sheet'] === 'People', 'The downloadable template is recognized (People sheet + organization sheets)');
    eq($blank['summary']['rows'], 0, 'The blank template contains no people');
    eq($blank['ignored'], ['To check (not imported)', 'Lookup name (automatic)'], 'Every other column on its People sheet is understood');
    $simple = static fn ($h) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $h)));
    $unknown = [];
    $tplSheets = SpreadsheetReader::read($tplPath, 'template.xlsx')['sheets'];
    foreach (OrgSheets::SHEETS as [$sheetName, , $known]) {
        foreach ($tplSheets[$sheetName][0] as $h) {
            if ($h !== null && !str_contains((string) $h, '(not imported)') && !isset($known[$simple($h)])) {
                $unknown[] = "$sheetName: $h";
            }
        }
    }
    eq($unknown, [], 'So is every column on its organization sheets');
    $peopleHead = ['Employee ID', 'First name', 'Last name', 'Goes by', 'Work email', 'Job title', 'Department', 'Legal entity', 'Property / office',
        'Supervisor', 'Dotted-line manager', 'Status', 'Classification', 'Hire date', 'Original hire date', 'Term date', 'Birth month', 'Birth day', 'To check (not imported)'];
    $book = [
        'Start here' => [['Dwell Central setup workbook']],
        'Companies' => [['Company', 'Color'], ['Dwell Communities', '#1F3D4F'], ['Acme Living', null]], // old default color: ignored
        'Legal entities' => [['Legal entity', 'Full legal name', 'Type', 'Company', 'Also known as'],
            ['Dwell Communities, LLC', 'Dwell Communities Limited Liability Company', 'Employer', 'Dwell Communities', null],
            ['Acme Living LLC', null, 'Employer', 'Acme Living', 'ACME LIVING; Acme']],
        'Properties' => [['Property / office', 'Short name', 'Type', 'Company', 'Address', 'Property manager', 'Also known as'],
            ['Maple Commons', null, 'Property', 'Dwell Communities', '12 Maple Ave', 'Pat Manager', null],
            ['Cedar Court', 'Cedar', 'Property', 'Acme Living', null, 'mia@test.dev', 'CEDAR']],
        'Departments' => [['Department', 'Also known as'], ['Leasing', 'Leasing Office']],
        'People' => [$peopleHead,
            ['E-100', 'Mia', 'Mason', null, 'mia@test.dev', 'Property Manager', 'Leasing', 'Acme Living LLC', 'Cedar Court', 'Rhea Regional', null, 'Active', 'Full time', serial('2022-02-01'), null, null, 'March', 3, 'note'],
            ['E-101', 'Cody', 'Cedar', null, null, 'Leasing Agent', 'Leasing Office', 'ACME', 'CEDAR', 'Mia Mason', 'Rhea Regional', 'Active', 'Contractor / vendor', serial('2024-06-10'), null, null, 'Feb', 29, null]],
    ];
    $tid = upload($book);
    $tp = Importer::preview($tid);
    eq($tp['org']['counts'], ['create' => 4, 'update' => 2, 'unchanged' => 1, 'error' => 0], 'Organization sheets: 4 new, 2 updated (entity legal name; property address + manager), 1 unchanged');
    ok($tp['ready'], 'People link to the sheets automatically: no choices needed');
    $tr = plan_rows($tp);
    eq($tr['Cody Cedar']['fields']['property_id'] ?? null, 'Cedar Court', '“Also known as” spellings resolve to the right property');
    eq($tr['Cody Cedar']['fields']['supervisor_id'] ?? null, 'Mia Mason', 'Supervisor chosen from a person created in the same upload');
    Importer::apply($admin, $tid, $tp['decisions'], $tp['hash']);
    Employees::flush();
    Organization::flush();
    $cedar = Organization::match('properties', 'Cedar Court');
    $acme = Organization::match('brands', 'Acme Living');
    $mia = (int) Db::value("SELECT id FROM employees WHERE work_email = 'mia@test.dev'");
    $cody = (int) Db::value("SELECT id FROM employees WHERE hr_id = 'E-101'");
    ok($cedar && Organization::get('properties', $cedar)['brand_id'] === $acme, 'New property is linked to its new company');
    eq(Organization::get('properties', $cedar)['manager_id'], $mia, 'Property manager linked by work email');
    eq(Organization::get('properties', $maple)['manager_id'], $pm, 'Property manager linked by name');
    eq(Organization::get('properties', $maple)['address'], '12 Maple Ave', 'Existing property updated (address)');
    eq(Organization::get('entities', $entity)['legal_name'], 'Dwell Communities Limited Liability Company', 'Existing entity updated (full legal name)');
    $codyRow = Employees::row($cody);
    ok($codyRow['supervisor_id'] === $mia && $codyRow['dotted_line_id'] === $rm, 'Supervisor and dotted-line manager linked');
    ok($codyRow['entity_id'] === Organization::match('entities', 'Acme Living LLC') && $codyRow['department_id'] === Organization::match('departments', 'Leasing'), 'Legal entity and department linked');
    ok($codyRow['birth_month'] === 2 && $codyRow['birth_day'] === 29 && $codyRow['birthday_status'] === 'ok' && $codyRow['birth_year'] === null, 'Birthday from month + day columns (Feb 29), no year');
    eq($codyRow['classification'], 'contractor', '“Contractor / vendor” classification');
    eq(owner_of($cody), $mia, 'The new supervisor becomes the celebration owner');
    $again = Importer::preview(upload($book));
    ok($again['org']['counts']['create'] === 0 && $again['org']['counts']['update'] === 0 && $again['summary']['create'] === 0 && $again['summary']['update'] === 0, 'Uploading the same workbook again changes nothing');
}

// ===================================================================== business entities
section('Business entities: access, EINs, ownership, deadlines, workbook import');
at('2026-12-11 10:00');
$entNone = user('exec-none@test.dev', 'executive');
$entView = user('exec-view@test.dev', 'executive', null, ['entity_access' => 'view']);
$entEdit = user('exec-edit@test.dev', 'executive', null, ['entity_access' => 'edit']);
throws(static fn () => Router::dispatch('entities.overview', 'GET', [], $entNone), 'Executives without entity access are refused', 403);
throws(static fn () => Router::dispatch('entities.overview', 'GET', [], $admin), 'System administrators need entity access too', 403);
throws(static fn () => Router::dispatch('entities.overview', 'GET', [], ['entity_access' => 'edit'] + $mgr), 'Only executives and administrators can hold entity access', 403);
ok(is_array(Router::dispatch('entities.overview', 'GET', [], $entView)['entities']), 'Executives with view access can open Entities');
throws(static fn () => Router::dispatch('entities.save', 'POST', ['name' => 'Nope LLC'], $entView), 'View access can’t change anything', 403);
$hold = (int) Router::dispatch('entities.save', 'POST', ['name' => 'Test Holdings LLC', 'entity_type' => 'LLC', 'status' => 'active', 'formation_state' => 'Georgia', 'ein' => '12-3456789'], $entEdit)['id'];
Entities::save(['id' => $hold, 'ein' => '98-7654321']);
$row = array_values(array_filter(Router::dispatch('entities.overview', 'GET', [], $entView)['entities'], static fn ($e) => $e['id'] === $hold))[0] ?? [];
ok(($row['ein_masked'] ?? null) === '••-•••4321' && !array_key_exists('ein', $row), 'EINs are masked in the overview');
eq(Router::dispatch('entities.ein', 'POST', ['id' => $hold], $entView)['ein'], '98-7654321', 'The full EIN is shown on request');
eq((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE action = 'entity_ein_view' AND subject_id = ?", [$hold]), 1, 'Each look at an EIN is logged');
eq((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE details LIKE '%3456789%' OR details LIKE '%7654321%'"), 0, 'EINs never reach the audit log');
$sub = (int) Entities::save(['name' => 'Test Sub LLC', 'status' => 'active']);
Entities::saveRelationship(['child_id' => $sub, 'parent_entity_id' => $hold, 'percent' => '100', 'status' => 'confirmed']);
throws(static fn () => Entities::saveRelationship(['child_id' => $hold, 'parent_entity_id' => $sub]), 'Ownership loops are refused');
throws(static fn () => Entities::saveRelationship(['child_id' => $hold, 'parent_entity_id' => $hold]), 'An entity can’t own itself');
$obl = (int) Entities::saveObligation(['entity_id' => $hold, 'title' => 'Georgia annual registration', 'kind' => 'annual_registration', 'frequency' => 'annual',
    'next_due_date' => '2027-04-01', 'window_opens' => '2027-01-01', 'amount' => '60']);
$done = Entities::markDone(['id' => $obl, 'done_on' => '2026-12-10']);
ok($done['next_due_date'] === '2028-04-01' && $done['window_opens'] === '2028-01-01' && $done['last_done_on'] === '2026-12-10', 'Marking an annual filing done moves it to next year');
eq($done['remind_on'], '2028-03-02', 'The reminder date is 30 days before the due date');
throws(static fn () => Entities::markDone(['id' => $obl, 'done_on' => '2026-12-20']), 'A filing can’t be marked done in the future');
$rev = (int) Router::dispatch('entities.review.save', 'POST', ['entity_id' => $hold, 'topic' => 'conflict', 'severity' => 'high', 'title' => 'Two file numbers'], $entEdit)['id'];
Router::dispatch('entities.review.save', 'POST', ['id' => $rev, 'op' => 'resolve', 'resolution' => 'The registry number is right.'], $entEdit);
$revRow = Db::one('SELECT status, resolution, resolved_by FROM entity_reviews WHERE id = ?', [$rev]);
ok($revRow['status'] === 'resolved' && $revRow['resolution'] === 'The registry number is right.' && (int) $revRow['resolved_by'] === (int) $entEdit['id'], 'Review items can be resolved, with the decision and who made it');
Router::dispatch('entities.review.save', 'POST', ['id' => $rev, 'op' => 'reopen'], $entEdit);
eq(Db::value('SELECT status FROM entity_reviews WHERE id = ?', [$rev]), 'open', 'Resolved items can be reopened');
throws(static fn () => Organization::delete('entities', $hold), 'Entities with business records can’t be deleted from the Organization page');
ok(!in_array($hold, array_column(Router::dispatch('org.lists', 'GET', [], $mgr)['entities'], 'id'), true)
    && in_array($hold, array_column(Router::dispatch('org.lists', 'GET', [], $entView)['entities'], 'id'), true), 'Entities kept only as business records are hidden from people without entity access');
throws(static fn () => Router::dispatch('org.save', 'POST', ['table' => 'entities', 'record' => ['id' => $hold, 'name' => 'Renamed LLC']], $admin), 'The Organization page can’t reach them without entity access', 404);
\Dwell\Core\Users::save($admin, ['id' => $entNone['id'], 'email' => 'exec-none@test.dev', 'name' => 'Exec-none', 'role' => 'executive', 'entity_access' => 'view']);
eq(Db::value('SELECT entity_access FROM users WHERE id = ?', [$entNone['id']]), 'view', 'Administrators can grant entity access to an executive');
\Dwell\Core\Users::save($admin, ['id' => $entNone['id'], 'email' => 'exec-none@test.dev', 'name' => 'Exec-none', 'role' => 'employee', 'entity_access' => 'edit']);
eq(Db::value('SELECT entity_access FROM users WHERE id = ?', [$entNone['id']]), 'none', 'Other roles can’t hold entity access (it is removed with the role)');
if ($zip) {
    $wb = static fn () => make_xlsx([
        'Entities' => [['Entity', 'Legal name', 'Entity type', 'Status', 'Formed in', 'Formation date', 'File number'],
            ['Test Holdings LLC', 'Test Holdings, LLC', 'LLC', 'Active', 'Georgia', serial('2016-03-01'), '16000001'],
            ['Riverside Ventures LLC', null, 'LLC', 'Active', 'Delaware', null, '5550001']],
        'Registrations' => [['Entity', 'Type', 'Jurisdiction', 'File number', 'Status', 'Standing'],
            ['Riverside Ventures LLC', 'Home state', 'Delaware', '5550001', 'Active', 'Not verified'],
            ['Riverside Ventures LLC', 'Registered in another state', 'Georgia', '16000002', 'Active/Compliance', 'Good standing']],
        'Deadlines' => [['Entity', 'Obligation', 'Type', 'Jurisdiction', 'Frequency', 'Next due date', 'Amount', 'File / pay link'],
            ['Riverside Ventures LLC', 'Delaware annual tax', 'Annual tax', 'Delaware', 'Annual', serial('2027-06-01'), 400, 'https://corp.delaware.gov/paytaxes/']],
        'Ownership' => [['Owner', 'Owner type', 'Owns', 'Percent', 'Status'],
            ['Test Holdings LLC', 'Entity', 'Riverside Ventures LLC', 67, 'Pending'],
            ['Jordan Example', 'Person', 'Riverside Ventures LLC', 33, 'Pending']],
        'Review' => [['Entity', 'Topic', 'Severity', 'Issue'], ['Riverside Ventures LLC', 'Conflict', 'High', 'The file number differs between the sheet and the registry']],
    ]);
    $file = static fn (string $p): array => ['error' => UPLOAD_ERR_OK, 'tmp_name' => $p, 'name' => 'entities.xlsx', 'size' => filesize($p)];
    $pv = EntityImport::preview($file($wb()));
    $byKey = array_column($pv['sheets'], null, 'key');
    ok($pv['ready'] && !$pv['errors'], 'The entity workbook is read and ready to apply');
    eq([$byKey['entities']['create'] ?? null, $byKey['entities']['update'] ?? null], [1, 1], 'One new entity and one updated');
    throws(static fn () => EntityImport::apply($file($wb()), 'stale'), 'Applying without a matching preview is refused', 409);
    EntityImport::apply($file($wb()), $pv['hash']);
    $river = (int) Organization::match('entities', 'Riverside Ventures LLC');
    eq((int) Db::value('SELECT COUNT(*) FROM entity_registrations WHERE entity_id = ?', [$river]), 2, 'Registrations imported');
    $due = Db::one('SELECT next_due_date, amount_cents FROM entity_obligations WHERE entity_id = ?', [$river]);
    ok($due && $due['next_due_date'] === '2027-06-01' && (int) $due['amount_cents'] === 40000, 'Deadline imported with its due date and amount');
    ok((int) Db::value('SELECT COUNT(*) FROM entity_relationships WHERE child_id = ?', [$river]) === 2
        && (int) Db::value("SELECT COUNT(*) FROM entity_owners WHERE name = 'Jordan Example'") === 1, 'Ownership imported, with the new person as an owner');
    $again = EntityImport::preview($file($wb()));
    ok(!$again['ready'] && !$again['errors'] && array_sum(array_column($again['sheets'], 'create')) + array_sum(array_column($again['sheets'], 'update')) === 0,
        'Importing the same workbook again changes nothing');
} else {
    echo "  (skipped: the entity workbook import needs the zip extension)\n";
}

// ===================================================================== how to renew
section('Business entities: how to renew each filing');
throws(static fn () => Router::dispatch('entities.guide.save', 'POST', ['title' => 'Nope'], $entView), 'View access can’t add a renewal guide', 403);
$guide = (int) Router::dispatch('entities.guide.save', 'POST', ['title' => 'Georgia annual registration', 'jurisdiction' => 'Georgia', 'portal_name' => 'eCorp',
    'portal_url' => 'https://ecorp.sos.ga.gov/oneClickAR', 'sign_in' => "Not needed for One Click.\nPassword: in 1Password, item “State filings”", 'steps' => "Search the control number\nPay"], $entEdit)['id'];
$shown = static fn (string $list, int $id): array => array_column(Router::dispatch('entities.overview', 'GET', [], $entView)[$list], null, 'id')[$id] ?? [];
eq($shown('guides', $guide)['steps'] ?? null, "Search the control number\nPay", 'People with view access see the steps');
throws(static fn () => Entities::saveGuide(['title' => 'georgia  Annual registration']), 'Two guides can’t share a name');
throws(static fn () => Entities::saveGuide(['title' => 'Bad link', 'portal_url' => 'javascript:alert(1)']), 'A guide’s link must be a web address');
foreach (['Password: Hunter22', "user ops\npw = Hunter22", "Password:\nHunter22", 'Security answer: Fluffy'] as $secret) {
    throws(static fn () => Entities::saveGuide(['id' => $guide, 'sign_in' => $secret]), 'Refused in a guide: “' . str_replace(["\n", 'Hunter22', 'Fluffy'], [' / ', '…', '…'], $secret) . '”');
}
ok(!Entities::looksLikePassword('Password: see 1Password') && !Entities::looksLikePassword('Reset the password if it fails; then call.'), 'Naming 1Password, or just mentioning a password, is fine');
Entities::saveObligation(['id' => $obl, 'guide_id' => $guide]);
eq($shown('obligations', $obl)['guide_id'] ?? null, $guide, 'A filing points to its guide');
Entities::saveObligation(['id' => $obl, 'notes' => 'Filed together with the others']);
eq($shown('obligations', $obl)['guide_id'] ?? null, $guide, 'Other changes to the filing keep it');
throws(static fn () => Entities::saveObligation(['id' => $obl, 'guide_id' => 99999]), 'A filing can’t point to a guide that doesn’t exist');
$lic = (int) Entities::saveRegistration(['entity_id' => $hold, 'kind' => 'license', 'jurisdiction' => 'City of Marietta', 'file_number' => '10001', 'account_number' => '9900001']);
eq($shown('registrations', $lic)['account_number'] ?? null, '9900001', 'A license keeps its account number beside its license number');
if ($zip) {
    // A short workbook (only a few columns) must read cleanly: a PHP warning here fails the test.
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
        throw new \ErrorException($msg, 0, $no, $file, $line);
    });
    $short = static fn (string $steps = "Search the control number\nCheck the details\nPay") => make_xlsx([
        'Guides' => [['Guide', 'Jurisdiction', 'In short', 'Where to start', 'Start link', 'Sign in', 'Have ready', 'Steps', 'Watch out for', 'Questions', 'Source', 'Checked on'],
            ['Georgia annual registration', 'Georgia', 'One form for every entity', null, null, 'Password: Hunter22', null, $steps, null, '404-555-0100', "https://example.gov/a\nhttps://example.gov/b", serial('2026-12-10')],
            ['Delaware annual tax', 'Delaware', 'Pay online', 'State of Delaware', 'https://corp.delaware.gov/paytaxes/', null, 'File number', 'Pay', null, null, null, null]],
        'Registrations' => [['Entity', 'Type', 'Jurisdiction', 'File number', 'Account number'], ['Test Holdings LLC', 'Local license', 'City of Marietta', '10001', '9900002']],
        'Deadlines' => [['Entity', 'Obligation', 'Guide', 'File / pay link'],
            ['Riverside Ventures LLC', 'Delaware annual tax', 'Delaware Annual Tax', 'https://corp.delaware.gov/paytaxes/'],
            ['Test Holdings LLC', 'Georgia annual registration', 'No such guide', null]],
        'Review' => [['Issue'], ['Which city mails the renewal forms?']],
    ]);
    $pv = EntityImport::preview($file($short()));
    $byKey = array_column($pv['sheets'], null, 'key');
    eq([$byKey['guides']['create'], $byKey['guides']['update'], $byKey['registrations']['update'], $byKey['deadlines']['update']], [1, 1, 1, 1], 'Guides, account numbers and links are read from a short workbook');
    $notes = implode("\n", $pv['warnings']);
    ok(str_contains($notes, 'looks like it has a password') && !str_contains((string) json_encode($pv), 'Hunter22'), 'A password in the workbook is left out, and never shown in the preview');
    ok(str_contains($notes, 'no guide named “No such guide”'), 'A guide name that doesn’t exist is pointed out');
    EntityImport::apply($file($short()), $pv['hash']);
    $row = Db::one("SELECT o.*, g.title AS guide FROM entity_obligations o JOIN entity_guides g ON g.id = o.guide_id WHERE o.entity_id = ? AND o.title = 'Delaware annual tax'", [$river]);
    ok($row && $row['guide'] === 'Delaware annual tax' && $row['next_due_date'] === '2027-06-01' && (int) $row['amount_cents'] === 40000, 'A new guide is linked, and the filing keeps its date and amount');
    $g = Db::one('SELECT * FROM entity_guides WHERE id = ?', [$guide]);
    ok($g['steps'] === "Search the control number\nCheck the details\nPay" && $g['portal_name'] === 'eCorp' && str_contains($g['sign_in'], '1Password') && $g['source'] === "https://example.gov/a\nhttps://example.gov/b",
        'An existing guide is updated; blank cells erase nothing');
    eq((int) Db::value('SELECT guide_id FROM entity_obligations WHERE id = ?', [$obl]), $guide, 'An unknown guide name leaves the filing’s guide alone');
    eq(Db::value('SELECT account_number FROM entity_registrations WHERE id = ?', [$lic]), '9900002', 'The account number is filled in on the right license');
    $again = EntityImport::preview($file($short()));
    ok(!$again['ready'] && array_sum(array_column($again['sheets'], 'create')) + array_sum(array_column($again['sheets'], 'update')) === 0, 'Importing the guides again changes nothing');
    restore_error_handler();
}
eq((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE details LIKE '%Hunter22%' OR summary LIKE '%Hunter22%'"), 0, 'No password reached the audit log');
Router::dispatch('entities.guide.delete', 'POST', ['id' => $guide], $entEdit);
ok(($o = $shown('obligations', $obl)) && $o['guide_id'] === null && $o['next_due_date'] === '2028-04-01', 'Deleting a guide keeps the filings that used it');

// ===================================================================== past employees
section('Past employees: last days, history, separation records');
at('2026-12-29 10:00');
$execNo = user('exec-plain@test.dev', 'executive');
$execSee = user('exec-sep-view@test.dev', 'executive', null, ['separation_access' => 'view']);
$execDo = user('exec-sep-edit@test.dev', 'executive', null, ['separation_access' => 'edit']);
$gina = person(['first_name' => 'Gina', 'last_name' => 'Going', 'supervisor_id' => $pm, 'property_id' => $maple, 'entity_id' => $entity, 'job_title' => 'Leasing Agent',
    'hire_date' => '2022-01-03', 'birth_month' => 1, 'birth_day' => 2, 'birthday_status' => 'ok']);
$r = Router::dispatch('people.leave', 'POST', ['id' => $gina, 'last_day' => '2026-12-31'], $admin)['person'];
ok($r['status'] === 'active' && $r['term_date'] === '2026-12-31', 'An upcoming last day keeps someone on the team');
ok(!array_filter(Celebrations::events('2026-12-29', '2027-02-01', [$gina])), 'Nothing after their last day is celebrated');
at('2026-12-31 23:00');
Router::dispatch('people.list', 'GET', [], $admin);
eq(Employees::row($gina)['status'], 'active', 'They’re on the team through their last day');
at('2027-01-01 00:05');
Router::dispatch('people.list', 'GET', [], $emp);
eq(Employees::row($gina)['status'], 'terminated', 'The day after, the first request by anyone moves them to Past employees');
$log = Db::one("SELECT actor, summary FROM audit_log WHERE action = 'person_left' AND subject_id = ?", [$gina]);
ok(($log['actor'] ?? null) === 'system' && str_contains($log['summary'], 'December 31, 2026'), 'The log says the app did it, not whoever was signed in');
at('2026-12-29 10:00');
$una = person(['first_name' => 'Una', 'last_name' => 'Known', 'supervisor_id' => $pm, 'property_id' => $maple, 'entity_id' => $entity]);
Employees::save(['id' => $una, 'status' => 'terminated']);
ok(Employees::row($una)['term_date'] === null && Employees::issues(Employees::row($una)) === ['last_day_missing'], 'An unknown last day stays blank and is flagged, never filled in with a date');
eq(array_column(Router::dispatch('people.list', 'GET', ['issue' => 'last_day_missing'], $execNo)['people'], 'id'), [$una], 'Past employees whose last day is missing can be listed');
Router::dispatch('people.leave', 'POST', ['id' => $una, 'last_day' => '2026-11-30'], $admin);
ok(Employees::row($una)['status'] === 'terminated' && Employees::issues(Employees::row($una)) === [], 'Entering the last day clears the flag');
throws(static fn () => Router::dispatch('people.leave', 'POST', ['id' => $una, 'last_day' => '2019-01-01'], $admin), 'A last day before the hire date is refused');
throws(static fn () => Employees::delete($una), 'Past employees can’t be deleted');
$away = person(['first_name' => 'Lee', 'last_name' => 'Away', 'status' => 'leave']);
Employees::save(['id' => $away, 'term_date' => '2027-01-15']);
eq(Employees::row($away)['status'], 'leave', 'Someone on leave stays on leave until their last day');
Employees::save(['id' => $away, 'status' => 'terminated']);
eq([Employees::row($away)['status'], Employees::row($away)['term_date']], ['leave', '2027-01-15'], 'Marking them as past before that day keeps the date they have');

// Who sees what
$pastFor = static fn (array $u) => array_column(Router::dispatch('people.past', 'GET', [], $u)['past'], null, 'id');
throws(static fn () => Router::dispatch('people.past', 'GET', [], $mgr), 'Managers can’t open Past employees', 403);
throws(static fn () => Router::dispatch('people.past', 'GET', [], $emp), 'Employees can’t either', 403);
throws(static fn () => Router::dispatch('people.get', 'GET', ['id' => $una], $mgr), 'A past employee’s profile is closed to their old manager', 404);
throws(static fn () => Router::dispatch('separations.save', 'POST', ['employee_id' => $una, 'type' => 'resigned'], $execSee), 'View access can’t change a separation record', 403);
throws(static fn () => Router::dispatch('separations.save', 'POST', ['employee_id' => $una, 'type' => 'resigned'], $admin), 'Administrators need separation access too', 403);
throws(static fn () => Router::dispatch('separations.save', 'POST', ['employee_id' => $una, 'type' => 'fired'], $execDo), 'Unknown separation types are refused', 400);
Router::dispatch('separations.save', 'POST', ['employee_id' => $una, 'type' => 'terminated', 'notes' => 'Private matter XYZZY'], $execDo);
$see = Router::dispatch('people.get', 'GET', ['id' => $una], $execSee)['person'];
ok($see['separation']['type_label'] === 'Terminated' && $see['separation']['notes'] === 'Private matter XYZZY' && $see['documents'] === [], 'People with separation access see the type, notes and documents');
foreach (['an executive' => $execNo, 'an administrator' => $admin] as $who => $u) {
    $p = Router::dispatch('people.get', 'GET', ['id' => $una], $u)['person'];
    $l = $pastFor($u)[$una];
    ok(!str_contains((string) json_encode([$p, $l]), 'XYZZY') && !array_key_exists('separation', $p) && !array_key_exists('separation', $l) && !array_key_exists('documents', $p) && !array_key_exists('documents', $l),
        "Without it, $who gets the last day, title and location, but nothing confidential");
}
eq((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE details LIKE '%XYZZY%' OR summary LIKE '%XYZZY%' OR (action = 'separation_update' AND (summary LIKE '%erminated%' OR details LIKE '%erminated%'))"), 0, 'The audit log records that it changed, not what it says');
throws(static fn () => Access::require(['separation_access' => 'edit'] + $mgr, 'separations.view'), 'Managers can’t hold separation access', 403);
\Dwell\Core\Users::save($admin, ['id' => $execNo['id'], 'email' => 'exec-plain@test.dev', 'name' => 'Exec', 'role' => 'executive', 'separation_access' => 'view', 'entity_access' => 'view']);
eq(Db::one('SELECT separation_access, entity_access FROM users WHERE id = ?', [$execNo['id']]), ['separation_access' => 'view', 'entity_access' => 'view'], 'Administrators grant it person by person');
\Dwell\Core\Users::save($admin, ['id' => $execNo['id'], 'email' => 'exec-plain@test.dev', 'name' => 'Exec', 'role' => 'executive', 'separation_access' => 'none']);
eq(Db::one('SELECT separation_access, entity_access FROM users WHERE id = ?', [$execNo['id']]), ['separation_access' => 'none', 'entity_access' => 'view'], 'The two private areas are granted separately');

// Documents
$pdf = tempnam(sys_get_temp_dir(), 'doc');
file_put_contents($pdf, "%PDF-1.4\nTest letter");
$asFile = static fn (string $path, string $name) => ['error' => UPLOAD_ERR_OK, 'tmp_name' => $path, 'name' => $name, 'size' => filesize($path)];
$doc = Documents::upload($execDo, $una, $asFile($pdf, '../Offer "letter".pdf'), 'Offer letter');
$listed = Documents::list($una);
ok(count($listed) === 1 && $listed[0]['title'] === 'Offer letter' && $listed[0]['file_name'] === 'Offer "letter".pdf' && !array_key_exists('stored_as', $listed[0]), 'A document is filed under the person, without its path');
ok(is_file(Documents::find($doc)['path']) && !str_contains(Documents::find($doc)['path'], 'letter'), 'It is stored under a random name');
file_put_contents($pdf, '<?php echo 1;');
throws(static fn () => Documents::upload($execDo, $una, $asFile($pdf, 'letter.pdf'), ''), 'A file that isn’t what its name says is refused', 400);
throws(static fn () => Documents::upload($execDo, $una, $asFile($pdf, 'letter.php'), ''), 'Other kinds of file are refused', 400);
throws(static fn () => Router::dispatch('documents.upload', 'POST', ['employee_id' => $una], $execSee), 'View access can’t add documents', 403);
throws(static fn () => Router::dispatch('documents.delete', 'POST', ['id' => $doc], $admin), 'Administrators without the access can’t remove one', 403);
eq((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'document_%' AND (summary LIKE '%Offer%' OR details LIKE '%Offer%')"), 0, 'Document titles stay out of the audit log');
$path = Documents::find($doc)['path'];
Router::dispatch('documents.delete', 'POST', ['id' => $doc], $execDo);
ok(!is_file($path) && Documents::find($doc) === null, 'Removing a document erases the file');

// Coming back
Router::dispatch('people.stay', 'POST', ['id' => $una, 'hire_date' => '2026-12-28'], $admin);
$back = Employees::row($una);
ok($back['status'] === 'active' && $back['term_date'] === null && $back['hire_date'] === '2026-12-28' && $back['original_hire_date'] === '2020-01-15', 'A rehire is current again, with the first hire date kept');
$hist = Router::dispatch('people.get', 'GET', ['id' => $una], $execSee)['person']['earlier_periods'];
ok(count($hist) === 1 && $hist[0]['last_day'] === '2026-11-30' && $hist[0]['start_date'] === '2020-01-15' && $hist[0]['entity_name'] === 'Dwell Communities, LLC' && $hist[0]['supervisor_name'] === 'Pat Manager'
    && $hist[0]['type_label'] === 'Terminated', 'The earlier period stays as history, with where they worked');
$hist = Router::dispatch('people.get', 'GET', ['id' => $una], $execNo)['person']['earlier_periods'];
ok(count($hist) === 1 && !array_key_exists('type', $hist[0]) && !array_key_exists('notes', $hist[0]), 'Its confidential part still needs separation access');
throws(static fn () => Employees::delete($una), 'Someone with employment history can’t be deleted');
$oops = person(['first_name' => 'Ollie', 'last_name' => 'Oops', 'hire_date' => '2024-05-01']);
Employees::save(['id' => $oops, 'status' => 'terminated']);
Router::dispatch('people.stay', 'POST', ['id' => $oops], $admin);
ok(Employees::row($oops)['status'] === 'active' && !Db::value('SELECT COUNT(*) FROM employee_separations WHERE employee_id = ?', [$oops]), 'Undoing a mistake leaves no false history');
Router::dispatch('separations.save', 'POST', ['employee_id' => $oops, 'last_day' => '2026-12-01', 'type' => 'other', 'notes' => 'Typed on the wrong person'], $execDo);
Router::dispatch('people.stay', 'POST', ['id' => $oops], $admin);
$seen = static fn (array $who) => Router::dispatch('people.get', 'GET', ['id' => $oops], $who)['person']['earlier_periods'];
ok($seen($execNo) === [] && count($seen($execSee)) === 1 && $seen($execSee)[0]['was_mistake'] === true && $seen($execSee)[0]['notes'] === 'Typed on the wrong person',
    'Notes written by mistake are kept for people with separation access, not shown as an earlier job');
throws(static fn () => Router::dispatch('people.stay', 'POST', ['id' => $oops, 'hire_date' => '2026-01-01'], $admin), 'A new start date is only for someone who left', 400);

// ===================================================================== reporting structure
section('Reporting structure: joint managers, divisions, property groups');
$jo = person(['first_name' => 'Jo', 'last_name' => 'Joint', 'work_email' => 'jo@test.dev']);
$joUser = user('jo@test.dev', 'manager', $jo);
ok(!in_array($pm, Access::visibleIds($joUser), true), 'Before: another manager doesn’t see the property manager');
Employees::save(['id' => $pm, 'supervisor_id' => $rm, 'co_manager_ids' => [$jo, $rm, $jo]]);
eq(Employees::coManagers()[$pm] ?? null, [$jo], 'Joint managers are stored once, without repeating the supervisor');
ok(in_array($pm, Access::visibleIds($joUser), true) && in_array($tech, Access::visibleIds($joUser), true), 'Someone managing jointly sees the person and everyone below them');
ok(in_array(['id' => $pm, 'name' => 'Pat Manager', 'job_title' => null, 'joint' => true], Router::dispatch('people.get', 'GET', ['id' => $jo], $admin)['person']['reports'], true), 'Their profile lists the shared report');
throws(static fn () => Employees::save(['id' => $jo, 'supervisor_id' => $tech]), 'Loops through a joint manager are refused');
throws(static fn () => Employees::save(['id' => $rm, 'co_manager_ids' => [$tech]]), 'A joint manager can’t be someone below them');
Employees::save(['id' => $pm, 'job_title' => 'Property Manager']);
eq(Employees::coManagers()[$pm] ?? null, [$jo], 'Other edits leave joint managers alone');
Employees::save(['id' => $pm, 'supervisor_id' => $jo]);
ok(!isset(Employees::coManagers()[$pm]), 'A joint manager who becomes the supervisor isn’t listed twice');
Employees::save(['id' => $pm, 'supervisor_id' => $rm, 'co_manager_ids' => [$jo]]);
Employees::save(['id' => $rm, 'status' => 'leave']);
eq(Employees::owner(Employees::row($pm))['source'], 'joint', 'When the supervisor is away, a joint manager gets the celebration reminders');
Employees::save(['id' => $rm, 'status' => 'active']);
Employees::save(['id' => $other, 'placement_note' => 'Which team?']);
ok(in_array('placement', Employees::issues(Employees::row($other)), true) && Router::dispatch('dashboard', 'GET', [], $admin)['kpis']['placement'] === 1, 'An unclear placement is flagged for leadership');
$div = Organization::save('departments', ['name' => 'Construction', 'entity_id' => $entity, 'overseers' => [['id' => $ceo, 'label' => 'Executive oversight'], ['id' => $rm, 'label' => 'Team oversight'], ['id' => $ceo]]]);
eq(array_map(static fn ($o) => [$o['id'], $o['label']], Organization::get('departments', $div)['overseers']), [[$ceo, 'Executive oversight'], [$rm, 'Team oversight']], 'A division can have several overseers, each with their own role');
Organization::save('departments', ['id' => $div, 'name' => 'Construction']);
eq(count(Organization::get('departments', $div)['overseers']), 2, 'Saving something else keeps the overseers');
throws(static fn () => Employees::delete($ceo), 'Someone who oversees a division can’t be deleted');
throws(static fn () => Organization::delete('entities', $entity), 'An entity with divisions can’t be deleted');
$child = Organization::save('entities', ['name' => 'Child Co', 'oversight_entity_id' => $entity]);
throws(static fn () => Organization::save('entities', ['id' => $entity, 'oversight_entity_id' => $child]), 'Oversight loops are refused');
$wing = Organization::save('properties', ['name' => 'Maple East', 'parent_id' => $maple]);
throws(static fn () => Organization::save('properties', ['name' => 'Attic', 'parent_id' => $wing]), 'A property group can’t be inside another group');
$east = person(['first_name' => 'Edie', 'last_name' => 'East', 'property_id' => $wing]);
ok(in_array($east, array_column(Router::dispatch('people.list', 'GET', ['property_id' => $maple], $admin)['people'], 'id'), true), 'Filtering by a property group includes the properties in it');
$lists = Router::dispatch('org.lists', 'GET', [], $mgr);
ok(!array_key_exists('overseers', $lists['entities'][0]) && !array_key_exists('manager_id', $lists['properties'][0]) && array_key_exists('parent_id', $lists['properties'][0]), 'Managers get the structure without who oversees what');
Organization::delete('departments', $div);
eq((int) Db::value("SELECT COUNT(*) FROM org_overseers WHERE subject = 'department' AND subject_id = ?", [$div]), 0, 'Deleting a division removes its overseers too');

// ---- the same through a workbook
$head = ['First name', 'Last name', 'Job title', 'Department', 'Legal entity', 'Property / office', 'Supervisor', 'Also reports to', 'Placement to confirm', 'Status', 'Classification', 'Hire date', 'Last day'];
$csv = static fn (array $rows) => Importer::preview(upload(array_merge([$head], $rows)));
$zoe = person(['first_name' => 'Zoe', 'last_name' => 'Zimmerman', 'property_id' => $maple]);
$dan = person(['first_name' => 'Daniel', 'last_name' => 'Stone', 'property_id' => $maple]);
$cruz = person(['first_name' => 'Ana', 'last_name' => 'Cruz', 'property_id' => $maple]);
$plan = $csv([
    ['Zoe', 'Zimerman', null, null, null, null, null, null, null, 'Active', null, null, null],                         // one letter off
    ['Dan', 'Stone', null, null, null, null, null, null, null, 'Active', null, null, null],                            // short first name
    ['Ana', 'Cruz Lopez', null, null, null, null, null, null, null, 'Active', null, null, null],                       // second last name
    ['Newton', 'Newell', 'Painter', null, null, 'Maple Commons', 'Rhea Regional', 'Jo Joint; Cara Chief; Nobody Here', 'Which team?', 'Active', '1099 contractor', serial('2026-12-01'), null],
    ['Olive', 'Outgoing', null, null, null, 'Maple Commons', 'Pat Manager', null, null, 'Active', null, serial('2025-01-06'), serial('2027-01-15')],
    ['Una', 'Known', null, null, null, null, null, null, null, 'Past employee', null, null, null],
    ['Tess', 'Tech', null, null, null, null, null, null, null, 'Active', null, null, serial('2026-01-31')],
]);
$pr = plan_rows($plan);
eq([$pr['Zoe Zimerman']['candidates'][0]['id'] ?? null, $pr['Dan Stone']['candidates'][0]['id'] ?? null, $pr['Ana Cruz Lopez']['candidates'][0]['id'] ?? null], [$zoe, $dan, $cruz], 'Names that are nearly a saved person’s are pointed out: a typo, a short first name, a second last name');
ok(!$plan['ready'] && $plan['summary']['ambiguous'] === 3, '…and need an answer before anything is saved');
ok(in_array('No last day in the file: it will be flagged to confirm', $pr['Una Known']['issues'], true), 'A past employee without a last day is pointed out');
ok((bool) preg_grep('/^Marked active, but the last day given \(January 31, 2026\) has passed/', $pr['Tess Tech']['issues']) && $pr['Tess Tech']['action'] === 'unchanged', 'An old last day on an active row is flagged, not used');
ok((bool) preg_grep('/Nobody Here/', $pr['Newton Newell']['issues']), 'A joint manager who isn’t found is pointed out');
$dec = $plan['decisions'];
$dec['rows'] = [(string) $pr['Zoe Zimerman']['row'] => ['match' => $zoe], (string) $pr['Dan Stone']['row'] => ['match' => 'new'], (string) $pr['Ana Cruz Lopez']['row'] => ['match' => $cruz]];
$dec['terminate_missing'] = [$oops, $away];
$plan = Importer::preview($plan['id'], $dec);
$pr = plan_rows($plan);
eq([$pr['Zoe Zimerman']['action'], $pr['Dan Stone']['action'], $pr['Ana Cruz Lopez']['action']], ['update', 'create', 'update'], 'The answers decide: same person, or someone new');
ok($plan['ready'], 'Then it can be applied');
$pastBefore = (int) Db::value("SELECT COUNT(*) FROM employees WHERE status = 'terminated'");
Importer::apply($admin, $plan['id'], $dec, $plan['hash']);
eq((int) Db::value("SELECT COUNT(*) FROM employees WHERE status = 'terminated'") - $pastBefore, $plan['summary']['to_past'], 'The review says how many people will move to Past employees');
eq([Employees::row($zoe)['last_name'], Employees::row($cruz)['last_name'], Employees::row($dan)['first_name']], ['Zimerman', 'Cruz Lopez', 'Daniel'], 'A confirmed match corrects the saved name; nobody is added twice');
$newt = (int) Db::value("SELECT id FROM employees WHERE first_name = 'Newton'");
ok(Employees::row($newt)['supervisor_id'] === $rm && Employees::coManagers()[$newt] === [$jo, $ceo] && Employees::row($newt)['placement_note'] === 'Which team?' && Employees::isContractor(Employees::row($newt)), 'Joint managers, the placement note and 1099 status come in');
$olive = Db::one("SELECT status, term_date FROM employees WHERE first_name = 'Olive'");
eq($olive, ['status' => 'active', 'term_date' => '2027-01-15'], 'An upcoming last day is kept, and they stay on the team until then');
eq([Employees::row($una)['status'], Employees::row($una)['term_date']], ['terminated', null], 'A past employee without a last day keeps it blank');
eq([Employees::row($oops)['status'], Employees::row($oops)['term_date']], ['terminated', null], 'People missing from the file who have left get no made-up date');
eq([Employees::row($away)['status'], Employees::row($away)['term_date']], ['leave', '2027-01-15'], '…and one with an upcoming last day keeps it');
$again = Importer::preview(upload([$head, ['Newton', 'Newell', 'Painter', null, null, 'Maple Commons', 'Rhea Regional', 'Cara Chief; Jo Joint', 'Which team?', 'Active', '1099 contractor', serial('2026-12-01'), null]]));
eq(plan_rows($again)['Newton Newell']['action'], 'unchanged', 'The same joint managers in another order are no change');
$plan = Importer::preview(upload([['First name', 'Last name', 'Legal entity'], ['Kit', 'Contra', 'Independent contractors (1099)']]));
Importer::apply($admin, $plan['id'], $plan['decisions'], $plan['hash']);
eq(Db::one("SELECT classification, entity_id FROM employees WHERE first_name = 'Kit' AND last_name = 'Contra'"), ['classification' => 'contractor', 'entity_id' => $contractors], 'Someone filed under the 1099 contractors is marked as a contractor');
// Two people trading places looks like a loop halfway through
$a = person(['first_name' => 'Abe', 'last_name' => 'Above', 'supervisor_id' => $ceo]);
$b = person(['first_name' => 'Bo', 'last_name' => 'Below', 'supervisor_id' => $a]);
$plan = Importer::preview(upload([['First name', 'Last name', 'Supervisor'], ['Abe', 'Above', 'Bo Below'], ['Bo', 'Below', 'Cara Chief']]));
$sum = Importer::apply($admin, $plan['id'], $plan['decisions'], $plan['hash']);
ok(Employees::row($a)['supervisor_id'] === $b && Employees::row($b)['supervisor_id'] === $ceo && $sum['problems'] === [], 'Two people trading places come out right, whatever the order');
if ($zip) {
    $book = static fn () => upload([
        'Legal entities' => [['Legal entity', 'Type', 'Under the oversight of', 'Overseen by'],
            ['Parkside Homes LLC', 'Employer', 'Main Street LLC', 'Newton Newell; Quincy Quick (Operations)'],   // points down the sheet, and at someone added below
            ['Main Street LLC', 'Employer', null, null],
            ['Child Co', null, 'Nowhere Inc', null]],
        'Properties' => [['Property / office', 'Part of', 'Property manager'], ['Birch Row', 'Birch Village', null], ['Birch Village', null, 'Quincy Quick']],
        'Departments' => [['Department', 'Part of', 'Overseen by'], ['Construction', 'Main Street LLC', 'Cara Chief (Executive oversight), Rhea Regional (Team oversight, daily)']],
        'People' => [['First name', 'Last name', 'Legal entity', 'Property / office', 'Supervisor'], ['Quincy', 'Quick', 'Main Street LLC', 'Birch Village', 'Cara Chief']],
    ]);
    $plan = Importer::preview($book());
    ok($plan['ready'] && $plan['org']['counts']['create'] === 5, 'Divisions, groups and overseers are read from the workbook');
    ok((bool) preg_grep('/Nowhere Inc/', $plan['org']['records']['entities'][2]['issues']), 'An unknown parent is pointed out');
    $sum = Importer::apply($admin, $plan['id'], $plan['decisions'], $plan['hash']);
    $main = Organization::match('entities', 'Main Street LLC');
    $park = Organization::get('entities', Organization::match('entities', 'Parkside Homes LLC'));
    $quincy = (int) Db::value("SELECT id FROM employees WHERE first_name = 'Quincy'");
    ok($park['oversight_entity_id'] === $main && array_map(static fn ($o) => [$o['id'], $o['label']], $park['overseers']) === [[$newt, null], [$quincy, 'Operations']], 'An entity under another one, overseen by someone added in the same upload');
    $village = Organization::match('properties', 'Birch Village');
    ok(Organization::get('properties', Organization::match('properties', 'Birch Row'))['parent_id'] === $village && Organization::get('properties', $village)['manager_id'] === $quincy, 'A property inside a group, and the group’s manager');
    $dept = Organization::get('departments', Organization::match('departments', 'Construction'));
    ok($dept['entity_id'] === $main && array_column($dept['overseers'], 'label') === ['Executive oversight', 'Team oversight, daily'], 'A division of an entity with two overseers');
    $again = Importer::preview($book());
    ok($again['org']['counts']['create'] === 0 && $again['org']['counts']['update'] === 0 && $again['summary']['update'] === 0, 'Uploading it again changes nothing');
}

// ===================================================================== upgrades
section('Updating an older database');
// Before renewal guides: it gets the new columns, and keeps its records.
Db::run('ALTER TABLE entity_obligations DROP FOREIGN KEY fk_eobl_guide, DROP KEY ix_eobl_guide, DROP COLUMN guide_id');
Db::run('ALTER TABLE entity_registrations DROP COLUMN account_number');
$before = (int) Db::value('SELECT COUNT(*) FROM entity_obligations');
$steps = Migrations::run();
ok(count($steps) === 2 && Db::value("SHOW COLUMNS FROM entity_obligations LIKE 'guide_id'") !== null && Db::value("SHOW COLUMNS FROM entity_registrations LIKE 'account_number'") !== null
    && (int) Db::value('SELECT COUNT(*) FROM entity_obligations') === $before, 'An older database is brought up to date without losing records');
eq(Migrations::run(), [], 'Running the update again changes nothing');
// Before past-employee records and company structure
Db::run('ALTER TABLE users DROP COLUMN separation_access');
Db::run('ALTER TABLE employees DROP COLUMN placement_note');
Db::run('ALTER TABLE entities DROP FOREIGN KEY fk_entities_oversight, DROP COLUMN oversight_entity_id');
Db::run('ALTER TABLE properties DROP FOREIGN KEY fk_properties_parent, DROP COLUMN parent_id');
Db::run('ALTER TABLE departments DROP FOREIGN KEY fk_departments_entity, DROP COLUMN entity_id');
Db::run("UPDATE employees SET status = 'active', term_date = '2021-06-30' WHERE id = ?", [$tech]); // left once, came back since
$steps = Migrations::run();
Employees::flush();
Organization::flush();
eq(count($steps), 3, 'Separation access, past-employee records and company structure are added');
ok(Employees::row($tech)['status'] === 'active' && Employees::row($tech)['term_date'] === null
    && Db::value('SELECT last_day FROM employee_separations WHERE employee_id = ? AND returned_on IS NOT NULL', [$tech]) === '2021-06-30', 'A current person’s old last day becomes history, so nobody is moved out by mistake');
eq((int) Db::value("SELECT COUNT(*) FROM users WHERE separation_access <> 'none'"), 0, 'Nobody gets separation access until it is given');
eq(Migrations::run(), [], 'Running that update again changes nothing either');

echo "\n" . ($fail ? "FAILED: $fail failed, $pass passed\n" : "All $pass tests passed.\n");
exit($fail ? 1 : 0);
