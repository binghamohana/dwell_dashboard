-- Dwell Central database schema (MySQL 5.7+/8.0, MariaDB 10.3+).
-- Run with:  php bin/install.php   (safe to re-run; it also applies migrations)
--
-- Conventions: InnoDB + utf8mb4; timestamps are UTC DATETIME; calendar dates (birthdays,
-- hire dates) are plain DATE / month+day values with no time zone. Shared organization tables
-- (brands, entities, properties, departments) are used by every module (Employees now;
-- Entities, Properties, Projects and Resources later), so records are linked, never retyped.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  name        VARCHAR(64)  NOT NULL PRIMARY KEY,
  value       MEDIUMTEXT   NULL,
  updated_at  DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- organization

CREATE TABLE IF NOT EXISTS brands (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  color       CHAR(7)      NOT NULL DEFAULT '#113263',
  sort        SMALLINT     NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL,
  updated_at  DATETIME     NOT NULL,
  UNIQUE KEY uq_brands_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legal entities (employers). "contractor" covers 1099 / vendor records that have no employer.
CREATE TABLE IF NOT EXISTS entities (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(160) NOT NULL,
  legal_name  VARCHAR(190) NULL,
  kind        ENUM('employer','contractor','other') NOT NULL DEFAULT 'employer',
  brand_id    INT UNSIGNED NULL,
  aliases     VARCHAR(1000) NULL,          -- other spellings seen in imports, one per line
  sort        SMALLINT     NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL,
  updated_at  DATETIME     NOT NULL,
  UNIQUE KEY uq_entities_name (name),
  CONSTRAINT fk_entities_brand FOREIGN KEY (brand_id) REFERENCES brands (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Properties, offices and service teams ("divisions" in the HR file).
CREATE TABLE IF NOT EXISTS properties (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(160) NOT NULL,
  short_name  VARCHAR(60)  NULL,
  kind        ENUM('property','office','team','other') NOT NULL DEFAULT 'property',
  brand_id    INT UNSIGNED NULL,
  address     VARCHAR(255) NULL,
  manager_id  INT UNSIGNED NULL,           -- employee who manages it (celebration owner fallback)
  aliases     VARCHAR(1000) NULL,
  sort        SMALLINT     NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL,
  updated_at  DATETIME     NOT NULL,
  UNIQUE KEY uq_properties_name (name),
  CONSTRAINT fk_properties_brand FOREIGN KEY (brand_id) REFERENCES brands (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  aliases     VARCHAR(1000) NULL,
  sort        SMALLINT     NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL,
  updated_at  DATETIME     NOT NULL,
  UNIQUE KEY uq_departments_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- employees

CREATE TABLE IF NOT EXISTS employees (
  id                    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code                  VARCHAR(16)  NOT NULL,      -- stable Dwell Central ID (DC-00042), never reused
  hr_id                 VARCHAR(64)  NULL,          -- ID in the HR / payroll system
  first_name            VARCHAR(80)  NOT NULL,
  last_name             VARCHAR(120) NOT NULL DEFAULT '',
  preferred_name        VARCHAR(80)  NULL,          -- the first name they go by
  work_email            VARCHAR(190) NULL,
  job_title             VARCHAR(160) NULL,
  department_id         INT UNSIGNED NULL,
  entity_id             INT UNSIGNED NULL,          -- legal employing entity
  brand_id              INT UNSIGNED NULL,          -- affiliated brand (Dwell Communities / 58 Place)
  property_id           INT UNSIGNED NULL,          -- primary property or office
  supervisor_id         INT UNSIGNED NULL,
  dotted_line_id        INT UNSIGNED NULL,
  celebration_owner_id  INT UNSIGNED NULL,          -- explicit override; otherwise worked out (see Owners)
  classification        ENUM('full_time','part_time','contractor','temporary','other') NULL,
  status                ENUM('active','leave','terminated') NOT NULL DEFAULT 'active',
  hire_date             DATE NULL,                  -- most recent hire (the rehire date for rehires)
  original_hire_date    DATE NULL,                  -- first hire, when they worked here before
  term_date             DATE NULL,
  birth_month           TINYINT UNSIGNED NULL,
  birth_day             TINYINT UNSIGNED NULL,
  birth_year            SMALLINT UNSIGNED NULL,     -- kept only when Settings → store_birth_year allows
  birthday_status       ENUM('ok','needs_review','missing') NOT NULL DEFAULT 'missing',
  hire_status           ENUM('ok','needs_review','missing') NOT NULL DEFAULT 'missing',
  celebrate_birthday    TINYINT(1)   NOT NULL DEFAULT 1,
  celebrate_anniversary TINYINT(1)   NOT NULL DEFAULT 1,
  photo                 VARCHAR(64)  NULL,          -- approved photo, file in storage/photos
  notes                 TEXT NULL,                  -- internal notes (system administrators only)
  verified_at           DATETIME NULL,              -- checked against HR; imports never overwrite silently
  verified_by           INT UNSIGNED NULL,
  source                VARCHAR(40)  NULL,          -- 'import #12', 'manual'
  created_at            DATETIME NOT NULL,
  updated_at            DATETIME NOT NULL,
  UNIQUE KEY uq_employees_code (code),
  UNIQUE KEY uq_employees_hr (hr_id),
  UNIQUE KEY uq_employees_email (work_email),
  KEY ix_employees_status (status),
  KEY ix_employees_supervisor (supervisor_id),
  KEY ix_employees_property (property_id),
  KEY ix_employees_name (last_name, first_name),
  KEY ix_employees_birthday (birth_month, birth_day),
  CONSTRAINT fk_emp_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_entity FOREIGN KEY (entity_id) REFERENCES entities (id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_brand FOREIGN KEY (brand_id) REFERENCES brands (id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_property FOREIGN KEY (property_id) REFERENCES properties (id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_supervisor FOREIGN KEY (supervisor_id) REFERENCES employees (id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_dotted FOREIGN KEY (dotted_line_id) REFERENCES employees (id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_owner FOREIGN KEY (celebration_owner_id) REFERENCES employees (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Additional property assignments (the primary one is employees.property_id).
CREATE TABLE IF NOT EXISTS employee_properties (
  employee_id  INT UNSIGNED NOT NULL,
  property_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (employee_id, property_id),
  CONSTRAINT fk_ep_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE,
  CONSTRAINT fk_ep_property FOREIGN KEY (property_id) REFERENCES properties (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- business entities
-- The Entities module: legal details, registrations, filing deadlines and ownership for each record in
-- `entities`. Only executives and administrators given entity access (users.entity_access) can see it.
-- Legal details live here rather than on `entities`, so the shared organization lists never carry them.

CREATE TABLE IF NOT EXISTS entity_profiles (
  entity_id          INT UNSIGNED NOT NULL PRIMARY KEY,
  entity_type        VARCHAR(60)  NULL,          -- LLC, Corporation, Nonprofit corporation, Trust
  status             ENUM('active','inactive','closed','unknown') NOT NULL DEFAULT 'unknown',
  formation_state    VARCHAR(40)  NULL,
  formation_date     DATE NULL,
  file_number        VARCHAR(60)  NULL,          -- file or control number in the state of formation
  ein                VARCHAR(20)  NULL,          -- shown masked; the full number is shown on request and logged
  ein_note           VARCHAR(190) NULL,
  federal_start      DATE NULL,
  dba                VARCHAR(255) NULL,
  sic                VARCHAR(60)  NULL,
  naics              VARCHAR(120) NULL,
  principal_address  VARCHAR(255) NULL,
  mailing_address    VARCHAR(255) NULL,
  notes              TEXT NULL,
  updated_at         DATETIME NOT NULL,
  CONSTRAINT fk_eprof_entity FOREIGN KEY (entity_id) REFERENCES entities (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where each entity is registered: its home state, other states, local licenses, tax and payroll accounts.
CREATE TABLE IF NOT EXISTS entity_registrations (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_id           INT UNSIGNED NOT NULL,
  kind                ENUM('home','foreign','license','account','other') NOT NULL DEFAULT 'home',
  jurisdiction        VARCHAR(80)  NOT NULL,      -- Georgia, Delaware, City of Atlanta, Cobb County
  agency              VARCHAR(120) NULL,
  file_number         VARCHAR(60)  NULL,
  account_number      VARCHAR(60)  NULL,          -- when the agency uses one besides the license number
  registered_on       DATE NULL,
  status              VARCHAR(80)  NULL,          -- the registry's own wording, e.g. Active/Compliance
  standing            ENUM('good','attention','bad','closed','unknown') NOT NULL DEFAULT 'unknown',
  status_checked_on   DATE NULL,
  status_source       VARCHAR(190) NULL,
  registered_agent    VARCHAR(190) NULL,
  agent_address       VARCHAR(255) NULL,
  last_annual_filing  VARCHAR(20)  NULL,
  expires_on          DATE NULL,
  record_url          VARCHAR(500) NULL,          -- the official record, or the registry's search page
  lookup_hint         VARCHAR(190) NULL,          -- what to search for there
  handled_by          VARCHAR(120) NULL,
  dba                 VARCHAR(190) NULL,
  address             VARCHAR(255) NULL,
  notes               TEXT NULL,
  created_at          DATETIME NOT NULL,
  updated_at          DATETIME NOT NULL,
  KEY ix_ereg_entity (entity_id),
  CONSTRAINT fk_ereg_entity FOREIGN KEY (entity_id) REFERENCES entities (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How to renew: one guide per agency and kind of filing, shared by every entity that files it. A guide
-- names the password-manager item to sign in with; text that looks like a password is refused.
CREATE TABLE IF NOT EXISTS entity_guides (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title         VARCHAR(160) NOT NULL,
  jurisdiction  VARCHAR(80)  NULL,          -- NULL for a checklist that applies to every renewal
  summary       VARCHAR(500) NULL,
  portal_name   VARCHAR(120) NULL,          -- where to start, e.g. ATLBIZ
  portal_url    VARCHAR(500) NULL,
  sign_in       VARCHAR(500) NULL,
  have_ready    TEXT NULL,                  -- have_ready, steps and watch_out hold one item per line
  steps         TEXT NULL,
  watch_out     TEXT NULL,
  contact       VARCHAR(1000) NULL,
  source        VARCHAR(500) NULL,
  checked_on    DATE NULL,
  created_at    DATETIME NOT NULL,
  updated_at    DATETIME NOT NULL,
  UNIQUE KEY uq_eguide_title (title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Recurring filings and payments, each with its own due date: reminders go out reminder_days before
-- next_due_date, and calendar_event_id is kept once a calendar is connected (not built yet).
CREATE TABLE IF NOT EXISTS entity_obligations (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_id          INT UNSIGNED NOT NULL,
  registration_id    INT UNSIGNED NULL,
  guide_id           INT UNSIGNED NULL,          -- how to renew it (entity_guides)
  title              VARCHAR(160) NOT NULL,
  kind               ENUM('annual_registration','annual_report','franchise_tax','annual_tax','license_renewal','agent_fee','other') NOT NULL DEFAULT 'other',
  jurisdiction       VARCHAR(80)  NULL,
  frequency          ENUM('annual','quarterly','monthly','one_time','other') NOT NULL DEFAULT 'annual',
  due_rule           VARCHAR(500) NULL,
  next_due_date      DATE NULL,
  window_opens       DATE NULL,
  amount_cents       INT UNSIGNED NULL,
  amount_note        VARCHAR(255) NULL,
  amount_verified    TINYINT(1)   NOT NULL DEFAULT 0,
  file_url           VARCHAR(500) NULL,          -- where to file, renew or pay
  info_url           VARCHAR(500) NULL,          -- the official rule
  verified_on        DATE NULL,
  handled_by         VARCHAR(120) NULL,
  follow_up          TINYINT(1)   NOT NULL DEFAULT 0,
  follow_up_note     VARCHAR(500) NULL,
  reminder_days      SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  calendar_event_id  VARCHAR(190) NULL,
  last_done_on       DATE NULL,
  last_done_note     VARCHAR(255) NULL,
  is_active          TINYINT(1)   NOT NULL DEFAULT 1,
  notes              TEXT NULL,
  created_at         DATETIME NOT NULL,
  updated_at         DATETIME NOT NULL,
  KEY ix_eobl_entity (entity_id),
  KEY ix_eobl_due (is_active, next_due_date),
  KEY ix_eobl_guide (guide_id),
  CONSTRAINT fk_eobl_entity FOREIGN KEY (entity_id) REFERENCES entities (id) ON DELETE CASCADE,
  CONSTRAINT fk_eobl_registration FOREIGN KEY (registration_id) REFERENCES entity_registrations (id) ON DELETE SET NULL,
  CONSTRAINT fk_eobl_guide FOREIGN KEY (guide_id) REFERENCES entity_guides (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- People and outside parties (trusts, partners) that own entities but aren't entities here.
CREATE TABLE IF NOT EXISTS entity_owners (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(160) NOT NULL,
  kind        ENUM('person','other') NOT NULL DEFAULT 'person',
  notes       TEXT NULL,
  created_at  DATETIME NOT NULL,
  updated_at  DATETIME NOT NULL,
  UNIQUE KEY uq_eown_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who owns each entity: another entity or an owner above, with the share when known.
-- Exactly one of parent_entity_id and parent_owner_id is set.
CREATE TABLE IF NOT EXISTS entity_relationships (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  child_id          INT UNSIGNED NOT NULL,
  parent_entity_id  INT UNSIGNED NULL,
  parent_owner_id   INT UNSIGNED NULL,
  percent           DECIMAL(6,3) NULL,
  role              VARCHAR(80)  NULL,          -- Member, Manager, Shareholder
  status            ENUM('confirmed','pending') NOT NULL DEFAULT 'pending',
  source            VARCHAR(190) NULL,
  note              VARCHAR(500) NULL,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  UNIQUE KEY uq_erel_entity (child_id, parent_entity_id),
  UNIQUE KEY uq_erel_owner (child_id, parent_owner_id),
  CONSTRAINT fk_erel_child FOREIGN KEY (child_id) REFERENCES entities (id) ON DELETE CASCADE,
  CONSTRAINT fk_erel_parent FOREIGN KEY (parent_entity_id) REFERENCES entities (id) ON DELETE CASCADE,
  CONSTRAINT fk_erel_owner FOREIGN KEY (parent_owner_id) REFERENCES entity_owners (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Properties each entity owns or operates. property_name keeps the name (or the address, until there is
-- a property record), so a link survives until the Properties module adds the record.
CREATE TABLE IF NOT EXISTS entity_property_links (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_id      INT UNSIGNED NOT NULL,
  property_id    INT UNSIGNED NULL,
  property_name  VARCHAR(190) NOT NULL,
  role           ENUM('owns','operates','manages','other') NOT NULL DEFAULT 'owns',
  status         ENUM('confirmed','pending') NOT NULL DEFAULT 'pending',
  note           VARCHAR(500) NULL,
  created_at     DATETIME NOT NULL,
  updated_at     DATETIME NOT NULL,
  KEY ix_eplink_entity (entity_id),
  CONSTRAINT fk_eplink_entity FOREIGN KEY (entity_id) REFERENCES entities (id) ON DELETE CASCADE,
  CONSTRAINT fk_eplink_property FOREIGN KEY (property_id) REFERENCES properties (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Conflicts and open questions to review. The fingerprint stops an import adding the same item twice.
CREATE TABLE IF NOT EXISTS entity_reviews (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_id    INT UNSIGNED NULL,          -- NULL for items about the whole list
  topic        ENUM('conflict','relationship','registration','deadline','missing','other') NOT NULL DEFAULT 'other',
  severity     ENUM('high','medium','low') NOT NULL DEFAULT 'medium',
  title        VARCHAR(255) NOT NULL,
  detail       TEXT NULL,
  suggestion   VARCHAR(500) NULL,
  source       VARCHAR(255) NULL,
  status       ENUM('open','resolved') NOT NULL DEFAULT 'open',
  resolution   VARCHAR(500) NULL,
  resolved_by  INT UNSIGNED NULL,
  resolved_at  DATETIME NULL,
  fingerprint  CHAR(40) NOT NULL,
  created_at   DATETIME NOT NULL,
  updated_at   DATETIME NOT NULL,
  UNIQUE KEY uq_erev_fingerprint (fingerprint),
  KEY ix_erev_entity (entity_id),
  CONSTRAINT fk_erev_entity FOREIGN KEY (entity_id) REFERENCES entities (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- people who sign in

CREATE TABLE IF NOT EXISTS users (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email            VARCHAR(190) NOT NULL,
  name             VARCHAR(120) NOT NULL,
  role             ENUM('system_admin','executive','manager','employee') NOT NULL,
  employee_id      INT UNSIGNED NULL,           -- their own record (managers see the people under it)
  password_hash    VARCHAR(255) NULL,           -- NULL until they accept the invitation (or Google only)
  google_sub       VARCHAR(64)  NULL,
  org_report       TINYINT(1)   NOT NULL DEFAULT 0,  -- receives the organization-wide monthly report
  alerts           TINYINT(1)   NOT NULL DEFAULT 0,  -- receives "no celebration owner" and delivery-failure alerts
  entity_access    ENUM('none','view','edit') NOT NULL DEFAULT 'none',  -- business entities (executives and administrators only)
  is_active        TINYINT(1)   NOT NULL DEFAULT 1,
  session_version  INT UNSIGNED NOT NULL DEFAULT 1,
  last_login_at    DATETIME NULL,
  created_at       DATETIME NOT NULL,
  updated_at       DATETIME NOT NULL,
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_google (google_sub),
  UNIQUE KEY uq_users_employee (employee_id),
  CONSTRAINT fk_users_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Extra visibility for managers: everyone at a property, or employed by an entity.
CREATE TABLE IF NOT EXISTS user_scopes (
  user_id   INT UNSIGNED NOT NULL,
  scope     ENUM('property','entity') NOT NULL,
  scope_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, scope, scope_id),
  CONSTRAINT fk_scopes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Invitation and password-reset links (only a hash of the token is stored).
CREATE TABLE IF NOT EXISTS user_tokens (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NOT NULL,
  purpose     ENUM('invite','reset') NOT NULL,
  token_hash  CHAR(64) NOT NULL,
  expires_at  DATETIME NOT NULL,
  used_at     DATETIME NULL,
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_tokens_hash (token_hash),
  CONSTRAINT fk_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- celebrations & notifications

-- Optional follow-through tracking. Email delivery is never treated as proof of a celebration.
CREATE TABLE IF NOT EXISTS celebration_status (
  employee_id  INT UNSIGNED NOT NULL,
  type         ENUM('birthday','anniversary') NOT NULL,
  date         DATE NOT NULL,
  status       ENUM('planned','completed','skipped') NOT NULL,
  note         VARCHAR(255) NULL,
  updated_by   INT UNSIGNED NULL,
  updated_at   DATETIME NOT NULL,
  PRIMARY KEY (employee_id, type, date),
  CONSTRAINT fk_cs_employee FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outbox. idem_key makes every notification unique, so a job that runs twice can't send twice.
CREATE TABLE IF NOT EXISTS notifications (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind                  VARCHAR(32)  NOT NULL,      -- monthly, org_report, advance, day_of, owner_missing, failure_alert, account, test
  idem_key              VARCHAR(190) NOT NULL,
  mode                  ENUM('test','live','system') NOT NULL,
  to_email              VARCHAR(190) NULL,          -- where it is actually delivered (NULL = held, not delivered)
  to_name               VARCHAR(160) NULL,
  intended_email        VARCHAR(190) NULL,          -- who it is for (in test mode: who it would have gone to)
  intended_name         VARCHAR(160) NULL,
  recipient_employee_id INT UNSIGNED NULL,
  subject               VARCHAR(255) NOT NULL,
  body_html             MEDIUMTEXT NOT NULL,
  body_text             MEDIUMTEXT NOT NULL,
  status                ENUM('pending','sent','failed','held','cancelled') NOT NULL DEFAULT 'pending',
  attempts              TINYINT UNSIGNED NOT NULL DEFAULT 0,
  send_after            DATETIME NOT NULL,
  sent_at               DATETIME NULL,
  last_error            VARCHAR(500) NULL,
  alerted_at            DATETIME NULL,              -- administrators told about a persistent failure
  event_date            DATE NULL,
  created_at            DATETIME NOT NULL,
  UNIQUE KEY uq_notifications_idem (idem_key),
  KEY ix_notifications_due (status, send_after),
  KEY ix_notifications_created (created_at),
  KEY ix_notifications_kind (kind, event_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which celebrations each notification covered (drives "notification status" on the dashboard).
CREATE TABLE IF NOT EXISTS notification_items (
  notification_id  BIGINT UNSIGNED NOT NULL,
  employee_id      INT UNSIGNED NOT NULL,
  type             ENUM('birthday','anniversary') NOT NULL,
  date             DATE NOT NULL,
  PRIMARY KEY (notification_id, employee_id, type, date),
  KEY ix_ni_event (employee_id, type, date),
  CONSTRAINT fk_ni_notification FOREIGN KEY (notification_id) REFERENCES notifications (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per job per day per mode: the daily evaluation claims its row before doing anything.
CREATE TABLE IF NOT EXISTS job_runs (
  job          VARCHAR(40) NOT NULL,
  run_date     DATE NOT NULL,
  mode         VARCHAR(10) NOT NULL,
  started_at   DATETIME NOT NULL,
  finished_at  DATETIME NULL,
  result       TEXT NULL,
  PRIMARY KEY (job, run_date, mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- imports

-- A spreadsheet import. The uploaded file is never kept; its parsed rows are erased as soon as the
-- import is applied or discarded (unreviewed previews after Settings → import_retention_days).
-- The summary (counts only) stays for history.
CREATE TABLE IF NOT EXISTS imports (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NULL,
  file_name    VARCHAR(190) NOT NULL,
  file_hash    CHAR(64) NOT NULL,
  sheets       TEXT NULL,                 -- JSON: sheet names in the workbook
  sheet        VARCHAR(120) NULL,
  rows_json    LONGTEXT NULL,             -- parsed rows (erased on apply/discard)
  columns_json TEXT NULL,                 -- detected header → field mapping
  decisions    MEDIUMTEXT NULL,           -- JSON: value mappings and per-row choices
  status       ENUM('preview','applied','discarded') NOT NULL DEFAULT 'preview',
  summary      TEXT NULL,                 -- JSON counts (kept)
  created_at   DATETIME NOT NULL,
  applied_at   DATETIME NULL,
  applied_by   INT UNSIGNED NULL,
  KEY ix_imports_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- security & housekeeping

CREATE TABLE IF NOT EXISTS audit_log (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id       INT UNSIGNED NULL,
  actor         VARCHAR(190) NOT NULL,
  action        VARCHAR(64)  NOT NULL,
  subject_type  VARCHAR(32)  NULL,
  subject_id    INT UNSIGNED NULL,
  summary       VARCHAR(255) NOT NULL,
  details       MEDIUMTEXT NULL,
  ip            VARCHAR(45) NULL,
  created_at    DATETIME NOT NULL,
  KEY ix_audit_subject (subject_type, subject_id),
  KEY ix_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bucket      VARCHAR(190) NOT NULL,
  created_at  DATETIME NOT NULL,
  KEY ix_rate_bucket (bucket, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
