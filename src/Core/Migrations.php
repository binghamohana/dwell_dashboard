<?php
declare(strict_types=1);

namespace Dwell\Core;

/**
 * Schema changes after the first release go here, so `php bin/install.php` brings any
 * existing database up to date. Each step must be safe to run more than once.
 */
final class Migrations
{
    public static function run(): array
    {
        $done = [];
        // Seed the two brands named in the brief (editable under Organization).
        if (!Db::value('SELECT COUNT(*) FROM brands')) {
            foreach ([['Dwell Communities', '#113263', 1], ['58 Place', '#8A4B6E', 2]] as [$name, $color, $sort]) {
                Db::insert('brands', ['name' => $name, 'color' => $color, 'sort' => $sort, 'created_at' => Time::nowDb(), 'updated_at' => Time::nowDb()]);
                $done[] = "added company $name";
            }
        }
        // Official Dwell blue replaces the first release's default color.
        if (Db::run("UPDATE brands SET color = '#113263', updated_at = ? WHERE color = '#1F3D4F'", [Time::nowDb()])->rowCount()) {
            $done[] = 'updated Dwell Communities to the official blue';
        }
        Db::run("INSERT IGNORE INTO settings (name, value) VALUES ('next_employee_number', '1')");
        // Entities module: who may see business entities (the new tables come from schema.sql).
        if (!self::hasColumn('users', 'entity_access')) {
            Db::run("ALTER TABLE users ADD COLUMN entity_access ENUM('none','view','edit') NOT NULL DEFAULT 'none' AFTER alerts");
            $done[] = 'added business-entity access to accounts (nobody has it until an administrator grants it)';
        }
        // How to renew: each filing can point to a guide (the entity_guides table comes from schema.sql).
        if (!self::hasColumn('entity_obligations', 'guide_id')) {
            Db::run('ALTER TABLE entity_obligations ADD COLUMN guide_id INT UNSIGNED NULL AFTER registration_id, ADD KEY ix_eobl_guide (guide_id),
                ADD CONSTRAINT fk_eobl_guide FOREIGN KEY (guide_id) REFERENCES entity_guides (id) ON DELETE SET NULL');
            $done[] = 'added renewal guides to filings (load them with Entities → Import workbook)';
        }
        if (!self::hasColumn('entity_registrations', 'account_number')) {
            Db::run('ALTER TABLE entity_registrations ADD COLUMN account_number VARCHAR(60) NULL AFTER file_number');
            $done[] = 'added account numbers to registrations';
        }
        return $done;
    }

    private static function hasColumn(string $table, string $column): bool
    {
        return (bool) Db::value('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
    }
}
