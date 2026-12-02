# CivicPermit

CivicPermit is a PHP and MySQL permitting portal for applicants and local government staff. It includes applicant registration, permit applications and review, license issuance, inspections, a permit register, summary reporting, and audit history.

## Requirements

- PHP 8.0+ with PDO and `pdo_mysql`
- MySQL 8.0+ or a compatible MariaDB release
- Apache (XAMPP is supported)

## XAMPP setup

1. Copy this project into `C:\xampp1\htdocs\Permitting and Licensing System`.
2. Start Apache and MySQL from the XAMPP Control Panel.
3. Open phpMyAdmin, select **Import**, and import `database/schema.sql`. The script creates the `permitting_licensing` database and its tables, view, indexes, and starter license types.
4. Open `http://localhost/Permitting%20and%20Licensing%20System/`.
5. On the first visit, create the administrator account. Once it exists, applicant self-registration and staff sign-in are available.

The default local connection settings are `127.0.0.1:3306`, database `permitting_licensing`, username `root`, and an empty password. Configure non-default deployments with environment variables `PLS_DB_HOST`, `PLS_DB_PORT`, `PLS_DB_NAME`, `PLS_DB_USER`, and `PLS_DB_PASS`.

## Roles

- **Applicant:** create an account, submit permit applications, and view only their own applications and related records.
- **Inspector:** view applications, record inspections, and access permit, license, and report registers.
- **Administrator:** review applications, set decisions and expiration dates, issue licenses for approved permits, manage license types, and create or deactivate inspector accounts.

## Data model

`applicants` connect applicant profiles to their `users` account. Each `permits` record belongs to one applicant and can have multiple `licenses` and `inspections`. `licenses` reference `license_types`. `audit_logs` record account and workflow events. The `permit_overview` view provides a joined permit/applicant register.

## Security notes

Passwords are stored using PHP's password hashing API. Database queries use PDO prepared statements, output is escaped, state-changing requests require CSRF tokens, and workflow operations are role-checked. Use HTTPS and a dedicated MySQL account with access limited to this database in production; do not deploy with XAMPP's default root account.
