# Employee authentication, ownership and access control

Since the `feat/employee-auth` release every request to the staff API
(`/api/v1`) is made by a **signed-in employee**. This replaces the former model
where any computer on the office network was trusted and the Windows user name
was sent in `X-Employee-Name` (that header is now ignored).

Contents:

1. [Overview](#1-overview)
2. [Authentication endpoints](#2-authentication-endpoints)
3. [Employee administration endpoints](#3-employee-administration-endpoints)
4. [Roles and permissions](#4-roles-and-permissions)
5. [Record ownership and the employee filter](#5-record-ownership-and-the-employee-filter)
6. [Audit log](#6-audit-log)
7. [Error codes](#7-error-codes)
8. [Configuration (.env)](#8-configuration-env)
9. [Google Sign-In setup](#9-google-sign-in-setup)
10. [SMTP for password reset](#10-smtp-for-password-reset)
11. [Deployment and migration notes](#11-deployment-and-migration-notes)

---

## 1. Overview

| Topic | Behaviour |
|---|---|
| Tokens | Laravel Sanctum personal access tokens, `Authorization: Bearer <id>\|crm_…`. One token per sign-in / device, expiring after `CRM_TOKEN_TTL_DAYS` (30). Stored hashed in `personal_access_tokens`. |
| Sign-in methods | E-mail + password, or Google (verified on the server). |
| Accounts | Created only by an administrator (`POST /employees`) or the `crm:create-admin` command. **There is no public registration**, and Google sign-in never creates an account. |
| Deactivation | A deactivated employee cannot sign in, and any request with an existing token returns `403 ACCOUNT_DISABLED` and revokes that token. Employees are never deleted, so their history stays attached to their records. |
| Network | The IP allow-list (`CRM_ALLOWED_NETWORKS`) still applies by default. Once sign-in has been tested it can be made optional with `CRM_REQUIRE_ALLOWED_NETWORK=false`. |
| Desktop app | Keeps the token in Windows Credential Manager (`flutter_secure_storage`), restores the session at start-up through `GET /auth/me`, returns to the sign-in page on any `401`, and revokes the token on sign-out. |

## 2. Authentication endpoints

Public routes (no token), rate limited:

| Method | Path | Body | Notes |
|---|---|---|---|
| POST | `/auth/login` | `email`, `password`, `device_name?` | 5 attempts / minute per IP + e-mail, 30 / minute per IP. Returns `{token, token_type, expires_at, employee}`. |
| GET | `/auth/google/config` | – | `{enabled, client_id}` for the desktop app. The client secret is never returned. |
| POST | `/auth/google` | `code`, `code_verifier`, `redirect_uri`, `device_name?` | Desktop loopback flow with PKCE. `redirect_uri` must be `http://127.0.0.1:<port>…` or `http://localhost:<port>…`. Same response as `/auth/login`. |
| POST | `/auth/forgot-password` | `email` | Always answers 200 (no account enumeration). Sends a 6-digit code valid `CRM_RESET_TTL_MINUTES` (15). 3 / minute and 30 / hour per IP. |
| POST | `/auth/reset-password` | `email`, `code`, `password`, `password_confirmation` | 5 wrong codes invalidate it. Success signs the employee out of every device. |

Signed-in routes:

| Method | Path | Notes |
|---|---|---|
| GET | `/auth/me` | Current employee with `role` and `permissions`. |
| POST | `/auth/change-password` | `current_password` (required when a password is already set), `password`, `password_confirmation`. Other devices are signed out. |
| POST | `/auth/logout` | Revokes the current token. |

Password rule: at least 10 characters, with letters and numbers.

Google verification on the server: the authorization code is exchanged at
`oauth2.googleapis.com/token` with the client secret held only in the server
`.env`; the returned ID token is checked through Google's `tokeninfo`
(`aud` = our client id, `iss` = Google, not expired, `email_verified`). The
Google account must match an **existing, active** employee by e-mail (or by a
previously linked Google id, `GOOGLE_ACCOUNT_MISMATCH` otherwise); the first
successful Google sign-in links the Google id to that employee.

## 3. Employee administration endpoints

| Method | Path | Permission |
|---|---|---|
| GET | `/employees` | Any employee (active colleagues, name / role only); full details with `employees.manage`, who may add `include_inactive=1`. |
| GET | `/employees/{id}` | `employees.manage`, or yourself. |
| POST | `/employees` | `employees.manage`. `name`, `email`, `role`, `job_title?`, `phone?`, `password?`, `can_view_all_records?`, `send_password_reset?`. Without a password the employee signs in with Google or sets a password from the reset e-mail. |
| PUT | `/employees/{id}` | `employees.manage`. |
| POST | `/employees/{id}/activate` · `/deactivate` | `employees.manage`. Deactivating revokes all tokens. |
| POST | `/employees/{id}/revoke-tokens` | `employees.manage`. Signs the employee out everywhere. |
| POST | `/employees/{id}/send-password-reset` | `employees.manage`. |

Safeguards: an administrator cannot deactivate or demote themselves, and the
last active administrator can never be removed (`422 LAST_ADMIN`).

The former workstation presence endpoints (`/system/employees…`) are unchanged.

## 4. Roles and permissions

Defined in `config/crm_permissions.php`:

| Permission | Admin | Manager | Employee |
|---|:-:|:-:|:-:|
| `records.view_all` – see colleagues' records (employee filter "all" / another employee) | ✓ | ✓ | ✓ ¹ |
| `records.modify_any` – edit records owned by others | ✓ | ✓ | |
| `records.reassign` – assign records to someone else | ✓ | ✓ | |
| `records.delete` – delete any record | ✓ | ✓ | |
| `records.delete_own` – delete own records | ✓ | ✓ | ✓ |
| `catalog.manage` – products, packs, configurator, releases, news | ✓ | ✓ | |
| `billing.manage` – billing and customer quotas | ✓ | ✓ | |
| `settings.manage` – stages, loss reasons, form options, workflow config | ✓ | | |
| `employees.manage` – employee accounts | ✓ | | |
| `audit.view` – audit log | ✓ | | |

¹ "Can view all, edit own" was the chosen default. An administrator can override
it per employee with `can_view_all_records` (`true` / `false`; `null` = role default).

Write permissions (`catalog.*`, `billing.*`, `settings.*`) only restrict
`POST/PUT/PATCH/DELETE`; every employee can still read catalogues and settings.

## 5. Record ownership and the employee filter

Prospects/customers, interventions, appointments, follow-ups and activities have:

- `created_by_id` – set by the server from the token when the record is created, never accepted from the client, never changed afterwards;
- `assigned_to_id` (all but activities) – defaults to the creator; changing it to someone else needs `records.reassign`. The former text column (`assigned_employee`) is kept in sync for compatibility.

Editing or deleting a record that belongs to someone else returns
`403 FORBIDDEN` unless the employee has `records.modify_any` / `records.delete`.
Records with no owner (created by the website, or before this release) stay a
**shared queue**: anyone may work on them or take them.

**Employee filter** – list, calendar, dashboard and analytics endpoints accept
`owner`:

| Value | Meaning | Permission |
|---|---|---|
| `me` (default) | Created by or assigned to me | – |
| `all` | Everyone | `records.view_all` |
| `unassigned` | No owner yet | `records.view_all` |
| `{employee id}` | Created by or assigned to that employee | `records.view_all` (own id always allowed) |

Applies to `GET /prospects`, `/customers`, `/activities`, `/follow-ups`,
`/interventions`, `/appointments`, `/calendar`, `/dashboard`, `/analytics`.
The dashboard also returns an `unassigned` block so nobody misses the shared
queue. A prospect's own sub-resources (its activities, follow-ups, history)
are not filtered.

## 6. Audit log

`GET /audit-logs` (`audit.view`), newest first, paginated (`per_page`), filters `employee_id` and `action` (prefix, e.g. `auth.`).
Logged actions include `auth.login`, `auth.login_failed`,
`auth.google_linked`, `auth.logout`, `auth.password_reset_requested`, `auth.password_reset`,
`auth.password_changed`, `employee.created`, `employee.updated`,
`employee.activated`, `employee.deactivated`, `employee.promoted_admin`, `employee.tokens_revoked`,
`record.reassigned` and `record.deleted`, with the employee, IP and user agent.
Passwords, codes and tokens are never logged.

## 7. Error codes

| HTTP | `error_code` | When |
|---|---|---|
| 401 | `UNAUTHENTICATED` | Missing, expired or revoked token. The app returns to the sign-in page. |
| 401 | `INVALID_CREDENTIALS` | Wrong e-mail or password (same answer for unknown e-mails). |
| 403 | `ACCOUNT_DISABLED` | The employee was deactivated. |
| 403 | `FORBIDDEN` | Missing permission, or another employee's record. |
| 403 | `ACCOUNT_NOT_FOUND` | Google account not linked to any active employee. |
| 403 | `GOOGLE_ACCOUNT_MISMATCH` | The employee is linked to a different Google account. |
| 422 | `LAST_ADMIN` | Would leave the CRM without an active administrator. |
| 422 | `INVALID_RESET_CODE` | Wrong, expired or exhausted reset code. |
| 401 | `GOOGLE_AUTH_FAILED` | Google rejected the code or the ID token failed verification. |
| 429 | `TOO_MANY_REQUESTS` | Rate limit (sign-in, reset or API). |
| 503 | `GOOGLE_NOT_CONFIGURED` / `GOOGLE_UNAVAILABLE` | Google keys missing, or Google unreachable. |
| 503 | `MAIL_FAILED` | The reset e-mail could not be sent (check SMTP). |

## 8. Configuration (.env)

| Variable | Default | Purpose |
|---|---|---|
| `CRM_REQUIRE_ALLOWED_NETWORK` | `true` | `false` = the IP allow-list is no longer required (sign-in still is). |
| `CRM_TOKEN_TTL_DAYS` | `30` | Session length per device. |
| `CRM_RESET_TTL_MINUTES` | `15` | Reset code validity. |
| `CRM_LOGIN_ATTEMPTS` | `5` | Sign-in attempts per minute per IP + e-mail. |
| `SANCTUM_TOKEN_PREFIX` | `crm_` | Token prefix (helps secret scanners recognise leaked tokens). |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | empty | Google Sign-In; disabled while empty. |
| `MAIL_*` | `log` | SMTP for reset codes, see §10. |

## 9. Google Sign-In setup

1. Google Cloud console → the Softel project → **APIs & Services → Credentials → Create credentials → OAuth client ID**.
2. Application type **Desktop app**, name e.g. "CRM Softel desktop". Desktop clients use loopback redirects (`http://127.0.0.1:<random port>`), so **no redirect URI needs to be registered**.
3. OAuth consent screen: scopes `openid`, `email`, `profile` only. For an internal Workspace domain choose "Internal"; otherwise add the employees as test users or publish the app.
4. Put the values in the CRM server `.env` only (never in the Flutter app or Git):
   ```
   GOOGLE_CLIENT_ID=…apps.googleusercontent.com
   GOOGLE_CLIENT_SECRET=…
   ```
5. `php artisan config:clear` (or `config:cache`). `GET /api/v1/auth/google/config` should now return `enabled: true`.
6. Each employee's CRM e-mail must be their Google address (or link the Google account once, see §2).

## 10. SMTP for password reset

```
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=crm@softel.dz
MAIL_PASSWORD=…
MAIL_FROM_ADDRESS=crm@softel.dz
MAIL_FROM_NAME="CRM Softel"
```

The mail is sent immediately (no queue worker needed), in French and English,
with the Softel branding. With `MAIL_MAILER=log` the code is written to
`storage/logs/laravel.log` (development only).

## 11. Deployment and migration notes

The migrations are **additive and reversible**: new tables `employees`,
`employee_password_resets`, `audit_logs`, `personal_access_tokens`, and
nullable `created_by_id` / `assigned_to_id` columns with `ON DELETE SET NULL`
foreign keys. No existing column or row is modified or deleted, so existing
records simply start without an owner (shared queue).

Order of operations on the server:

1. Back up the database (`docs/BACKUP_RESTORE.md`).
2. Deploy the code, `composer install --no-dev -o`.
3. Add the new `.env` keys (§8–10), `php artisan config:cache`.
4. `php artisan migrate --force`.
5. Create the first administrator:
   ```
   php artisan crm:create-admin you@example.com --name="Your Name" --google-only
   ```
   (without `--google-only` the command asks for a password at a hidden prompt).
6. Install the new desktop app on employee computers; it opens on the sign-in page. Older app versions stop working (they receive `401`), so update all workstations together.
7. Create the other employees from the app (or `POST /employees`).
8. Once everyone can sign in, optionally set `CRM_REQUIRE_ALLOWED_NETWORK=false`.

Rollback: `php artisan migrate:rollback --step=2` removes the new tables and
columns (ownership data is lost, existing business data is not), then deploy
the previous code.
