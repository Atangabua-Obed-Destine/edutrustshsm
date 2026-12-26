# EduTrust

School management for Cameroonian schools, powered by I-NNOVA.

This guide is for the technician installing EduTrust on a school's server, from a bare machine to a school ready to use. It works on Windows with XAMPP and on Linux.

1. [Prepare the server](#1-prepare-the-server)
2. [Get the code](#2-get-the-code)
3. [Run the installer](#3-run-the-installer)
4. [Create the school and its super admin](#4-create-the-school-and-its-super-admin)
5. [Linux only: the web server](#5-linux-only-the-web-server)
6. [After installing](#6-after-installing)
7. [Updating a school](#7-updating-a-school)

## 1. Prepare the server

The server needs:

- PHP 8.2 or newer, with these extensions on: `bcmath`, `ctype`, `dom`, `fileinfo`, `gd`, `iconv`, `mbstring`, `openssl`, `pdo_mysql`, `simplexml`, `tokenizer`, `xml`, `xmlreader`, `xmlwriter`, `zip`, `zlib`
- MySQL or MariaDB
- Apache or Nginx
- Composer 2, Node.js 18 or newer, and Git
- Internet access during the installation

### Windows (XAMPP)

1. Install XAMPP (PHP, MariaDB and Apache), Composer, Node.js and Git for Windows.
2. Turn on `gd` and `zip`, which XAMPP leaves off. Open `C:\xampp\php\php.ini` (XAMPP Control Panel → Apache → Config → PHP (php.ini)) and remove the `;` at the start of these two lines:

   ```
   extension=gd
   extension=zip
   ```

   Save, then restart Apache. Without them `composer install` stops with an error such as `requires ext-gd`, and the Excel exports cannot work.
3. Start Apache and MySQL in the XAMPP Control Panel.
4. Check from a terminal: `php -m` must list `gd` and `zip`.

### Linux (Ubuntu or Debian)

```
sudo apt update
sudo apt install apache2 mariadb-server git unzip composer nodejs npm \
  php php-cli php-mysql php-gd php-zip php-mbstring php-xml php-bcmath php-curl
sudo a2enmod rewrite && sudo systemctl restart apache2
```

Check that `php -v` shows 8.2 or newer and `node -v` shows 18 or newer.

## 2. Get the code

Clone into the web folder (`C:\xampp\htdocs` on Windows, `/var/www` on Linux):

```
git clone https://github.com/Atangabua-Obed-Destine/edutrustshsm.git edutrust
cd edutrust
composer install --no-dev
```

Run Composer inside the cloned folder and do not delete anything from it: it installs the EdutrustPay package from the repository's own `packages/reporting-contract` folder.

## 3. Run the installer

```
php artisan edutrust:install
```

On Windows, run it in PowerShell or Command Prompt rather than Git Bash, which can hang on the password question.

The installer asks for:

- **The address** the school's computers will type to reach EduTrust, for example `http://192.168.1.10/edutrust/public`. Use the server's network address (`ipconfig` on Windows, `ip a` on Linux), not `localhost`, or other computers will not load uploaded logos. With the document root on `public` (step 5), the address is `http://192.168.1.10`.
- **The database details**: host, name, user and password. It creates the database if it does not exist.

It then checks every PHP extension above and names any that is missing, writes `.env`, builds the screens, creates the tables and links storage. It finishes by printing a private link.

If an installation stops part-way, fix the problem and run the same command again. It never touches a school that already has accounts.

## 4. Create the school and its super admin

Open the link in a browser, on the server or any computer on the school's network:

1. Enter the school's name, code and levels. **Every student matricule starts with the code**, so agree it with the school first.
2. Create the super admin. This account creates all the others.

You arrive on the dashboard, signed in, with a list of what to set up next: the academic year, terms, sequences, subjects, classes, the intake batch and fees. Each item links to its screen, and **Configuration Health** shows the full list.

The link works once. If it gets lost, run `php artisan edutrust:install` again for a new one.

## 5. The web server

Only the `public` folder may be served. Everything else in the project folder is private: `.env` holds the database password and the application key, and `storage` holds the logs and pupils' documents.

- **Best:** point the web server's document root at the `public` folder, with `AllowOverride All` on Apache. On Windows with XAMPP, add a virtual host in `C:\xampp\apache\conf\extra\httpd-vhosts.conf`:

  ```
  <VirtualHost *:80>
      DocumentRoot "C:/xampp/htdocs/edutrust/public"
      <Directory "C:/xampp/htdocs/edutrust/public">
          AllowOverride All
          Require all granted
      </Directory>
  </VirtualHost>
  ```

  and the address becomes `http://192.168.1.10`.
- **Otherwise** (reached as `http://192.168.1.10/edutrust/public`): keep the `.htaccess` file that comes in the project folder. It sends every address outside `public` to the application, so `http://192.168.1.10/edutrust/.env` is refused. Do not delete it.
- The installer, and Configuration Health afterwards, ask the server for `.env`, `.git` and the log the way anyone on the network could, and stop or warn if any answers.
- Make the folders EduTrust writes to writable by the web server's user:

  ```
  sudo chown -R www-data:www-data storage bootstrap/cache
  ```

## 6. After installing

### Scheduler

The daily backup, late-fee fines, recurring entries, fee reminders and the EdutrustPay reports all run on the scheduler, which must run every minute.

Windows, in an administrator PowerShell:

```
schtasks /create /tn "EduTrust scheduler" /sc minute /mo 1 /ru SYSTEM /tr "C:\xampp\php\php.exe C:\xampp\htdocs\edutrust\artisan schedule:run"
```

Linux, in `crontab -e`:

```
* * * * * cd /var/www/edutrust && php artisan schedule:run >> /dev/null 2>&1
```

### Email

Until a mail server is set, emails only go to a log file. Add the school's `MAIL_*` settings to `.env`, and parent invitations, fee reminders and payslips are sent as soon as they are asked for. Configuration Health says when it is not set, and the parent's page keeps the invitation link to pass on by hand.

### EdutrustPay

Under **System Settings → EdutrustPay Reporting**, paste the console address, institution reference, key id and secret that the body gives you, then press **Test connection** and **Send reports now**. The test says which school the key belongs to, when the console tells it.

`php artisan edutrustpay:doctor` checks all of it from the command line: the key, the connection, the scheduler, and each part of the report for last month (or `edutrustpay:doctor 2026-09`). It sends no report.

**What is sent.** Three documents for each month: the monthly report, the daybook with the names on its lines, and the budget sheet. The page lists the parts of the monthly report and says of each one that is not sent why not:

- Fees billed, collected and owed, pupils and staff go from the start.
- Income, spending, cash, staff pay and suppliers' debts come from the school's own books, and go by themselves from the first posted entry of the month. There is nothing to switch on. A school that keeps no books here sends none, and the console says so.
- What pupils owed is what they owed at the end of that month, not today. A fee counts as billed from the day it was typed, or from its first receipt when it was typed later. A fee with no due date is aged from that day.
- Tax paid over or a supplier paid in a month since closed, and voided later: the daybook sent keeps the payment in its month and shows the money coming back on the day of the correction, as the books do. The Daybook page here drops it from the closed month.
- A fee receipt taken back after its month was closed stays in that month and comes off on the day it was taken back. If the payment was typed again with its real date, the old receipt counts only until the new one does, so that no month end sent counts it twice. It is recognised by the pupil, or by the same amount and day. Typed for another pupil with another amount or day, or typed before the first was taken back with another amount or day, both count until that day. A new receipt stands for one receipt taken back, never for several: for one of which at most one thing was changed, the pupil, the amount, or the day within the month, or else for one of those taken back last before it was typed. Where only the pupil is the same, nobody can tell a payment corrected from a late one of its own. It is then read in the way that leaves the month it is typed for nearest to what it was, which can be wrong. An example is 40,000 of 12 October typed again as 15,000 of 10 October and 25,000 of 5 November: it looks just like 25,000 typed again and 15,000 brought late. The 40,000 stays in October beside the 15,000 and comes off in November, so October is sent with 40,000 too much. If the receipt gave a credit that has been used since, take back the use of the credit and the receipt on the same day. Taken back a day before, the use stays in the closed months, and what pupils owed at their end is sent too low by that amount. The accounts and the pages here do not know that the two belong together. Where a month was opened again to type the new receipt, they hold both until the day the old one was taken back, and so does the daybook sent, because it must agree with the cash in the accounts.
- The budget sheet counts a supplier's bill on the day of the bill and a salary at its full cost, as the page here does; the daybook has both when they are paid. So the sheet sent has a few rows more: at the end of each section what is on no budget line, and a last part with loans and refunds, and with what was paid for salaries, taxes and bills less the cost counted above. Income less spending, less capital, less that last part is the daybook's money in less its money out. The fee line of the sheet has a receipt taken back and typed again as the page here has it, both until the day the first was taken back; where the daybook sent has it otherwise, the row "Counted in another month, or for another amount, in the daybook" in the last part takes the difference off.

**What the fee figures mean.**

- `collected`: all money received for fees and kept, up to the end of the month: money set against fees, money held as credit or paid ahead, and money paid before the school began to use the system (it was received). Using a credit is not receiving money again. A refund takes the money off on the day of the refund.
- `collection_rate`: the part of what was billed that has been paid: (expected less owed) divided by expected, between 0 and 1. Money paid ahead does not raise it.
- `cash_share`: of the money received with a known way of paying, the part in notes and coins; credit used and money from before the system are not in it.
- So collected less (expected less owed) is what was received and is set against no fee; the console shows exactly that. In the fee position of the year (`operational.fees`), expected less collected stays equal to owed less overpaid.
- When nothing was billed by the end of the month, what was billed, collected and owed, the rate and the share in cash are left out and the page says why. They are never sent as zeros. The fee position of the year still goes, and shows that nothing has been billed for it yet.

**When.** The page should say **Running**. It does a minute or two after the scheduler is set up; where the Windows Task Scheduler starts each reporting command by a task of its own, after the second hourly delivery. A command run once by hand does not count: the page then says **Not known yet**. Each night the school looks at this month, this school year, the one before it and every month it ever sent, and sends only what is new or has changed. The current month is marked provisional until it ends; its debts are as old as they are on the day it is sent, and it goes once more when it is over. A month of a school that keeps books is final once its month is closed in the accounts; without books, ten days after it ends.

What was collected is counted from the beginning. A receipt entered today and dated in April therefore changes April and every month since, and all of them go again, closed months too. The newest console asks about it once: where only the running totals of the closed months after it changed, they are not asked about one by one. The answer is the late receipt. A closed month whose own income, spending or daybook changed is asked about by itself, and an older console asks about each month. An expense or an entry dated back changes its own month and the cash every later month starts from, so those go again as well.

**When something goes wrong.** Under each branch, **Preparing the reports** says how the last run went and why it failed. A job that failed, or was missed because the computer was off, is tried again during the day by the hourly delivery, and the console is told in the daily check-in. That goes at 05:30, or with the first hourly delivery of the day from 06:00 on where the computer is off then. A month whose records were removed from this system is left on the console as it was sent. If they were removed on purpose, run that job for the month with `--allow-empty`, for example `php artisan edutrustpay:daybook 2025-09 --allow-empty`. If it is the accounting entries that are gone, daybooks and budget sheets that would change because of it stay as they were sent too; `php artisan edutrustpay:report 2025-09 --allow-empty` for each month without entries says that this is meant, and the rest follows the next night. With several branches, something recorded while **All Branches** is chosen belongs to none of them: the report and the daybook of that month stay as they were sent, and the page says which records need their branch.

Something counts as received, or as refused, only when the console itself says so. Without internet everything waits here and is tried again every hour, however long that lasts. The same if another page answers, such as the sign-in page of a hotspot: open a web page on the server, sign in to the network, and press **Send reports now**. The same when the console asks to slow down (it takes 60 items a minute): the rest goes with the next hourly deliveries. If the school is switched off on the console, the page says so; what there is to send waits, however long it lasts, and goes by itself once the console's administrator has switched the school on. The key stays as it is.

After an update of EduTrust, always run `php artisan migrate`: without the new tables, nothing is sent.

### A school reached through a tunnel

If the school is reached from outside through Cloudflare Tunnel or a similar service, the tunnel program normally runs on the server itself, and nothing needs setting.

If it runs on a different computer, add that computer's address to `.env`, keeping the first two:

```
TRUSTED_PROXIES=127.0.0.1,::1,192.168.1.20
```

Then run `php artisan config:clear`. Without it, payments over the tunnel fail with "The server could not be reached", because the browser blocks the page's own requests.

### Opening EduTrust as an app

On each office computer, open EduTrust in Google Chrome and sign in once. Then:

- **Through the tunnel (an `https` address):** click the install icon at the right of the address bar, or open the menu ⋮ and choose **Install EduTrust**.
- **On the school network (an `http://192.168…` address):** open the menu ⋮ → **Cast, save and share** → **Create shortcut**, and tick **Open as window**.

EduTrust then opens from a desktop or taskbar icon in its own window, without the browser's address bar. The icon is the school's logo if one is set in School Settings.

### Backups

Once the scheduler runs (see above), EduTrust makes one backup a day: a zip with the database and the uploaded files, in `storage/app/backups`. Sign in as the super admin, open **System Settings → Backups** and:

- choose a **second folder**: a USB disk, a second disk, or a folder that Google Drive or OneDrive sends to the internet. A backup that is only on the server is lost with it. With Google Drive choose **Mirror files** in its settings and give the folder on `C:`; its own drive letter exists only for the person signed in, and the daily backup does not see it.
- press **Back up now**, then **Try it**, which reads the backup back into a database of its own and counts the rows.

Every backup of the last 7 days is kept, then the last one of each month for six months, and never fewer than the newest seven. The dashboard warns the super admin when backups are late, failed or not copied, when the disk fills up, and when the clock of the computer is wrong.

Keep a copy of `.env` somewhere else. It is not in the backups, and without its `APP_KEY` the saved e-mail and EdutrustPay passwords have to be typed again.

To put a backup back, on this computer or on a new one where EduTrust is installed:

```
php artisan edutrust:restore "E:\EduTrust backups\edutrust_my-school_2026-12-24_160000_1a2b3c4d.zip"
```

It reads the backup through and loads it into a second database first, so a damaged file changes nothing. It keeps what is there now, as far as it can still be read, and asks before replacing it. EduTrust is closed meanwhile and opens again when its database is whole. At the end it asks for the last number in the receipt book, so that no receipt number is given out twice; the same can be set in **School Settings**. If `mysqldump` is not found, set `MYSQL_BIN` in `.env` to the folder it is in; `BACKUP_FOLDER` moves the backups of the server elsewhere.

## 7. Updating a school

Back up first, then in the EduTrust folder:

```
git pull
composer install --no-dev
php artisan migrate --force
npm ci
npm run build
php artisan optimize:clear
php artisan edutrustpay:doctor
```

The last command is for a school that reports to a body. The first line of its answer must say `contract 1.11`. If it names an older one, delete the folder `vendor/edutrustpay`, run `composer install --no-dev` again, and check once more.

**The first update to contract 1.11.** During the night after it, closed months may go to the body's console once more: collected, owed and the share paid in cash are now worked out as section 6 says. The console asks about it: once where only the running totals changed, or about each month if it is an older one. Nobody changed anything in the books, and the answer is the update. Tell the body beforehand.

## If the super admin is locked out

There is no password reset by email yet. On the server, run:

```
php artisan edutrust:reset-admin
```

It gives the account a temporary password, which has to be changed at the first sign-in.

## For developers

Copy `.env.example` to `.env`, set `APP_ENV=local` and `APP_DEBUG=true`, then run `composer install`, `php artisan edutrust:install`, and `composer run dev`.

`php artisan test` runs the tests on an in-memory database.

`packages/reporting-contract` is a copy of the same package in the EdutrustPay repository, kept here so a clone installs on its own. Copy it again when the contract changes. Its own tests: `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php packages/reporting-contract/tests`.
