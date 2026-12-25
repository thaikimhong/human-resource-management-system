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
| Holidays and leave requests | Not started |
| Swagger UI / OpenAPI, CORS, login rate limiting | Not started |
| MySQL storage | Not started |

This is a development project. Do not expose it to an untrusted network: it serves plain HTTP and does not limit login attempts.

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

Run these from the `php-apache/` folder.

```bash
# 1. Start the containers
docker compose up -d --build

# 2. Create the roles ADMIN, MANAGER and EMPLOYEE (safe to repeat)
docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/seed.php

# 3. Create the first administrator (asks for every value; there are no defaults)
docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/create-admin.php
```

Then check that the API answers:

```bash
curl http://localhost:8081/human-resource-management-system/public/api/health
```

`www-data` must be able to write to `storage/`. On a Linux host you may need to change the folder's ownership or permissions.

### Configuration

No configuration is required. To override a default, copy `.env.example` to `.env`.

| Variable | Default |
|---|---|
| `APP_TIMEZONE` | `Asia/Phnom_Penh` |

## Authentication

Sign in to get a token, then send it with every other request. Tokens last 24 hours.

The examples use Bash (Git Bash on Windows).

```bash
BASE=http://localhost:8081/human-resource-management-system/public

curl -X POST $BASE/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email": "admin@example.com", "password": "your-password"}'
```

```json
{"data": {"token": "<token>", "tokenType": "Bearer", "expiresAt": "<date>", "user": {}}}
```

(`user` holds the signed-in user's profile and role.)

```bash
curl $BASE/api/auth/me -H "Authorization: Bearer <token>"
```

## API

Paths are relative to the base URL above.

| Method | Path | Who |
|---|---|---|
| GET | `/`, `/api/health` | anyone |
| POST | `/api/auth/login` | anyone |
| POST | `/api/auth/logout` | signed in |
| GET | `/api/auth/me` | signed in |
| GET | `/api/departments`, `/api/departments/{id}` | signed in |
| POST, PUT, DELETE | `/api/departments[/{id}]` | ADMIN |
| GET | `/api/positions`, `/api/positions/{id}` | signed in |
| POST, PUT, DELETE | `/api/positions[/{id}]` | ADMIN |
| GET | `/api/users` | ADMIN, MANAGER |
| GET | `/api/users/{id}` | see below |
| POST, PUT, DELETE | `/api/users[/{id}]` | ADMIN |

Reading users:

- **ADMIN** sees everyone.
- **MANAGER** sees their own profile, and basic details (no salary or hire date) of the members of the department they manage.
- **EMPLOYEE** sees only their own profile.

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
| 415 | Body is not JSON |
| 422 | Invalid input |
| 500 | Server error; details are in `storage/logs/app.log` |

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
