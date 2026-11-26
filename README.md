# MASSIFY — Complete PHP/MySQL Web System

**Digital Mass Card and Attendance Verification System**  
**Tagline:** Your Mass Attendance, Digitally Verified.

This project is designed for Saint Joseph College of Baggao campus-ministry attendance and supports BSIT, BLIS, BS Criminology, BEED, BSED, BS Psychology, BSTM, BSBA, ValEd, AB Economics, and Junior/Senior High School students in Grades 7–12. It uses **PHP 8.1+**, **MySQL/MariaDB**, and plain **HTML/CSS/JavaScript**. It runs on XAMPP without Node.js; the QR generator's Composer dependencies are bundled for runtime.

## A. Start from a new database (XAMPP on Windows)

1. **Extract** the `MISA-PROOF-Web-System` folder into `C:\xampp\htdocs\`. Keep all files and directories inside that folder.
2. Open XAMPP Control Panel and **Start Apache and MySQL**.
3. Open `http://localhost/phpmyadmin/`, select **Import**, and import `database.sql` from the project folder. It will create and select the `misa_proof` database. **Only use this step for a new installation.**
4. Open `config.php` and check your MySQL credentials (default XAMPP: host `127.0.0.1`, port `3306`, user `root`, password empty).
5. In a Windows terminal, run:

   ```cmd
   cd C:\xampp\htdocs\MISA-PROOF-Web-System
   C:\xampp\php\php.exe seed.php
   ```

   This creates fictitious **demonstration accounts** and practice Mass/event schedules. It does not reset the passwords of existing demo users. **Do not run seed.php for live school data.**
6. Open **http://localhost/MISA-PROOF-Web-System/**.

### Demo accounts (only after `seed.php`)

| Role | Login | Password |
| --- | --- | --- |
| Administrator | `admin@demo.test` | `MisaDemo2026!` |
| Church verifier | `verifier@demo.test` | `MisaDemo2026!` |
| Student | `student@demo.test` or `BSIT-2026-001` | `MisaDemo2026!` |
| Student 2 | `student2@demo.test` | `MisaDemo2026!` |

**Delete `seed.php` and replace all demo passwords before using the system with real student information.**

## B. Update an existing `misa_proof` installation

**Do not import `database.sql` on top of an existing database.** First back up the complete database using phpMyAdmin **Export**, and retain the original database credentials.

Replace the application files (while keeping a backup of your originals and your real `config.php`), and run:

```cmd
cd C:\xampp\htdocs\MISA-PROOF-Web-System
C:\xampp\php\php.exe migrate.php
```

`migrate.php` is **command-line only**. It adds the missing event-management columns, event categories, permanent QR identifiers, verification metadata, offline scan IDs, captured-time columns, and semester date ranges. It checks for existing columns and indexes before adding them, and creates absent tables only. It does not drop student accounts, delete attendance records, or change passwords. `migrations/` contains the additive upgrade SQL used by the runner.

MySQL DDL is not fully transactional: **back up first**. If the upgrade stops, correct the issue and rerun it. If upgrading a database modified outside the supplied original schema, review the SQL against that schema before applying it.

## C. Roles and available features

### Student

- Register and sign in (Student role only, never Administrator or Verifier).
- View real attendance totals and progress; see upcoming scheduled Masses.
- View verified attendance history separated into regular Sunday/legacy Masses and special Masses/events. Filter by configured semester and download semester records as CSV.
- Print the attendance report for the selected semester or all available verified attendance.
- Open a permanent, student-specific **MF1 Mass Card QR** (`My Mass Card`).
- New and regenerated cards use shorter 128-bit random MF1 codes; existing longer cards remain valid until regenerated.
- Save the permanent card to the phone for offline display using **Save card for offline use**.
- See the Catholic Calendar, profile, and request an attendance review.
- Change password securely.

### Church verifier

- See available Masses/events and scan permanent MF1 Mass Cards for any completed event whose scanner is open; event-specific verifier assignments are not required.
- Ask an administrator to mark an ended event completed and manually open its scanner. Sunday Mass scanning continues to follow its scheduled window.
- Prepare the scanner while online, then capture permanent-card scans offline; queued attendance syncs later with the phone's captured scan time.
- Camera scans of a valid student card are automatically confirmed for an eligible event. Manual token entry retains student preview and physical ID confirmation; offline capture also requires physical ID confirmation before sync.
- Review personal scan history.

### Administrator

- Manage students, verifiers and administrator accounts, activate/deactivate users, regenerate/revoke Mass Cards.
- Create three Sunday Masses on a chosen Sunday with their real start/end times **between 6:00 AM and before 11:00 AM**.
- Create/edit special Catholic events with name, description, category, location, parish, organizer, dates and credit value.
- Mark events completed (only after end time); manually open or close their scanner; cancel/archive events. Sunday Mass scanning keeps its scheduled window and closes at 11:00 AM.
- Handle attendance reviews, revoke credits with an audit reason, monitor data, change required credits and export CSV.
- Configure semester names, academic years and non-overlapping start/end dates; export each semester's verified attendance records.

Semester date ranges are configured under **Academic Semesters**. Student reports include valid, verified attendance dated within the selected semester. Sunday Masses and historical legacy Masses are grouped as **Regular Mass**; special events are grouped as **Special Mass**. Revoked, pending and unverified review records are excluded. The reports use the saved attendance records directly, so they remain available after the semester ends.

