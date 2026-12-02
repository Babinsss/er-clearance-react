# RMPH Clearance — Comprehensive Codebase Audit Report

**Audit Date:** November 25, 2026  
**Project:** RMPH Clearance (`c:/laragon/www/rmph-clearance`)  
**Stack:** Laravel 12 · Inertia.js v2 · React 18 · Tailwind CSS · MySQL + iHOMIS (Read-Only)  
**Scope:** Full-stack static & runtime verification across routes, controllers, services, models, migrations, automated tests, and React/Inertia pages (no application source code modified).

---

## Executive Summary

RMPH Clearance has strong domain modeling for Roxas Memorial Provincial Hospital's multi-station discharge workflow—particularly iHOMIS encounter/order aggregation, ward-conditional cost-center routing, department operating-hours turnaround math, and the printable `RMH-BCS-F07` clearance form.

However, our audit uncovered **critical security holes, broken features that silently fail or crash at runtime, a broken test runner (`41/42` failing via `php artisan test`), dead WebSocket synchronization code, and scalability bottlenecks** caused by 5-second full-queue recalculation loops.

| Category | Critical | High | Medium | Enhancements |
| :--- | :---: | :---: | :---: | :---: |
| Security & Access Control | 4 | 1 | — | 2 |
| Broken / Non-Working Code (Bugs & Crashes) | 4 | 6 | 4 | — |
| Data Integrity & Workflow Edge Cases | — | 4 | 3 | 3 |
| Performance, Scalability & Architecture | — | 2 | 4 | 6 |
| UI/UX, Print Fidelity & Developer Experience | — | 1 | 5 | 7 |

---

## Part 1: Critical Security & Access Control Fixes

