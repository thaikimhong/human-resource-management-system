# Human Resource Management System

A backend-only REST API written in plain PHP 8.3, with no framework and no Composer packages. Its structure is inspired by ExpressJS and NestJS, and it exists partly to learn how a backend works internally.

All responses are JSON. Data is stored in JSON files for now; MySQL is planned. The frontend is a separate project.

## Status

| Feature | State |
|---|---|
| Routing, middleware, validation, error handling | Done |
| JSON storage with locking and unique constraints | Done |
| Departments, positions, users and roles | Done |
| Authentication and role-based access | Done |
| Swagger UI / OpenAPI | Done |
| Holidays and leave requests | Not started |
| Login rate limiting, last-administrator protection | Done |
| CORS | Not started |
| MySQL storage | Not started |

This is a development project. Do not expose it to an untrusted network: it serves plain HTTP. See [Security](#security).

## Requirements

- Docker with Docker Compose

The Docker files are **not part of this repository**. The project expects to sit inside the `www/` folder of a PHP + Apache environment:

```
php-apache/
├── docker-compose.yml
├── Dockerfile                         php:8.3-apache
└── www/                               mounted to /var/www/html
    └── human-resource-management-system/
```

Apache must allow `.htaccess` overrides, and the app is published on port 8081. `mod_rewrite` is not needed.

The folder name matters: `public/.htaccess` contains the URL path `/human-resource-management-system/public/`. Change it if you rename or move the project.

## Getting started

Run these from the `php-apache/` folder. PowerShell, Command Prompt, Linux and macOS run them as written. **In Git Bash, run `export MSYS_NO_PATHCONV=1` first**, or it rewrites `/var/www/...` into a Windows path and PHP answers `Could not open input file`.

```bash
# 1. Start the containers
docker compose up -d --build

# 2. Create the roles ADMIN, MANAGER and EMPLOYEE (safe to repeat)
docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/seed.php

# 3. Create the first administrator
docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/create-admin.php
```

**Step 3** asks for these values. There are no defaults, and there is no way to register an administrator over HTTP.

| Question | Rule |
|---|---|
| Full name | letters, spaces, apostrophes, periods and hyphens |
| Email | a valid address; you sign in with it |
| Password, twice | 8+ characters with a letter and a digit, at most 72 bytes; not shown while typing |
| Department, position | created if they do not exist, reused if they do |
| Base salary | a number, 0 or more (every user record has one) |
| Hire date | `YYYY-MM-DD` |

A rejected answer is asked again. The command only adds records, and it refuses to run while an ACTIVE administrator exists.

**Step 4: sign in and verify.** Either use the [API docs page](#api-docs-swagger), or run this in PowerShell (it asks for your email as the user name, so the password stays out of your history):

```powershell
$base = "http://localhost:8081/human-resource-management-system/public"
$c = Get-Credential
$body = @{ email = $c.UserName; password = $c.GetNetworkCredential().Password } | ConvertTo-Json
$login = Invoke-RestMethod "$base/api/v1/auth/login" -Method Post -ContentType "application/json" -Body $body
(Invoke-RestMethod "$base/api/v1/auth/me" -Headers @{ Authorization = "Bearer $($login.data.token)" }).data
```

You are set up when the last command prints your profile with `role : ADMIN`.

`www-data` must be able to write to `storage/`. On a Linux host you may need to change the folder's ownership or permissions.

### Configuration

No configuration is required. To override a default, copy `.env.example` to `.env`.

| Variable | Default |
|---|---|
| `APP_TIMEZONE` | `Asia/Phnom_Penh` |
| `LOGIN_MAX_ATTEMPTS` | `5` |
| `LOGIN_WINDOW_SECONDS` | `900` |
| `LOGIN_LOCKOUT_SECONDS` | `900` |

## API docs (Swagger)

Open http://localhost:8081/human-resource-management-system/public/docs.html

1. Open **Sign in**, press **Try it out**, enter your email and password, then **Execute**.
2. Copy `data.token`, press **Authorize** and paste it.
3. Try any endpoint. Requests change the real data.

The page loads Swagger UI from a CDN, so it needs internet access. The description is `public/openapi.json`; update it with every new endpoint (a test compares it with the routes). Both are public, so remove them before a real deployment.

## Authentication

Sign in to get a token, then send it with every other request. Tokens last 24 hours.

The examples use Bash (Git Bash on Windows).

```bash
BASE=http://localhost:8081/human-resource-management-system/public

curl -X POST $BASE/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email": "admin@example.com", "password": "your-password"}'
```

```json
{"data": {"token": "<token>", "tokenType": "Bearer", "expiresAt": "<date>", "user": {}}}
```

(`user` holds the signed-in user's profile and role.)

```bash
curl $BASE/api/v1/auth/me -H "Authorization: Bearer <token>"
```

## API

Paths are relative to the base URL above. Every endpoint is under `/api/v1`; paths without a version answer 404.

| Method | Path | Who |
|---|---|---|
| GET | `/`, `/api/v1/health` | anyone |
| POST | `/api/v1/auth/login` | anyone |
| POST | `/api/v1/auth/logout` | signed in |
| GET | `/api/v1/auth/me` | signed in |
| GET | `/api/v1/departments`, `/api/v1/departments/{id}` | signed in |
| POST, PUT, DELETE | `/api/v1/departments[/{id}]` | ADMIN |
| GET | `/api/v1/positions`, `/api/v1/positions/{id}` | signed in |
| POST, PUT, DELETE | `/api/v1/positions[/{id}]` | ADMIN |
| GET | `/api/v1/users` | ADMIN, MANAGER |
| GET | `/api/v1/users/{id}` | see below |
| POST, PUT, DELETE | `/api/v1/users[/{id}]` | ADMIN |

Reading users:

- **ADMIN** sees everyone.
- **MANAGER** sees their own profile, and basic details (no salary or hire date) of the members of the department they manage.
- **EMPLOYEE** sees only their own profile.

### Versioning

A change that would break an existing client (removing or renaming a field, changing a type, a rule or a permission) goes into `/api/v2`, while `/api/v1` keeps behaving as before. In `routes/api.php`, add a second group next to `$v1`. Both versions use the same services; only what differs gets a new controller. Adding an endpoint or an optional field is not breaking and stays in v1.

### Request bodies

Send `Content-Type: application/json`. `PUT` replaces the whole resource, so omitted optional fields are reset. The one exception is a user's password, which is kept when omitted.

| Resource | Required | Optional |
|---|---|---|
| Department | `name` | `managerId` |
| Position | `name`, `departmentId` | `description` (max 500 characters) |
| User | `name`, `email`, `password` (when creating), `roleId`, `departmentId`, `positionId`, `baseSalary`, `hireDate` (`YYYY-MM-DD`), `status` | `phone` |

Passwords need at least 8 characters with a letter and a digit, and at most 72 bytes.

### Rules worth knowing

- A department manager must be an active user with the MANAGER role in that department. One user manages at most one department.
- While someone is assigned as a manager, they cannot be terminated, demoted, moved or deleted.
- A position that has users cannot move to another department.
- Terminated users cannot sign in.
- At least one ACTIVE ADMIN always remains: demoting, deactivating or deleting the last one is refused.

### Responses

Success:

```json
{"data": {}}
```

Error:

```json
{"error": {"message": "Validation failed.", "fields": {"email": "..."}}}
```

`fields` appears only when specific inputs are at fault.

| Status | Meaning |
|---|---|
| 200, 201, 204 | Success |
| 400 | Malformed JSON |
| 401 | Missing, invalid or expired token, or wrong login details |
| 403 | Signed in, but not allowed |
| 404 | Not found |
| 405 | Method not allowed |
| 409 | Conflicts with existing data |
| 413 | Body is over 64 KiB |
| 415 | Body is not JSON |
| 422 | Invalid input |
| 429 | Too many failed logins; wait `Retry-After` seconds |
| 500 | Server error; details are in `storage/logs/app.log` |

## Security

**Login limit.** After 5 failed attempts within 15 minutes for one email from one IP address, sign-in answers 429 for 15 minutes. Counts are kept in `storage/data/login_attempts.json`, keyed by a hash. To lift a lockout early, delete that file; this resets everyone's count.

The address is the connecting one (`REMOTE_ADDR`); `X-Forwarded-For` is ignored. Under Docker Desktop every client on the host arrives as the same gateway address, so there the limit works per email, and anyone who knows an email can lock that account for 15 minutes.

**Before using this over an untrusted network:**

- Serve it over HTTPS only. Passwords and tokens are readable over plain HTTP.
- Behind a reverse proxy, decide which proxy to trust for the client address; otherwise all users share one.
- Do not publish the MySQL port, and remove `public/docs.html`, `docs.js` and `openapi.json`.

## Future considerations

**CORS** is not configured, so a browser page on another origin cannot read this API. Once the frontend's origin is known: allow that exact origin (never `*`), the methods `GET, POST, PUT, DELETE`, the headers `Authorization` and `Content-Type`, expose `Retry-After`, and answer `OPTIONS` preflight requests without authentication. No cookies are used, so credentials need not be allowed. A frontend served from the same origin needs none of this.

**Asynchronous processing** is not used. PHP has no `async`/`await`, and each request here runs on its own Apache process, doing short local file reads and writes. It becomes worth considering when a request has to wait on something slow or remote: several external APIs at once (`curl_multi` is enough), or email and report generation (a queue with a separate worker process).

## Project structure

```
public/        index.php (the only entry point) and .htaccess
bin/           command-line setup scripts
bootstrap/     autoloader, error handling, configuration, routes
config/        application settings
routes/        route table (api.php)
src/Core/      router, request, responses, validation, storage
src/Middleware/ authentication and authorization
src/Modules/   one folder per feature (controllers and services)
storage/       JSON data and logs (not committed, not web-accessible)
tests/         test runner and tests
```

A request goes through `public/index.php`, the router, the middleware, a controller, a service and a repository. Controllers only translate HTTP. Business rules live in services, and services use `RepositoryInterface`, so storage can move to MySQL without rewriting them.

## Tests

```bash
docker compose exec web php /var/www/html/human-resource-management-system/tests/run.php
```

The tests use a small built-in runner. The containers must be running, because some tests call Apache. A full run takes about 90 seconds.

## Troubleshooting

```bash
docker compose logs -f web
```

Application errors are written to `storage/logs/app.log`.
