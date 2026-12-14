# Campus Library Management

A responsive PHP and MySQL library portal for XAMPP, with role-based dashboards for administrators, librarians, teachers and students.

## Run with XAMPP

1. Copy this folder into `C:\xampp1\htdocs\School Library Management`.
2. Start **Apache** and **MySQL** from the XAMPP control panel.
3. In phpMyAdmin, import `schema.sql` (it creates the `school_library` database).
4. Confirm the MySQL connection settings in `config.php` (defaults: `127.0.0.1`, database `school_library`, user `root`, blank password).
5. Open `http://localhost/School%20Library%20Management/setup.php` once. This seeds demo accounts and sample titles.
6. Open `http://localhost/School%20Library%20Management/`.

## Expo mobile app

The Expo project is in the sibling `School Library Managment App` folder. The mobile app uses this PHP/MySQL database through `api.php`; it does not keep a second catalogue or local copy of circulation data.

1. Import `schema.sql` when creating a new database. For an existing installation, take a database backup. Run `mobile_api_migration.sql` once if you have not already applied it. If it was applied before member requests were added, also run `circulation_requests_migration.sql`; run `ebooks_migration.sql` once on every existing database to add PDF e-books.
2. Start Apache and MySQL. Open `http://localhost/School%20Library%20Management/api.php?route=health`; a healthy response is `{"ok":true,"service":"Campus Library API"}`.
3. Install Node.js, then run `npm install` and `npx expo start` from `School Library Managment App`.
4. The Android emulator defaults to `http://10.0.2.2/School%20Library%20Management/api.php`; web/iOS defaults to `http://localhost/School%20Library%20Management/api.php`. For a physical device on the same trusted Wi-Fi, set `DEFAULT_API` in `School Library Managment App/App.tsx` to the XAMPP computer's LAN address (for example `http://192.168.1.10/School%20Library%20Management/api.php`) and allow Apache through the host firewall.
5. Sign in with an existing account, or create a student account. Librarian and administrator accounts remain staff-managed.

The app refreshes live catalogue, loans, circulation requests, reservations, fines and notifications from MySQL and supports ISBN/member/copy barcode scanning. Members can request available books and request returns; staff complete those requests by recording the physical checkout or return in Circulation. Staff can attach PDFs from the catalog editor; uploaded files are stored outside the public web directory and opened through short-lived, authenticated links. Set PHP's `upload_max_filesize` and `post_max_size` to at least `50M` to use the full upload limit. Overdue returns create the configured fine, and returned copies are held for the first waiting reservation. In-app due reminders are generated when members refresh notifications. In-person fine payments can be recorded by staff. The app does not process card payments or send push notifications.

**Deployment:** the local HTTP setup is for trusted-network development only. Before real deployment, configure HTTPS, replace the default root MySQL credentials with a least-privilege database user, disable or remove `setup.php`, replace demo credentials, and restrict the server with a firewall. Do not expose XAMPP or its development database directly to the public internet.

### Demo sign-ins

| Role | Email | Password |
| --- | --- | --- |
| Admin | `admin@campus.local` | `Admin123!` |
| Librarian | `librarian@campus.local` | `Library123!` |
| Teacher | `teacher@campus.local` | `Teacher123!` |
| Student | `student@campus.local` | `Student123!` |

These are demonstration credentials, not production credentials. Replace them and restrict or remove `setup.php` before real deployment. Use HTTPS and a non-root MySQL user for deployment.

## Included

- Responsive dashboards, catalog search and staff catalog editing, member directory, circulation, reservations, fines/payments and admin audit log.
- PDO prepared statements, password hashing, session ID rotation, role-gated staff pages, CSRF protection and audit events.
- MySQL schema with the 21 library-domain tables from the project brief, plus `api_tokens` and `api_login_attempts` for mobile authentication.
- Librarians and admins can add/edit book titles, authors, publishers, categories and physical copies from the catalog.
- Admins can create/edit/deactivate accounts, assign roles and reset passwords. Student and teacher accounts receive a library membership automatically.
- Students can create their own account from the sign-in page; teacher and staff accounts remain administrator-managed.
- Teachers can create class reading lists and curate titles; students can browse the lists available in the library.
- Teachers can review books, and student reviews are enabled after the student has borrowed that title.
- Return processing automatically calculates overdue days and creates a fine at 100 per day, capped at 5,000. The default issue period is 14 days.

This is a practical starter implementation. Password reset, backups, imports/exports, fine waivers, online payment processing, push notifications and configurable per-role policy settings are not included yet.