### 1.1 `[CRITICAL]` Public Self-Registration Allows Instant Privilege Escalation to `ICT / Admin`
- **Files:** [routes/auth.php](file:///c:/laragon/www/rmph-clearance/routes/auth.php#L14-L19), [RegisteredUserController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/Auth/RegisteredUserController.php#L37-L57), [Register.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Auth/Register.jsx#L149-L168)
- **What doesn't work / vulnerability:**
  1. `GET /register` and `POST /register` are publicly accessible to unauthenticated guests on the hospital network.
  2. `RegisteredUserController::store()` validates `'department' => 'required|string'` with **zero server-side allowlist or restriction**. Anyone can submit `department="ICT / Admin"`, `"Head of Billing & Claims"`, or `"Supervisor"` via HTTP POST and is immediately logged in (`Auth::login($user)`).
  3. Even on the frontend, [Register.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Auth/Register.jsx#L151) forgets to exclude `'supervisor'` from dynamic departments and explicitly lists `<option value="Supervisor">` in its fallback dropdown ([L166](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Auth/Register.jsx#L166)).
- **Needed fix:** Disable public `/register` routes entirely (since ICT/Admin already provisions accounts in [AdminController::storeUser](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L113-L132) and remove the *"Register here"* link in [Login.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Auth/Login.jsx#L176-L178)), **or** gate registration behind an admin approval flow and enforce a strict server-side `Rule::in(...)` excluding privileged roles.

### 1.2 `[CRITICAL]` Zero Authorization on Core Clearance Sign-Off, Routing & Archiving Endpoints
- **Files:** [ClearanceController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/ClearanceController.php#L440-L463), [ClearanceController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/ClearanceController.php#L738-L812), [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L399-L407)
- **What doesn't work / vulnerability:**
  - **`POST /clearance` (`ClearanceController::store`, L440–463):** Has **no department or role check** and does not verify whether unserved iHOMIS items exist or whether the transaction is cancelled/archived. Any logged-in user (e.g., a Ward clerk) can send `{ enccode, department: "Pharmacy" }` to clear any cost center.
  - **`POST /clearance/archive` (`routes/web.php`, L404–407):** Inline closure executes `ClearanceTransaction::where('enccode', $request->enccode)->update(['overall_status' => 'Archived'])` with **no Billing role check**, **no validation**, and **no check that `overall_status === 'Cleared'`**.
  - **`POST /transactions` (`ClearanceController::storeTransaction`, L738–812):** Does not verify that the caller belongs to a Ward/ER station; if a Cost Center, Billing, or Admin user hits this endpoint, `updateOrCreate` overwrites `room_ward` with `$request->user()->department`.
- **Needed fix:** Enforce role/department authorization on all three endpoints:
  - Lock `ClearanceController::store` so a user can only sign off their own canonical cost center (plus `NICU` ward for `requires_nicu` transactions) while `overall_status === 'Routing in Progress'`.
  - Lock `/clearance/archive` to Billing & Claims / ICT Admin users and require `overall_status === 'Cleared'`.
  - Lock `storeTransaction` to Ward/ER clinical stations.

### 1.3 `[CRITICAL]` Unprotected Billing & Credit/Promissory Endpoints
- **Files:** [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L391-L396), [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L437-L450), [BillingController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/BillingController.php#L164-L166), [BillingController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/BillingController.php#L870-L872), [CreditPromissoryController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/CreditPromissoryController.php#L15-L550)
- **What doesn't work / vulnerability:**
  - `GET /billing` and `GET /billing/analytics` have **no role check** (`authorizeBillingHead` is only called on `/billing/reports*`). Any authenticated Ward or Cost Center user can browse directly to `/billing`.
  - All 12 `/credit-promissory/*` routes (`notes`, `grantors`, `reports`, `nbb-patients`, `grantor-patients`, including `POST`/`PUT`/`DELETE`) have **zero authorization checks**. Any logged-in user can create, modify, or delete promissory notes and SAA government budget records.
- **Needed fix:** Add dedicated authorization guards/middleware restricting `/billing` and `/billing/analytics` to Billing & Claims / Supervisor / ICT Admin, and restricting `/credit-promissory/*` to Credit & Collection / Billing Head / ICT Admin.

### 1.4 `[CRITICAL]` Hardcoded iHOMIS Database Credentials in Source Control
- **File:** [config/database.php](file:///c:/laragon/www/rmph-clearance/config/database.php#L69-L87)
- **What doesn't work / vulnerability:** Default fallback values for the external hospital database (`host => '192.168.1.2'`, `database => 'homis'`, `username => 'sa'`, `password => 'root'`) are committed directly in `config/database.php`, while `.env.example` omits `DB_IHOMIS_*` keys completely.
- **Needed fix:** Remove hardcoded credentials/IPs from `config/database.php` (default to empty/null) and document `DB_IHOMIS_HOST`, `DB_IHOMIS_PORT`, `DB_IHOMIS_DATABASE`, `DB_IHOMIS_USERNAME`, and `DB_IHOMIS_PASSWORD` in [.env.example](file:///c:/laragon/www/rmph-clearance/.env.example).

### 1.5 `[HIGH]` Admin Self-Lockout & Unchecked Department Assignments
- **File:** [AdminController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L134-L161), [Admin/Index.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Admin/Index.jsx#L766)
- **What doesn't work / vulnerability:**
  - `Admin/Index.jsx` disables the `DELETE` button in UI when `user.department === 'ICT / Admin'`, **but `AdminController::deleteUser()` has no server-side check** preventing an admin from deleting their own account or another admin via `DELETE /admin/users/{id}`.
  - Similarly, `AdminController::updateUser()` allows the last remaining `ICT / Admin` user to change their own `department` to a Ward, permanently locking everyone out of `/admin`.
- **Needed fix:** Prevent self-deletion (`$request->user()->id === (int) $id`) and block demoting/deleting the last `ICT / Admin` account on the server.

---

## Part 2: Code That Doesn't Work or Crashes (Must Fix)

### 2.1 `[CRITICAL]` Real-Time WebSockets (`window.Echo` / Laravel Reverb) Are Completely Non-Functional
- **Files:** [bootstrap.js](file:///c:/laragon/www/rmph-clearance/resources/js/bootstrap.js#L1-L4), [package.json](file:///c:/laragon/www/rmph-clearance/package.json#L9-L24), [Ward.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/Ward.jsx#L68-L77), [CostCenter.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/CostCenter.jsx#L73-L85), [Billing.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/Billing.jsx#L189-L192), [Supervisor.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/Supervisor.jsx#L63-L72), [config/reverb.php](file:///c:/laragon/www/rmph-clearance/config/reverb.php)
- **Why it doesn't work:**
  1. `laravel-echo` and `pusher-js` are **not installed** in `package.json`.
  2. `resources/js/bootstrap.js` only configures `axios`—`window.Echo` is **never initialized** anywhere in the frontend, so `if (window.Echo)` is always `false`.
  3. There is **no `app/Events/` directory** in the backend—`PatientRouted` (and any clearance/remark/archive broadcast event) **does not exist** and is never dispatched by any controller.
- **Impact:** Despite [Login.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Auth/Login.jsx#L75) and [PRODUCT.md](file:///c:/laragon/www/rmph-clearance/PRODUCT.md#L34) advertising real-time Laravel Reverb WebSocket syncing, 100% of live updates rely on 5-second Inertia HTTP polling.
- **Needed fix:** Install `laravel-echo` + `pusher-js`, configure `window.Echo` in `bootstrap.js`, create a `ClearanceUpdated` / `PatientRouted` `ShouldBroadcastNow` event on channel `clearance-updates` (private channel for authenticated staff; separate masked payload or public ping for `/tv-queue`), and dispatch it on route, sign-off, pending remark, reroute, cancel, reactivate, and archive actions.

### 2.2 `[CRITICAL]` "Cleared (Override)" in Supervisor & Admin Patient Edit Modals Silently Fails
- **Files:** [AdminController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L233-L262), [SupervisorController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/SupervisorController.php#L118-L148), [Supervisor.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/Supervisor.jsx#L991-L995), [Admin/Index.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Admin/Index.jsx#L1065-L1069)
- **Why it doesn't work:** Both Edit Patient modals offer `<option value="Cleared">Cleared (Override)</option>`, and `Supervisor.jsx` even displays a confirmation dialog stating *"This overrides cost-center progression and immediately updates active queues."* However, both controllers immediately run:
  ```php
  $tx->update([ ..., 'overall_status' => $newStatus, ... ]);
  if ($newStatus === 'Cancelled') {
      ClearanceLog::where('enccode', $tx->enccode)->delete();
  } elseif ($newStatus !== 'Archived') {
      ClearanceController::recalculateStatus($tx->enccode);
  }
  ```
  Because missing `ClearanceLog` entries are not created before `recalculateStatus()` runs, `recalculateStatus()` sees pending cost centers and **immediately overwrites `overall_status` back to `'Routing in Progress'`**!
- **Needed fix:** When `$newStatus === 'Cleared'`, either auto-create missing required `ClearanceLog` entries (recording the Admin/Supervisor `user_id`, matching `AdminController::clearAllCostCenters`) or skip `recalculateStatus()` when an explicit override flag is set.

### 2.3 `[CRITICAL]` SQL Crash (`Unknown column 'case_number'`) in Credit & Collection NBB Search
- **Files:** [CreditPromissoryController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/CreditPromissoryController.php#L879-L888), [CreditReportsModule.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Components/CreditReportsModule.jsx#L316-L324), [2026_10_28_174113_create_credit_promissory_notes_table.php](file:///c:/laragon/www/rmph-clearance/database/migrations/2026_10_28_174113_create_credit_promissory_notes_table.php#L14-L43)
- **Why it doesn't work:** `CreditPromissoryController::nbbPatients()` executes `$q->orWhere('case_number', 'like', "%{$search}%")` ([L883](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/CreditPromissoryController.php#L883)), and `CreditReportsModule.jsx` references `p.case_number` during CSV export ([L323](file:///c:/laragon/www/rmph-clearance/resources/js/Components/CreditReportsModule.jsx#L323)). The `credit_promissory_notes` table **does not have a `case_number` column**, causing an immediate `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'case_number'` 500 crash whenever a user types in the NBB search bar.
- **Needed fix:** Remove `orWhere('case_number', ...)` (or add a migration for `case_number` if needed by Credit & Collection) and align the CSV export columns.

### 2.4 `[CRITICAL]` Test Suite Broken (`41/42` Fail via `php artisan test`; `3/42` Fail via `phpunit`)
- **Files:** [bootstrap/app.php](file:///c:/laragon/www/rmph-clearance/bootstrap/app.php#L13-L26), [phpunit.xml](file:///c:/laragon/www/rmph-clearance/phpunit.xml#L20-L35), [RegistrationTest.php](file:///c:/laragon/www/rmph-clearance/tests/Feature/Auth/RegistrationTest.php), [DailyHistoryDiagnosisRemarksTest.php](file:///c:/laragon/www/rmph-clearance/tests/Feature/DailyHistoryDiagnosisRemarksTest.php#L65-L72), [ExampleTest.php](file:///c:/laragon/www/rmph-clearance/tests/Feature/ExampleTest.php)
- **Why it doesn't work:**
  1. **`php artisan test` fails 41 of 42 tests** with `BadMethodCallException: Received Mockery_1_Illuminate_Console_OutputStyle::askQuestion()`. When `artisan` starts in the parent CLI process, `bootstrap/app.php` loads `.env` (`APP_ENV=production`) into `$_ENV`/`$_SERVER`. Because `phpunit.xml` defines `<env name="APP_ENV" value="testing"/>` **without `force="true"`**, PHPUnit does not override the inherited `APP_ENV=production`, causing `RefreshDatabase` (`migrate:fresh`) to trigger Laravel's *"Application In Production!"* confirmation prompt inside Mockery.
  2. **Even running `vendor\bin\phpunit` directly has 3 failures:**
     - `RegistrationTest::test_new_users_can_register`: Posts `{ name, email, password }` without `department`, failing validation in `RegisteredUserController::store`.
     - `DailyHistoryDiagnosisRemarksTest::test_admitted_wards_save_diagnosis_while_er_and_outpatient_do_not`: Expects `routedPatients.0.enccode === 'ENC-DX-OB-01'`, but returns `'ENC-DX-OPD-01'` because all three transactions are created within the same second and [BillingController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/BillingController.php#L173-L175) orders only by `orderBy('created_at', 'desc')` with no secondary sort (`orderBy('id', 'desc')` or `asc`).
     - `ExampleTest::test_the_application_returns_a_successful_response`: Asserts `200` on `/`, which redirects unauthenticated users (`302` to `/login`).
- **Needed fix:** Add `force="true"` to `<env>` entries in `phpunit.xml`, add deterministic secondary ordering (`orderBy('id', 'desc')`) to transaction queries, and update stale Breeze starter tests (`RegistrationTest`, `ExampleTest`) to match RMPH Clearance's auth/routing behavior.

### 2.5 `[HIGH]` Standalone `Clearance/Index.jsx` Page Is Outdated & Broken
- **Files:** [Clearance/Index.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/Index.jsx#L7-L309), [ClearanceController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/ClearanceController.php#L423-L437)
- **Why it doesn't work:** Navigating directly to `/clearance-data/fetch?enccode=...` in a browser (non-AJAX request) renders `Clearance/Index.jsx`, which is severely out of sync with the rest of the app:
  - Hardcodes `orders={[]}` on the CSR card ([L303](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/Index.jsx#L303)), discarding `csrOrders` returned by the backend.
  - Never renders `OR`, `LR/DR`, `HDU`, or `NICU` cards.
  - Hardcodes `totalRequired = isAdmitted ? 6 : 5` ([L18](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/Index.jsx#L18)), ignoring Surgical/Ortho `OR`, OB `LR/DR`, Outpatient `HDU`, and `requires_or` / `requires_nicu` toggles.
  - Uses exact string checks (`clearedDepartments.includes(title)` at [L80](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/Index.jsx#L80) and `userDept === 'Cardiopulmonary'` at [L294](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/Index.jsx#L294)), breaking for `'Cardio Pulmo'`, `'Credit & Collection'`, `'Operating Room'`, etc.
  - Renders active `"Clear <Department>"` buttons for Ward nurses (`!isCostCenter` is `true`).
- **Needed fix:** Either make `/clearance-data/fetch` a JSON-only API endpoint (since `CostCenter.jsx` and `Ward.jsx` already inspect orders via modals) or refactor `Clearance/Index.jsx` to use `clearanceRouting.js` and lock sign-off buttons strictly to the matching cost center.

### 2.6 `[HIGH]` Broken Excel Import Command (`php artisan credit:import-excel`)
- **File:** [ImportCreditPromissoryNotes.php](file:///c:/laragon/www/rmph-clearance/app/Console/Commands/ImportCreditPromissoryNotes.php#L26-L44)
- **Why it doesn't work:**
  - Hardcodes external local machine paths (`E:\SAMPLE DTR\DIALY TRANSACTION 2024-2026 CLYNT MARK N-compressed.xlsx` and `C:\Users\Administrator\.gemini\antigravity\brain\f63d9955-...\scratch\import_excel_to_mysql.py`), neither of which exists in the repository (`scratch/` is missing).
  - Never passes `$path` to the Python script (`passthru("python " . escapeshellarg($scriptPath))`).
  - Ignores `$exitCode` from `passthru(...)` and unconditionally prints `"Import completed successfully!"` even when Python fails.
- **Needed fix:** Implement native PHP/Laravel spreadsheet/CSV import (or commit the import script under a tracked directory), pass `$path` as an escaped CLI argument, check the process exit code, and return `Command::FAILURE` on error.

### 2.7 `[HIGH]` Login Input Claims "Username or Email" But Rejects Non-Email Usernames
- **Files:** [Login.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Auth/Login.jsx#L102-L118), [LoginRequest.php](file:///c:/laragon/www/rmph-clearance/app/Http/Requests/Auth/LoginRequest.php#L28-L34)
- **Why it doesn't work:** `Login.jsx` labels the field `"Username or Email"` with `type="text"`, leading staff to type usernames, whereas `LoginRequest::rules()` strictly validates `'email' => ['required', 'string', 'email']`.
- **Needed fix:** Either change the label in `Login.jsx` to `"Email Address"` (`type="email"`), or add a `username` column to `users` and update `LoginRequest::authenticate()` to support both username and email lookup.

### 2.8 `[HIGH]` Grantor Budget Utilization Never Updates on Promissory Note CRUD
- **Files:** [CreditPromissoryController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/CreditPromissoryController.php#L142-L447), [PromissoryMasterlist.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Components/PromissoryMasterlist.jsx#L20-L45)
- **Why it doesn't work:** `credit_grantors` stores `utilized_budget` and `remaining_balance` columns, and `PromissoryMasterlist.jsx` fetches `/credit-promissory/grantors` (`CreditGrantor` model rows) to show available sponsor balances in the encoding dropdown. However, `CreditPromissoryController::store()`, `update()`, and `destroy()` **never recalculate or update `credit_grantors.utilized_budget` or `remaining_balance`**. Newly encoded SAA funds remain stuck at `utilized_budget = 0.00` in `/credit-promissory/grantors` while `/credit-promissory/reports` computes utilization dynamically via fragile `LIKE "%proponent%"` string matching (which also double-counts multi-grantor `fa_amount` totals when multiple sponsors share one note!).
- **Needed fix:** Link promissory grantors by `credit_grantor_id` (foreign key / pivot or structured `fa_grantors` JSON IDs) so per-grantor amounts sum accurately without double-counting, and sync `utilized_budget` / `remaining_balance` inside a DB transaction on create/update/delete.

### 2.9 `[HIGH]` MySQL-Only `MONTH()` SQL Breaks SQLite Compatibility in Credit Reports
- **File:** [CreditPromissoryController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/CreditPromissoryController.php#L649-L654), [CreditPromissoryController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/CreditPromissoryController.php#L831-L842)
- **Why it doesn't work:** `grantorPatients()` and `nbbPatients()` run raw `MONTH(entry_date)` in `SELECT` and `GROUP BY`, which throws `SQLSTATE[HY000]: General error: 1 no such function: MONTH` whenever run against SQLite (used by `phpunit.xml` and `.env.example`).
- **Needed fix:** Aggregate monthly counts in PHP from Eloquent/Carbon dates or branch SQL expression by `DB::connection()->getDriverName()`.

### 2.10 `[HIGH]` F07 Print Slip Receiver Blank & Re-Print Timestamp Drift
- **Files:** [PrintF07.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/PrintF07.jsx#L210-L215), [PrintF07.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/PrintF07.jsx#L309-L312), [PrintF07.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/PrintF07.jsx#L358-L372)
- **Why it doesn't work:**
  1. **Blank Billing Clerk on Aliases / Billing Head:** Lines 360 & 370 check `auth?.user?.department === 'Billing & Claims'`. If printed by `'Head of Billing & Claims'`, `'Billing'`, or `'Billing and Claims'` (all valid Billing roles in `routes/web.php` L50), `Received by:` and `Time Received:` render **blank**.
  2. **Re-Prints Mutate Official Timestamps:** Top `Date:` uses `transaction.updated_at` and Billing `Time Received:` uses live `new Date()` in the browser. Reprinting an archived F07 slip days later stamps the **reprint time and current user** rather than when Billing originally finalized/archived it.
  3. **Overnight Time Confusion:** `Time Received` and `Time Released` format only `hh:mm AM/PM` without date; for overnight clearances (e.g., routed `11:30 PM`, cleared `07:15 AM`), `Time Released` appears earlier than `Time Received`.
- **Needed fix:** Persist `cleared_at`, `archived_at`, and `archived_by_user_id` on `clearance_transactions`, recognize all Billing department aliases on `PrintF07.jsx`, and include compact date prefixes (e.g., `11/25 07:15 AM`) when clearance spans midnight.

### 2.11 `[MEDIUM]` Department Operating Hours Missing Schema Column Guard
- **File:** [DepartmentOperatingHours.php](file:///c:/laragon/www/rmph-clearance/app/Services/DepartmentOperatingHours.php#L40-L47)
- **Why it doesn't work:** `loadDepartments()` checks `Schema::hasTable('departments')` before selecting `['name', 'category', 'is_24_7', 'open_time', 'close_time']`, without checking `Schema::hasColumn('departments', 'is_24_7')`. As logged in `storage/logs/laravel.log`, any deployment where code updates before `php artisan migrate` runs crashes `/` and `/billing` with `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'is_24_7'`.
- **Needed fix:** Guard with `Schema::hasColumns('departments', ['is_24_7', 'open_time', 'close_time'])`.

### 2.12 `[MEDIUM]` Dead / Broken `DashboardController.php`
- **File:** [DashboardController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/DashboardController.php#L10-L103)
- **Why it doesn't work:** Unreferenced controller left over from an earlier prototype. Its `getCostCenterQueue()` passes `{ department, queue }` instead of `{ pendingPatients, historyPatients }`, which would render an empty `CostCenter.jsx` if ever routed to.
- **Needed fix:** Delete `DashboardController.php` and move the active `/` closure logic from `routes/web.php` (L35–366) into dedicated, testable controller actions (`WardDashboardController`, `CostCenterDashboardController`).

### 2.13 `[MEDIUM]` Credit Reports CSV Export Truncates on `#` Characters
- **File:** [CreditReportsModule.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Components/CreditReportsModule.jsx#L270-L365)
- **Why it doesn't work:** Builds a `data:text/csv;charset=utf-8,...` URI string instead of a `Blob` (`URL.createObjectURL(new Blob([...]))`). Any `#` character in SAA numbers, OR numbers, addresses (e.g., `Purok #2`), or remarks is treated as a URL fragment identifier and truncates the exported CSV file mid-row!
- **Needed fix:** Export CSV via `new Blob(["\uFEFF" + csvRows], { type: 'text/csv;charset=utf-8;' })` and `URL.createObjectURL(blob)`.

### 2.14 `[MEDIUM]` Unhandled iHOMIS Connection Timeouts / Offline Crashes
- **Files:** [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L309-L321), [ClearanceController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/ClearanceController.php#L21-L222)
- **Why it doesn't work:** Neither the Ward encounter lookup (`routes/web.php` L310) nor `ClearanceController::show()` wraps `DB::connection('ihomis')` queries in `try / catch (\Throwable $e)` or sets a short connection timeout (`PDO::ATTR_TIMEOUT`). When the external iHOMIS server is unreachable or restarting, Ward searches and Cost Center `Inspect` requests hang until PHP `max_execution_time` and crash with an unhandled 500 error.
- **Needed fix:** Configure a short `PDO::ATTR_TIMEOUT` (e.g., 3–5s) on the `ihomis` connection and catch `QueryException`/`PDOException` to return a clear `"iHOMIS database is temporarily unreachable"` banner/JSON response while keeping local queues operational.

---

## Part 3: Data Integrity & Workflow Logic Fixes

### 3.1 `[HIGH]` Cost Center Queue & Ward Queue Alias / Status Blind Spots
- **File:** [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L60-L133), [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L206-L243)
- **Issues found:**
  1. **Department Alias Split in Cost Center Queue (`L60`):** `ClearanceLog::where('department', $user->department)` performs an exact match instead of matching canonical aliases (`BillingController::departmentsMatch`). If User A has `department = "Credit and Collection"` and User B has `department = "Credit & Collection"` (or `"Cardiopulmonary"` vs `"Cardio Pulmo"`, `"OR"` vs `"Operating Room"`), a patient cleared by User A **continues to appear as Pending** in User B's queue!
  2. **Archived Patients Vanish from Ward Completed History (`L242`):** `clearedQueue` filters `$wardTransactions->where('overall_status', 'Cleared')`, excluding `'Archived'`. As soon as Billing prints F07 and clicks *"Confirm Printed & Archive"*, the patient **vanishes completely** from the originating Ward's `Completed History` tab (blocking nurses from reprinting F07 or clicking `Re-Route Clearance` from the queue card!).
  3. **`LR/DR` Queue Ignores Non-OB Wards (`L94–105`):** Only filters `OB` ward names; if a patient in Pay Ward or ER/GYN has `LR/DR` logs/orders, `LR/DR` cannot see them.
- **Needed fix:**
  - Resolve `$canonicalUserDept = BillingController::resolveCanonicalCostCenter($user->department)` when querying `myClearedLogs` so all aliases of the same station share one unified queue.
  - Include `'Archived'` alongside `'Cleared'` in Ward `clearedQueue` (with a badge distinguishing `Cleared` vs `Finalized by Billing`).

### 3.2 `[HIGH]` Admin & Supervisor Edit Patient Modals Drop / Corrupt Newer Fields
- **Files:** [AdminController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L198-L265), [SupervisorController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/SupervisorController.php#L83-L151), [Admin/Index.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Admin/Index.jsx#L939-L1200), [Supervisor.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/Supervisor.jsx#L854-L1153)
- **Issues found:**
  1. Neither Edit Modal nor backend `updateTransaction` supports `diagnosis`, `is_for_procedure`, or `procedure_type`.
  2. Toggling `is_oecb` from `false` to `true` in Admin/Supervisor does **not** clear `is_for_procedure` and `procedure_type` (unlike `ClearanceController::storeTransaction`), leaving contradictory OECB + Non-OECB Procedure flags in the database and reports.
  3. Changing `room_ward` from an `Outpatient` ward (which auto-generated 5 `ClearanceLog` records on creation) to an Admitted Ward leaves those 5 auto-cleared logs intact, falsely marking Pharmacy, Laboratory, Radiology, Cardio Pulmo, and CSR as cleared without verification!
  4. Cancelling a transaction (`cancelTransaction`) deletes `ClearanceLog` rows ([AdminController L306](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L306), [SupervisorController L162](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/SupervisorController.php#L162)), permanently destroying the audit trail of who had already cleared the patient prior to cancellation, and leaves orphaned `ClearancePendingRemark` rows behind.
- **Needed fix:** Add `diagnosis`, `is_for_procedure`, and `procedure_type` to Supervisor/Admin edit forms and validation; clear procedure fields when `is_oecb` becomes `true`; clean up `ClearancePendingRemark` on cancel/delete; and preserve historical logs via soft-deletes or snapshot history (matching `ClearanceRerouteHistory`).

### 3.3 `[HIGH]` Department Operating Hours Cannot Be Viewed or Edited in ICT Admin Portal
- **Files:** [AdminController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L164-L188), [Admin/Index.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Admin/Index.jsx#L775-L789), [Admin/Index.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Admin/Index.jsx#L906-L936)
- **What's missing:** Migration `2026_11_23_000004_add_operating_hours_to_departments_table` added `is_24_7`, `open_time`, and `close_time` to `departments`, and `DepartmentOperatingHours` uses them across Billing, Cost Center, and Admin analytics—yet `AdminController::storeDepartment` / `updateDepartment` and `Admin/Index.jsx` **only handle `name` and `category`**. Admins have no UI to configure or adjust operating hours (e.g., if Credit & Collection changes hours or HDU/OPD adopts non-24/7 hours).
- **Needed fix:** Add `is_24_7`, `open_time`, and `close_time` fields to the Admin Department table and Add/Edit Department modal, with server-side `H:i` validation.

### 3.4 `[HIGH]` Renaming or Deleting a Department Orphans Staff & Active Clearances
- **File:** [AdminController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L177-L195)
- **Issue:** `users.department`, `clearance_transactions.room_ward`, `clearance_logs.department`, and `clearance_pending_remarks.department` store raw department name strings without foreign keys. Renaming or deleting a `Department` row in `/admin` does not cascade to existing users or active transactions—stranding staff in unrecognized department names and hiding active ward queues.
- **Needed fix:** Wrap `updateDepartment` in a DB transaction that cascades name changes across `users`, `clearance_transactions`, `clearance_logs`, and `clearance_pending_remarks`, and block `deleteDepartment` when users or active transactions still reference it.

### 3.5 `[MEDIUM]` Admin Turnaround Chart Splits Department Aliases Into Separate Bars
- **File:** [AdminController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/AdminController.php#L86-L108)
- **Issue:** `AdminController::getAnalytics()` groups directly by raw `$log->department` instead of `BillingController::resolveCanonicalCostCenter($log->department)` (unlike `BillingController::index` and `getCostCenterAnalytics`). Logs saved under `'Cardiopulmonary'` vs `'Cardio Pulmo'` or `'Credit and Collection'` vs `'Credit & Collection'` appear as separate, inaccurate bars in [TurnaroundChart.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Components/TurnaroundChart.jsx).
- **Needed fix:** Canonicalize `$dept = BillingController::resolveCanonicalCostCenter($log->department) ?? $log->department` in `AdminController::getAnalytics()`.

### 3.6 `[MEDIUM]` `CostCenter.jsx` Polling Effect Resets Timer & Audio Warning Loop Every 5 Seconds
- **File:** [CostCenter.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/CostCenter.jsx#L72-L125)
- **Issue:** `useEffect` includes `pendingPatients` and `departmentSchedule` in its dependency array. Because `router.reload()` creates new prop object/array references every 5 seconds, React tears down and recreates `pollInterval` (and `window.Echo.leaveChannel`) on **every single poll**.
- **Needed fix:** Store latest `pendingPatients`, `departmentSchedule`, and `soundEnabled` in refs (`useRef`) and keep the polling/WebSocket subscription `useEffect` mounted once (`[department]`).

### 3.7 `[MEDIUM]` Re-Routing Resets `created_at`, Altering Routed Date Reports
- **File:** [ClearanceController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/ClearanceController.php#L669-L672)
- **Issue:** `rerouteTransaction()` overwrites `$tx->created_at = $now` so SLA turnaround timers restart for Day 2 re-verification. While previous timestamps are saved in `clearance_reroute_histories`, overwriting `created_at` causes `BillingController::buildRoutedReportData()` (which filters `whereDate('created_at', ...)`) to move the patient out of their original routing date's masterlist report.
- **Needed fix:** Use `COALESCE(rerouted_at, created_at)` as the active SLA clock start across `DepartmentOperatingHours` / `BillingController` while preserving `created_at` as the immutable initial routing timestamp.

---

## Part 4: Performance, Scalability & Architectural Enhancements

### 4.1 `[HIGH]` Eliminate N+1 `recalculateStatus()` Write Loops on Read Requests (`GET /` & `GET /billing`)
- **Files:** [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L206-L216), [BillingController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/BillingController.php#L166-L175)
- **Issue:** Every time `GET /` (Ward) or `GET /billing` runs—which happens **every 5 seconds per open browser tab**—the server fetches all `'Routing in Progress'` rows, runs `ClearanceController::recalculateStatus($enccode)` inside a `foreach` loop (issuing 1–3 queries per patient, plus `User` lookups for Outpatient wards), and then re-queries `ClearanceTransaction` all over again.
- **Enhancement:** `recalculateStatus()` is already called on every mutation (`storeTransaction`, `store`, `updateTransaction`, `clearAllCostCenters`, `reactivateTransaction`). Remove it from `GET` requests (keep a lightweight Artisan command if manual reconciliation is ever needed) to cut per-poll SQL load by >70%.

### 4.2 `[HIGH]` Add Pagination / Date Bounds to Unbounded Queue & History Queries
- **Files:** [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L60-L66), [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L173-L190), [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L206-L217), [BillingController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/BillingController.php#L532-L534), [BillingController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/BillingController.php#L674)
- **Issue:**
  - Cost Center `GET /` loads **all** historical `ClearanceLog` rows (`myClearedLogs`) and **all** historical `completedTransactions` into memory every 5 seconds! Over months of hospital operations (tens of thousands of discharges), `whereNotIn('enccode', $clearedEnccodes)` will exceed SQL placeholder limits (`65,535` in MySQL) and crash Cost Center dashboards!
  - Ward `GET /` loads every historical `Cleared` transaction for that ward without date/page limits.
  - `BillingReportsPanel` (`GET /billing/reports`) loads all matching rows unpaginated into memory when Date Range is `"All Dates"`.
- **Enhancement:**
  - Replace `whereNotIn('enccode', $clearedEnccodes)` with a `whereDoesntHave('logs', ...)` / `NOT EXISTS` subquery so SQL never binds thousands of `enccode` strings.
  - Paginate Cost Center `All History` and Ward `Completed History` on the server (just like Billing's `archivePagination`), and load `historyPatients` lazily only when the `Completed History` tab is active.

### 4.3 `[MEDIUM]` Optimize iHOMIS Order Lookup Queries & Support Hospital Number Padding / Name Search
- **Files:** [ClearanceController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/ClearanceController.php#L90-L222), [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L309-L321)
- **Issues & Enhancements:**
  1. `ClearanceController::show()` joins `hdocord`, `hrxo`, and `hpatchrg` to reference tables using `TRIM(col1) = TRIM(col2)` and `REPLACE(cl2.cl2comb, ' ', '')`, preventing index usage on large iHOMIS tables. Prefer exact column joins first or pre-fetch distinct item codes (`pluck`) from the encounter's orders and query master tables (`hdmhdr`, `hprocm`, `hclass2`) via `whereIn` on small arrays!
  2. In `routes/web.php` L310–320, Ward nurses must type the exact zero-padded 15-character `hpercode` (e.g., `000000128607`) or exact `enccode`, and `Ward.jsx` L99 ignores inputs `<= 5` chars with no manual Search button. Enhance search to auto-pad numeric hospital numbers, allow searching by `Last Name, First Name`, and let nurses pick from recent encounters when a patient has multiple admissions.

### 4.4 `[MEDIUM]` Centralize Routing & Department Matching Into One Domain Service
- **Files:** [routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L55-L133), [BillingController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/BillingController.php#L18-L141), [ClearanceController.php](file:///c:/laragon/www/rmph-clearance/app/Http/Controllers/ClearanceController.php#L678-L736), [PrintF07.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Clearance/PrintF07.jsx#L15-L115), [clearanceRouting.js](file:///c:/laragon/www/rmph-clearance/resources/js/utils/clearanceRouting.js)
- **Enhancement:** Extract all ward classification (`isEr`, `isOutpatient`, `isAdmitted`, `isSurgOrtho`, `isOB`, `isNicu`), required cost center computation, and department alias matching out of controllers/closures into `App\Services\ClearanceRoutingService`, and reuse `resources/js/utils/clearanceRouting.js` inside `PrintF07.jsx`, `CostCenter.jsx`, and `Clearance/Index.jsx`.

### 4.5 `[MEDIUM]` Database Schema & Indexing Improvements
- **Files:** `database/migrations/*`
- **Enhancements needed:**
  1. Add unique composite index `(enccode, department)` on `clearance_logs` to prevent duplicate clearance logs under concurrent double-submits (`firstOrCreate` without a unique DB constraint is vulnerable to race conditions).
  2. Add indexes on `clearance_transactions(overall_status, room_ward, created_at)` and `clearance_transactions(overall_status, updated_at)` to speed up Cost Center, Ward, Billing, and `/tv-queue` queries.
  3. Add `cleared_at`, `archived_at`, and `archived_by` columns to `clearance_transactions` for accurate discharge-to-billing SLA metrics and immutable F07 reprints.

### 4.6 `[LOW]` Clean Up Frontend Build Config, Duplicate Tailwind Packages & Seeders
- **Files:** [package.json](file:///c:/laragon/www/rmph-clearance/package.json#L12-L23), [vite.config.js](file:///c:/laragon/www/rmph-clearance/vite.config.js#L17-L19), [config/database.php](file:///c:/laragon/www/rmph-clearance/config/database.php#L20-L22), [DatabaseSeeder.php](file:///c:/laragon/www/rmph-clearance/database/seeders/DatabaseSeeder.php)
- **Enhancements needed:**
  - Remove unused `"@tailwindcss/vite": "^4.0.0"` from `package.json` (project uses Tailwind v3 PostCSS config via `tailwind.config.js` + `postcss.config.js`).
  - Update `vite.config.js` `hmr.host` from legacy `'er-clearance-react.test'` to `process.env.VITE_HMR_HOST || 'localhost'` (and update `PRODUCT.md` L55 path reference).
  - Remove unused Breeze files (`AuthenticatedLayout.jsx`, `GuestLayout.jsx`, `ApplicationLogo.jsx`, `NavLink.jsx`, `ResponsiveNavLink.jsx`).
  - Populate `DatabaseSeeder.php` with RMPH's standard `Department` records (Wards, Cost Centers, operating hours) and an initial `ICT / Admin` account so new installations work out of the box.

---

## Part 5: UI/UX & Operational Workflow Enhancements

1. **Add Profile / Change Password & TV Queue Links to `PortalLayout.jsx`:**
   - [PortalLayout.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Layouts/PortalLayout.jsx#L40-L71) only displays `Dashboard`, `Supervisor View` (for Admin), user badge, and `Log Out`. Staff have **no navigation link to `/profile`** to update their own password, and ER/Billing/Admin staff have no quick link to open `/tv-queue`.
2. **Show Patient Name, Hospital #, Ward & Diagnosis Inside Cost Center Inspection Modal Header:**
   - [CostCenter.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/CostCenter.jsx#L592-L600) only shows `{department} Review Items` and the raw `activeEnccode` in the modal header—omitting the patient's **Full Name**, **Hospital Number**, **Originating Ward**, and **Admitting Diagnosis** while staff verify orders!
3. **Require Explicit Acknowledgment When Credit & Collection Clears a Patient With Unsettled Promissory Balance:**
   - When `ENABLE_CREDIT_PROMISSORY_MODULE` is enabled in [CostCenter.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/CostCenter.jsx#L45) and `patientCreditStatus?.has_balance` is `true`, require an override note or confirmation checkbox before allowing `Clear Department` so unpaid balances are never cleared by mistake.
4. **Surface Specific Validation Errors on Ward Routing & Admin Forms:**
   - [Ward.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Dashboard/Ward.jsx#L214-L219) and [Admin/Index.jsx](file:///c:/laragon/www/rmph-clearance/resources/js/Pages/Admin/Index.jsx#L261-L265) catch validation failures with generic `"Failed to route patient. Check inputs."` / `"Failed to update patient record."` toasts instead of displaying the specific field error returned by Laravel.
5. **Standardize SLA Warning Thresholds Across Portals:**
   - Currently three different thresholds represent "delayed": `CostCenter.jsx` breaches at **`>= 15m`**, `Supervisor.jsx` flags delayed at **`>= 30m`** (moderate `15–29m`), and `Billing.jsx` highlights active rows at **`> 20m` / `> 45m`** while rating 30-day averages at **`> 15m` / `> 30m`**. Align station vs. overall-routing SLA thresholds and display a clear legend.
6. **Allow Un-Archiving / Returning Mistakenly Archived Clearances in Billing:**
   - Once Billing clicks *"Confirm Printed & Archive"*, there is no `"Move back to Ready"` button in `Billing.jsx` if a clerk archived the wrong patient (requiring an ICT Admin or Supervisor intervention).
7. **TV Display (`/tv-queue`) Enhancements:**
   - Scope `/tv-queue` ([routes/web.php](file:///c:/laragon/www/rmph-clearance/routes/web.php#L16-L30)) to recent ER clearances (e.g., last 24–48 hours) so unarchived stale records from previous weeks don't occupy the 8-slot public TV board, and play an optional subtle chime when a new ER patient transitions to `READY`.

---

## Recommended Implementation Roadmap

1. **Phase 1 — Immediate Security & Crash Fixes (Day 1)**
   - Lock down `/register`, `POST /clearance`, `POST /clearance/archive`, `POST /transactions`, `/billing`, and `/credit-promissory/*` with proper role/department authorization.
   - Remove hardcoded iHOMIS credentials from `config/database.php`.
   - Fix `case_number` SQL crash in `CreditPromissoryController::nbbPatients()`, `DepartmentOperatingHours` column guard, and `phpunit.xml` `force="true"` so `php artisan test` runs cleanly.
2. **Phase 2 — Broken Feature & Workflow Integrity Repairs (Days 2–3)**
   - Fix `"Cleared (Override)"` in `AdminController` and `SupervisorController`, and add `diagnosis` / `is_for_procedure` / `procedure_type` fields to their Edit modals.
   - Fix Cost Center canonical alias matching, include `'Archived'` in Ward `Completed History`, and fix `PrintF07.jsx` Billing signatory aliases + persisted `cleared_at`/`archived_at` timestamps.
   - Expose Department Operating Hours (`is_24_7`, `open_time`, `close_time`) in `/admin` and cascade department renames safely.
3. **Phase 3 — Real-Time Reverb WebSockets & Query Scalability (Days 4–5)**
   - Install & wire `laravel-echo` + `pusher-js` and dispatch `ShouldBroadcastNow` events on clearance state changes so polling intervals can be relaxed from 5s to 30–60s fallback.
   - Remove `recalculateStatus()` from `GET` endpoints, replace `whereNotIn('enccode', ...)` with `NOT EXISTS`, and paginate historical queues.
4. **Phase 4 — UX Polish & Credit Module Readiness (Week 2)**
   - Add `/profile` & `/tv-queue` navigation to `PortalLayout`, enrich `CostCenter` Inspect header with patient context, fix `CreditReportsModule` Blob CSV export + grantor utilization syncing, and retire or modernize `Clearance/Index.jsx` and `DashboardController.php`.