## D. Scanning and credit rules

Attendance uses the student's permanent MF1 Mass Card QR. After a special event ends, an administrator marks it **Completed** and manually opens or closes scanning with the event's scanner button; special events have no scheduled scan window. Sunday Mass scanning remains scheduled from each service's end through 11:00 AM. Any active administrator or church verifier account can scan; event-specific verifier assignments are not required. Student accounts cannot scan. A camera scan of a valid student card is automatically confirmed online; manual token entry still requires preview and physical ID confirmation. For offline use, both phones must first save their respective offline screen: students choose **Save card for offline use**; staff choose **Prepare offline scanner** while the event scanner is open. The student opens that saved card and shows its displayed name and school ID; the staff member matches these against the physical ID before scanning. The scanner stores scans in that phone's local IndexedDB queue. When the staff phone is online and signed in, choose **Sync when online**. The server validates the permanent card, current event/account permissions, duplicate attendance and the captured phone time against the event's scan rules, including whether scanning was manually open at the captured time. The attendance's `verified_at` is set to the captured scan time, not the later sync time; scanner history separately shows scan and sync times. The phone clock must be set correctly. Queued records remain on the device if sync is rejected.

Each Sunday can credit **only one Sunday Mass attendance per student**, even if three services exist that day. Special events can award administrator-configured attendance credits. Legacy two-step sessions and MP1 token issuance are retired from the student and scanner interfaces; existing historical records are retained.

A preview alone does not award credit. Reviews approved without valid verification details are displayed as **Review approved** and do not count as successfully verified attendance. Successful credits require server-side verification metadata and valid statuses. Administrators can revoke an attendance credit.

## E. Catholic Calendar

The calendar includes Mass sessions and special events entered in the database, plus **major Catholic observances** (Christmas, Holy Week, Easter, Pentecost, principal Marian feasts, All Saints, etc.) for nearby years. It is not an authoritative or exhaustive diocesan liturgical calendar; some observances move by location or local calendar rules. Add parish-specific events in Event Management.

## F. Testing the project

Run the database-independent smoke tests:

```cmd
C:\xampp\php\php.exe tests\qr_smoke.php
C:\xampp\php\php.exe tests\academic_term_smoke.php
```

For a practical end-to-end demo:

1. Seed a separate demo database. Sign in as student and church verifier in **different browsers** or private sessions.
2. Open **Student → My Mass Card**; scan it through **Verifier → Scan & Verify** using the seeded completed practice event. A camera scan is automatically confirmed; a second scan should be rejected as a duplicate.
3. Use **Student → My Mass Card** and **Verifier/Admin → Scan & Verify** to camera-scan and automatically confirm permanent-card attendance. Manual token entry still uses preview and confirmation.
4. On the verifier/admin device, choose **Prepare offline scanner** while online. On the student device, choose **Save card for offline use**. Disconnect both devices, queue a scan, reconnect and sync from the scanner phone.
5. Confirm reports show the phone's captured scan time and that a duplicate scan is rejected.
6. Configure a semester under **Academic Semesters**, verify the student's semester page separates regular and special attendance, then download its CSV.
7. Create a Sunday Mass and confirm scanning follows its scheduled window; create a custom event and confirm scanning works only after it is completed and manually opened.

Practice sessions are placed relative to the seeding time; rerun `seed.php` in the demo database to refresh **unscanned** practice windows. Seeder does not overwrite sessions with attendance/scan history.

## G. Camera limitations

Online and offline camera scanning use the locally bundled **html5-qrcode 2.3.8** library (`assets/vendor/html5-qrcode.min.js`), so no CDN is needed at scan time. The upstream project is in maintenance mode; its Apache 2.0 license is included alongside the bundle. Student-card SVGs are generated by **chillerlan/php-qrcode 5.0.5** with medium error correction and a four-module quiet zone. Its bundled MIT/Apache-2.0 licensing notices are in `vendor/`. Camera access still requires a supported browser on **localhost or HTTPS**. Manual token entry remains available if camera access is unavailable. Prepare the scanner/card and load each offline page at least once before disconnecting. Offline capture relies on the scanner phone's clock and requires staff to sign in again before syncing if their session expires.

## H. Configuration and deployment safety

- `config.php`: database credentials, academic year, timezone (`Asia/Manila`), HTTPS enforcement.
- Optional environment variables: `MASSIFY_DB_HOST`, `MASSIFY_DB_PORT`, `MASSIFY_DB_NAME`, `MASSIFY_DB_USER`, `MASSIFY_DB_PASS`, and `MASSIFY_REQUIRE_HTTPS=1`.
- `database.sql`: **NEW database only**. `migrate.php`: **existing database** additive upgrades.
- `seed.php`: fictitious demo accounts **only**; remove before production.
- `index.php`: all role-based pages. `action.php`: forms and online verification. `api.php`: authenticated offline scan sync. `offline-scan.html`: local scanner page. `export.php` and `semester_export.php`: attendance CSV downloads.
- `qr.php`: validated student-token SVG generation. `composer.json`/`composer.lock`: pinned QR generator dependencies. `assets/`: responsive styling and JavaScript.

For real deployment: require HTTPS, protect student personal data, use a dedicated least-privileged database account, configure backups, set retention and privacy policies, and have the application reviewed for security. The archive is a complete **application code package**, but **full MySQL-based acceptance testing must be performed on your XAMPP environment before production use**.
