# Project Smiski

Project Smiski is a PHP storefront and store-management system. This guide covers a fresh local setup with XAMPP on Windows.

## Requirements

- XAMPP with Apache, MySQL/MariaDB, and PHP 8.0 or later
- Composer
- PHP extensions: `pdo_mysql`, `fileinfo`, and `curl`
- GD is recommended for additional image validation

## Local setup

1. Place the project folder in `C:\xampp\htdocs\GROUP6_SMISKI`.
2. Open the XAMPP Control Panel and start **Apache** and **MySQL**.
3. Install PHP dependencies from the project root:

   ```powershell
   composer install
   ```

4. Create the database:
   - Open `http://localhost/phpmyadmin`.
   - Select **Import**, choose `database.sql`, and run the import.
   - The script creates and selects `db_smiski`; it also creates the schema and seed data.
   - Import this file only for a fresh database. Do not run it again over an existing installation.
5. Configure the database connection:
   - Copy `config/db.local.example.php` to `config/db.local.php`.
   - Edit the host, port, username, password, and database name to match your local MySQL account.
6. Configure email if you need email verification, password reset, or other email notifications:
   - Copy `config/mail.local.example.php` to `config/mail.local.php`.
   - Set your SMTP host, username, password, port, and sender address.
7. Open the application at `http://localhost/GROUP6_SMISKI/`.

The local configuration files are excluded from Git. Keep credentials and API keys in those files or environment variables; never commit them.

## Optional services

- **SMIS / Gemini assistant:** Follow [SMIS_SETUP.md](./SMIS_SETUP.md) and configure `config/gemini.local.php` with a server-side Gemini API key. The rest of the storefront can be used without this optional assistant.
- **Database configuration:** See [CONFIG_SETUP.md](./CONFIG_SETUP.md) for the short configuration checklist.

## Uploads

The application stores uploaded images and receipts under `assets/uploads/`. Apache must be able to write to this directory; the application creates the upload subdirectories as needed. The application enforces a 5 MB limit for profile pictures. Receipt files are restricted from direct web access and are served through the authorized admin receipt page.

## Troubleshooting

- **Database connection error:** Confirm MySQL is running and that `config/db.local.php` matches its credentials and database name.
- **Missing tables or data:** Import `database.sql` into a fresh database.
- **Email codes or reset emails do not arrive:** Check SMTP settings in `config/mail.local.php` and your mail provider's app-password requirements.
- **Uploads fail:** Confirm Apache can write to `assets/uploads/` and that the selected profile image is JPEG, PNG, or WebP and no larger than 5 MB.
- **SMIS is unavailable:** Check the Gemini configuration and the SMIS troubleshooting section in [SMIS_SETUP.md](./SMIS_SETUP.md).
