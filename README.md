# EduTrust

School management for Cameroonian schools, powered by I-NNOVA.

This guide is for the technician installing EduTrust on a school's server, from a bare machine to a school ready to use.

1. [Choose the server](#1-choose-the-server)
2. [Windows: run the installer](#2-windows-run-the-installer)
3. [Linux](#3-linux)
4. [Create the school and its super admin](#4-create-the-school-and-its-super-admin)
5. [The web server](#5-the-web-server)
6. [After installing](#6-after-installing)
7. [Updating a school](#7-updating-a-school)
8. [XAMPP](#8-xampp)
9. [Moving a school from XAMPP](#9-moving-a-school-from-xampp)

## 1. Choose the server

- **One Windows computer at the school:** use [setup.ps1](#2-windows-run-the-installer). It sets up PHP, Apache and MariaDB as Windows services that start with the computer.
- **A small computer that does nothing else:** Ubuntu Linux is the steadiest choice. See [Linux](#3-linux).
- **A demonstration or a training on your own laptop:** `setup.ps1 -Rehearse`, or [XAMPP](#8-xampp).

Do not run a school on XAMPP. Its makers say it is for development only: anybody at the computer can open the whole database without a password, and when Windows shuts down while MySQL runs from the XAMPP window, the database can be damaged.

EduTrust needs:

- PHP 8.2 or newer (8.4 recommended: PHP 8.2 gets no more security fixes after 31 December 2026), with these extensions on: `bcmath`, `ctype`, `dom`, `fileinfo`, `gd`, `iconv`, `mbstring`, `openssl`, `pdo_mysql`, `simplexml`, `tokenizer`, `xml`, `xmlreader`, `xmlwriter`, `zip`, `zlib`
- MariaDB (11.4 recommended) or MySQL
- Apache or Nginx
- Composer 2, Git, and Node.js 20.19, 22.12 or newer
- Internet access during the installation

It is tested on PHP 8.2 with MariaDB 10.4, and on PHP 8.4 with MariaDB 11.4.

## 2. Windows: run the installer

The same way as I-NNOVA POS, which was set up like this on a real computer on 27 December 2026. The database (MariaDB), the web server (Apache with PHP) and the tunnel (cloudflared) run as Windows services: they start with the computer, before anybody signs in.

The computer needs Windows 10 or 11 (64-bit) with its updates, an up-to-date browser, and the internet. No XAMPP, no Git, nothing else. Where the power often goes off, use a laptop: its battery keeps the school running.

Open **PowerShell as administrator** for every step (right-click Start → Terminal (Admin)). Copy the lines from this page.

### A new school

```powershell
cd $env:TEMP
curl.exe -fLO https://raw.githubusercontent.com/Atangabua-Obed-Destine/edutrustshsm/main/install/windows/setup.ps1
powershell -ExecutionPolicy Bypass -File setup.ps1 -New
```

It takes 15 to 45 minutes, depending on the internet. If the connection drops, run the last line again: it carries on.

1. If it asks for the **tunnel key**: paste it (see "Remote access" below), or press Enter. Without a tunnel EduTrust works inside the school only; the tunnel can be added any day. With a key it then asks for the school's internet address, for example `st-johns-college.i-nnovapos.uk`.
2. It ends with a green **READY** and a **link**. Open the link on this computer, name the school and make its super admin ([step 4](#4-create-the-school-and-its-super-admin)). The link works once. If it is lost, run the last line again: it gives a new one, until the school exists.
3. In the router, reserve this computer's address (DHCP reservation): the other computers use it.
4. Restart the computer, do not sign in, and open EduTrust from another computer of the school: `http://<this computer's address>/edutrustshsm/public`.
5. [Connect the school to EduTrustPay](#connect-the-school-to-edutrustpay), then sign in and finish the set-up.

To give another address to the computers, add for example `-Url http://192.168.1.10/edutrustshsm/public`. To give the internet address without being asked, add `-Hostname st-johns-college.i-nnovapos.uk`.

### Remote access

1. On the Cloudflare page: Networking → Tunnels → create a tunnel (Cloudflared), and give it the name of the school. One tunnel for each school; two schools never share one.
2. In its **Routes**, add a published application: the subdomain (for example `st-johns-college`), the domain, **no path**, service `HTTP`, `localhost:80`.
3. Copy the command shown for Windows. Paste it when the setup asks for the tunnel key, or run the setup again later and paste it then.

A tunnel that says "locally managed" was made from a computer: it takes no routes on that page. The setup gives it its route by itself.

The school then opens from anywhere at `https://st-johns-college.i-nnovapos.uk/edutrustshsm/public`.

### Connect the school to EduTrustPay

The school sends its reports to its body's EduTrustPay console by itself, over ordinary HTTPS. That does not need the tunnel. The tunnel lets the people of the body (the general bursar) open the school's own pages from the console.

1. **On the console** (whoever manages the body's console): add the school as an institution of the body, system **EduTrust**, how it runs **Installed on a computer at the institution**, and as **Address of its system** the school's internet address, for example `https://st-johns-college.i-nnovapos.uk/edutrustshsm/public`. Issue its key. The page shows four values once (console address, institution reference, key id, secret) with the steps: print it or copy them.
2. **On the school's EduTrust**, as the super admin: **System Settings → EdutrustPay Reporting**, paste the four values, tick **Send reports for this branch**, **Save**, then **Test connection** and **Send reports now**.
3. On this computer, in PowerShell: `cd C:\edutrust\www\edutrustshsm` then `php artisan edutrustpay:doctor`. It must end with "All checks passed". See [EdutrustPay](#edutrustpay) for what each line says.
4. **For the general bursar:** an account on the console for the body, and an account in each school (made by its super admin under User Accounts) to open the school's pages from the console's links.

From then on the school reports by itself every night, and the console shows the general bursar each school's month, fees, daybook and who is behind.

### A school already on XAMPP: move it

On the **old** computer (MySQL running in XAMPP), with a USB disk, here `E:`:

```powershell
cd $env:TEMP
curl.exe -fLO https://raw.githubusercontent.com/Atangabua-Obed-Destine/edutrustshsm/main/install/windows/save-old.ps1
powershell -ExecutionPolicy Bypass -File save-old.ps1 -To E:\edutrust-save
```

It must end with a green **SAVED**. The old drive is already out of its computer? Connect it to the new one, look up its letter (here `F:`) and add `-Old F:\xampp`: nothing is written on it. Copy `E:\edutrust-save` to a second disk, and keep the old drive untouched for a month.

On the **new** computer:

```powershell
cd $env:TEMP
curl.exe -fLO https://raw.githubusercontent.com/Atangabua-Obed-Destine/edutrustshsm/main/install/windows/setup.ps1
powershell -ExecutionPolicy Bypass -File setup.ps1 -From E:\edutrust-save
```

It keeps the school's settings (and with them the EduTrustPay key and the tunnel), and must end with a green **READY**. Then check the last receipts and today's totals, restart the computer without signing in, and open the school from a phone on mobile data.

### What it sets up

| | |
|---|---|
| Services | `EduTrustDB` (database, this computer only), `EduTrustWeb` (port 80), `Cloudflared` (the tunnel) |
| Every minute | The task `EduTrust every minute`: daily backup, reminders, reports to EduTrustPay |
| The program | `C:\edutrust\www\edutrustshsm` |
| Backups | `C:\edutrust\backups` (administrators only). Choose a USB disk as second folder under System Settings → Backups |
| Database password | `C:\edutrust\database-root-password.txt` (administrators only) |
| When something fails | `C:\edutrust\logs`, `C:\edutrust\data\database.log`, and `storage\logs` in the program |

### If something is wrong

| | |
|---|---|
| Error 500 on every page after the first setup | Download setup.ps1 again and run it again: the data is kept |
| Empty page or 503 from outside, but it works inside | The tunnel has no route: run the setup again |
| Other computers cannot open it | Settings → Network & internet → the network → **Private network**; and reserve this computer's address in the router |
| The general bursar's console says the school is not reporting | `php artisan edutrustpay:doctor` in the program's folder says why |

### Later

| | |
|---|---|
| Update EduTrust | `cd C:\edutrust\www\edutrustshsm` then `php artisan edutrust:update` |
| See the services | `Get-Service EduTrustDB, EduTrustWeb, Cloudflared` |
| Restart them | `Restart-Service EduTrustWeb` (or the other names) |

**To rehearse on a laptop** without services, in another folder and on other ports: `powershell -ExecutionPolicy Bypass -File setup.ps1 -New -Rehearse -Root C:\edutrust-try -WebPort 8091 -DbPort 3391`.

The older installer (`Install-EduTrust.ps1`, `Update-EduTrust.ps1`, `Install-Tunnel.ps1`) is still in `install\windows` but is no longer used for new schools.

## 3. Linux

### Prepare Ubuntu or Debian

```
sudo apt update
sudo apt install apache2 mariadb-server git unzip composer curl acl \
  php php-cli php-mysql php-gd php-zip php-mbstring php-xml php-bcmath php-curl php-intl
sudo a2enmod rewrite && sudo systemctl restart apache2
curl -fsSL https://deb.nodesource.com/setup_24.x | sudo -E bash -
sudo apt install nodejs
```

The last two lines bring Node.js: the one that comes with Ubuntu or Debian is often too old. Check that `php -v` shows 8.2 or newer and `node -v` shows 20.19, 22.12 or newer.

### Get the code

```
sudo mkdir /var/www/edutrust
sudo chown $USER /var/www/edutrust
git clone https://github.com/Atangabua-Obed-Destine/edutrustshsm.git /var/www/edutrust
cd /var/www/edutrust
composer install --no-dev
```

Run Composer inside the cloned folder and do not delete anything from it: it installs the EdutrustPay package from the repository's own `packages/reporting-contract` folder.

Both you and the web server write in two of its folders, you when you update and the web server every day:

```
sudo setfacl -R -m u:www-data:rwX,u:$USER:rwX storage bootstrap/cache
sudo setfacl -R -d -m u:www-data:rwX,u:$USER:rwX storage bootstrap/cache
```

A server set up with an older version of this guide needs these two lines once, before its next update.

### Make the database user

Put a long password of your own in the place of `A-LONG-PASSWORD`, letters and digits only:

```
sudo mariadb -e "CREATE USER 'edutrust'@'localhost' IDENTIFIED BY 'A-LONG-PASSWORD'; GRANT ALL PRIVILEGES ON \`edutrust%\`.* TO 'edutrust'@'localhost';"
```

### Point the web server at EduTrust

Write this in a new file, `sudo nano /etc/apache2/sites-available/edutrust.conf`:

```
<VirtualHost *:80>
    DocumentRoot "/var/www/edutrust/public"
    php_value upload_max_filesize 64M
    php_value post_max_size 72M
    php_value memory_limit 512M
    php_value max_input_vars 10000
    <Directory "/var/www/edutrust/public">
        AllowOverride All
        Require all granted
    </Directory>
    <Directory "/var/www/edutrust/public/storage">
        AllowOverride None
    </Directory>
</VirtualHost>
```

The four `php_value` lines let parents send photos of receipts, and let long mark sheets be saved: without them PHP refuses a photo of more than 2 MB. A server set up with an older version of this guide needs them too.

Turn the file on in the place of Ubuntu's own page:

```
sudo a2dissite 000-default
sudo a2ensite edutrust
sudo systemctl reload apache2
```

### Run the installer

```
php artisan edutrust:install
```

It asks for:

- **The address** the school's computers will type to reach EduTrust, for example `http://192.168.1.10`. Use the server's network address (`ip a`), not `localhost`, or other computers will not load uploaded logos.
- **The database details**: host `127.0.0.1`, port `3306`, name `edutrust` (it must begin with `edutrust`), and the user `edutrust` with the password you have just made. Not `root`, which MariaDB on Linux refuses to a web server. The installer creates the database.

It then checks every PHP extension above and names any that is missing, writes `.env`, builds the screens, creates the tables and links storage. It finishes by printing a private link.

If an installation stops part-way, fix the problem and run the same command again. It never touches a school that already has accounts.

## 4. Create the school and its super admin

Open the link in a browser, on the server or any computer on the school's network:

1. Enter the school's name, code and levels. **Every student matricule starts with the code**, so agree it with the school first.
2. Create the super admin. This account creates all the others.

You arrive on the dashboard, signed in, with a list of what to set up next: the academic year, terms, sequences, subjects, classes, the intake batch and fees. Each item links to its screen, and **Configuration Health** shows the full list.

The link works once. If it gets lost, run the installer again for a new one.

## 5. The web server

Only the `public` folder may be served. Everything else in the project folder is private: `.env` holds the database password and the application key, and `storage` holds the logs and pupils' documents.

- **With the Windows installer** this is done.
- **On Linux** this was done [before the installer](#point-the-web-server-at-edutrust).
- **When the whole project folder is in a web folder** (reached as `http://192.168.1.10/edutrust/public`): keep the `.htaccess` file that comes in the project folder. It sends every address outside `public` to the application, so `http://192.168.1.10/edutrust/.env` is refused. Do not delete it.
- The installer, and Configuration Health afterwards, ask the server for `.env`, `.git` and the log the way anyone on the network could, and stop or warn if any answers.

## 6. After installing

### Scheduler

The daily backup, late-fee fines, recurring entries, fee reminders and the EdutrustPay reports all run on the scheduler, which must run every minute.

The Windows installer has set it up: look for **EduTrust scheduler** in the Task Scheduler of Windows.

Linux, in `sudo crontab -u www-data -e`, the list of the web server's user. In your own or root's, the backups would not be made, or EduTrust could not read them:

```
* * * * * cd /var/www/edutrust && php artisan schedule:run >> /dev/null 2>&1
```

### Email

Until a mail server is set, emails only go to a log file. Add the school's `MAIL_*` settings to `.env` (`C:\EduTrust\app\.env` with the Windows installer), and parent invitations, fee reminders and payslips are sent as soon as they are asked for. Configuration Health says when it is not set, and the parent's page keeps the invitation link to pass on by hand.

### EdutrustPay

Under **System Settings → EdutrustPay Reporting**, paste the console address, institution reference, key id and secret that the body gives you, tick **Send reports for this branch** and press **Save**. Then press **Test connection** and **Send reports now**. The test says which school the key belongs to, when the console tells it.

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

What was collected is counted from the beginning. A receipt entered today and dated in April therefore changes April and every month since, and all of them go again, closed months too. The console asks about each closed month that changed. The answer is the late receipt, and one answer can be given to all of them. An expense or an entry dated back changes its own month and the cash every later month starts from, so those go again as well.

**When something goes wrong.** Under each branch, **Preparing the reports** says how the last run went and why it failed. A job that failed, or was missed because the computer was off, is tried again during the day by the hourly delivery, and the console is told in the daily check-in. That goes at 05:30, or with the first hourly delivery of the day from 06:00 on where the computer is off then. A month whose records were removed from this system is left on the console as it was sent. If they were removed on purpose, run that job for the month with `--allow-empty`, for example `php artisan edutrustpay:daybook 2025-09 --allow-empty`. If it is the accounting entries that are gone, daybooks and budget sheets that would change because of it stay as they were sent too; `php artisan edutrustpay:report 2025-09 --allow-empty` for each month without entries says that this is meant, and the rest follows the next night. With several branches, something recorded while **All Branches** is chosen belongs to none of them: the report and the daybook of that month stay as they were sent, and the page says which records need their branch.

Something counts as received, or as refused, only when the console itself says so. Without internet everything waits here and is tried again every hour, however long that lasts. The same if another page answers, such as the sign-in page of a hotspot: open a web page on the server, sign in to the network, and press **Send reports now**. The same when the console asks to slow down (it takes 60 items a minute): the rest goes with the next hourly deliveries. If the school is switched off on the console, the page says so; what there is to send waits, however long it lasts, and goes by itself once the console's administrator has switched the school on. The key stays as it is.

After an update of EduTrust, always run `php artisan migrate`: without the new tables, nothing is sent.

To know in one go whether the school will report, on the school's computer:

```
C:\EduTrust\edutrust edutrustpay:doctor
```

(`php artisan edutrustpay:doctor` on XAMPP or Linux; add a month such as `2026-11` to look at that one, `--offline` when there is no internet.) It says whether reporting is switched on, the console address, the institution reference, the key id (never the secret), whether the console answers and accepts the key, whether the scheduler runs, what waits in the outbox or was refused, when each kind of report last got through, what the month's report would hold, as counts, which parts are not sent and why, and any job that failed in the last nights. Each line starts with `OK`, `!!` (worth reading, reports still go) or `NO` (blocks reporting). When the scheduler is not running it prints the command that starts it. It ends with "All checks passed" or the number of problems, and its exit code is not 0 when something blocks reporting.

Reporting needs only outbound HTTPS from the school's computer, not the [tunnel](#a-school-reached-through-a-tunnel).

### The licence

A school works for 30 days from the first day EduTrust is opened. After that it needs a code for the school year, and the code works without internet.

1. In EdutrustPay, open **Licences**, then the school, and download its **list of codes**. Bring that file on a USB disk or send it by email.
2. On the school's EduTrust, sign in as the super admin, open **Settings → Licence** and load the file. This is done once for each computer that runs EduTrust. The same from the command line: `php artisan licence:load "E:\my-school.licence"`.
3. Type the code of the year on the same page.

The file holds no code that can be read out of it, so it may stay with the school. The codes themselves are only in EdutrustPay.

EduTrust reminds the school 30 days before the end, and goes on working 30 days after it. Then it can only be read: everybody still signs in and sees everything, but nothing can be added or changed until a code is entered. Backups go on.

### A school reached through a tunnel

Parents and staff outside the school reach its EduTrust through a Cloudflare Tunnel: a small program, `cloudflared`, runs on the school's computer as a Windows service and keeps a connection open to Cloudflare. Nothing is opened in the school's router, and the school needs no fixed internet address.

**EdutrustPay does not need the tunnel.** The reports to the body go out from the school over ordinary HTTPS, like a web page being opened. A school without a tunnel, or with a tunnel that is down, still reports. Check reporting with `edutrustpay:doctor` (see [EdutrustPay](#edutrustpay)).

**1. In the Cloudflare dashboard** (once per school, about five minutes; the domain, for example `i-nnovapos.uk`, must already be in the Cloudflare account):

1. Open [one.dash.cloudflare.com](https://one.dash.cloudflare.com) → **Networks** → **Tunnels** → **Create a tunnel** → **Cloudflared**.
2. Name it after the school, for example `st-johns-college-kumba`, and save.
3. On the next page choose **Windows**. Cloudflare shows a command ending in a long text after `service install`: that long text is the **token**. Copy it. Do not run Cloudflare's command; the script below does it. Keep the token private: whoever has it can serve their own site at the school's address.
4. **Next**, then add a **public hostname**: subdomain `st-johns-college` (for example), domain `i-nnovapos.uk`, path empty. Service: type **HTTP**, URL **`localhost:80`**. Save.

One tunnel and one hostname for each school. Two schools never share a tunnel or a token.

**2. On the school's computer**, in PowerShell opened as administrator:

```
powershell -ExecutionPolicy Bypass -File C:\EduTrust\app\install\windows\Install-Tunnel.ps1 -Hostname st-johns-college.i-nnovapos.uk
```

On XAMPP, the path of the script is `C:\xampp\htdocs\edutrust\install\windows\Install-Tunnel.ps1`. It asks for the token (paste it; nothing shows), then:

- checks that EduTrust opens on this computer;
- finds `cloudflared`. When it is missing it says where to get it and stops: `winget install --id Cloudflare.cloudflared --exact --scope machine`, or the 64-bit `.msi` from [Cloudflare's downloads page](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/). Add `-InstallCloudflared` and the script fetches it itself (with winget, or Cloudflare's signed installer);
- installs the **Cloudflared** service with the token, starting with Windows and starting again after a crash;
- asks cloudflared whether it knows where to send visitors. A tunnel first made on a computer with `cloudflared tunnel create` (an old school moving from XAMPP may have one) still gets a token and "Healthy" on the Cloudflare page, but no route, and everybody would get an empty 503. Only then does the script write `route.yml` beside `cloudflared.exe` (visitors go to `http://localhost`) and give it to the service. A tunnel with routes on the Cloudflare page keeps those;
- writes `APP_URL=https://st-johns-college.i-nnovapos.uk` (with `/edutrust/public` after it on XAMPP) and `TRUSTED_PROXIES=127.0.0.1,::1` in `.env`, keeping a copy of the old file as `.env.before-tunnel-<date>`, and clears the saved configuration;
- opens `https://st-johns-college.i-nnovapos.uk/login` from the computer itself and checks it answers, with links in `https`.

It is safe to run twice: what is right already is left alone. A service that runs **another** tunnel is replaced only with `-Replace`. To see what it would do without changing anything, add `-DryRun`. To check later that the tunnel still works, add `-TestOnly`.

**Afterwards:** from a phone on mobile data (not the school's Wi-Fi), open the school's address and sign in. Send parents their invitations while EduTrust is open at that `https` address, because the link in an invitation is the address you are working at. `APP_URL` is where the button in fee reminders and WhatsApp messages leads. On the school's network EduTrust still opens at its usual `http://192.168...` address.

If the installer is run again with a new `-Address`, it puts the school-network address back in `APP_URL`: run `Install-Tunnel.ps1` again after it.

**The tunnel must lead to EduTrust and to nothing else:** `http://localhost:80`. **On a computer with XAMPP** the same tunnel also opens `/phpmyadmin`, and with it the whole database, to the internet, because XAMPP takes a visitor from the tunnel for somebody sitting at the computer. The script refuses to go on while phpMyAdmin answers. From a phone on mobile data, open the school's address followed by `/phpmyadmin`: if anything but "not found" appears, [close it](#8-xampp) the same day.

**When a page works on the school's computer but not through the tunnel:**

| What you see | What it is | What to do |
|---|---|---|
| Cloudflare page "error 1033", or the script says 530 | The tunnel is not connected | `Get-Service Cloudflared` must say Running. If it does, the token is not the one of this tunnel: run the script again with `-Replace` and the right token |
| "Bad gateway" (502) | The tunnel reaches nothing on this computer | In the Cloudflare dashboard the hostname's service must be **HTTP** and **localhost:80**, not HTTPS, not another port |
| "Not found" (404) for every page | The path does not match | The hostname's path in Cloudflare must be empty. On XAMPP the address ends in `/edutrust/public` |
| The page opens without colours, or forms and payments fail with "The server could not be reached" | Mixed content: the page asks for `http://` addresses and the browser blocks them | `TRUSTED_PROXIES` in `.env` must hold `127.0.0.1,::1`; `ASSET_URL` should be empty. Run the script again, it puts both right |
| Links in e-mails or WhatsApp messages lead to `http://192.168...` or `localhost` | `APP_URL` is the school-network address | Run the script again |
| Sign-in works through the tunnel but no longer on the school's network | `SESSION_SECURE_COOKIE=true` in `.env` | Remove that line |

If the tunnel program runs on a different computer of the school (not recommended), add that computer's address to `TRUSTED_PROXIES`, keeping the first two:

```
TRUSTED_PROXIES=127.0.0.1,::1,192.168.1.20
```

Without it, payments over the tunnel fail with "The server could not be reached", because the browser blocks the page's own requests.

### Opening EduTrust as an app

On each office computer, open EduTrust in Google Chrome and sign in once. Then:

- **Through the tunnel (an `https` address):** click the install icon at the right of the address bar, or open the menu ⋮ → **Cast, save and share** → **Install EduTrust…**.
- **On the school network (an `http://192.168…` address):** open the menu ⋮ → **Cast, save and share** → **Install page as app…** → **Install**.

EduTrust then opens from a desktop or taskbar icon in its own window, without the browser's address bar. The icon is the school's logo if one is set in School Settings.

### Backups

Once the scheduler runs (see above), EduTrust makes one backup a day: a zip with the database and the uploaded files, in `C:\EduTrust\backups` with the Windows installer and in `storage/app/backups` otherwise. Sign in as the super admin, open **System Settings → Backups** and:

- choose a **second folder**: a USB disk, a second disk, or a folder that Google Drive or OneDrive sends to the internet. A backup that is only on the server is lost with it.
  - With the Windows installer, make that folder straight on a disk, not inside Documents, Desktop or another folder under `C:\Users`: Windows closes those to the server. For Google Drive, make `C:\EduTrust Google Drive`, then in the settings of Google Drive choose **Add folder** and pick it.
  - Close that folder before you use it: a new folder on a disk can be read and emptied by everybody who signs in to the computer, and a backup holds everything. In PowerShell as administrator, with the Windows account that runs Google Drive in the place of `ADA`:

    ```
    mkdir "C:\EduTrust Google Drive"
    icacls "C:\EduTrust Google Drive" /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-19:(OI)(CI)M' 'ADA:(OI)(CI)M'
    ```

    For a folder on a second disk, the same without the last part. A USB disk is protected only by being locked away.
  - With XAMPP and Google Drive, choose **Mirror files** in its settings and give the folder on `C:`; its own drive letter exists only for the person signed in, and the daily backup does not see it.
  - On Linux, give the disk a fixed place that the web server may write in. `lsblk -f` shows the disk's UUID. Make the place with `sudo mkdir /mnt/edutrust-backups`, add this line to `/etc/fstab`, and run `sudo mount -a`, also each time the disk is plugged in again:

    ```
    UUID=XXXX-XXXX /mnt/edutrust-backups auto uid=33,gid=33,umask=007,nofail 0 0
    ```

    33 is the number of the web server's user. For a disk formatted as ext4, write `defaults,nofail` in the place of `uid=33,gid=33,umask=007,nofail`, and after mounting run `sudo chown www-data /mnt/edutrust-backups`.
- press **Back up now**, then **Try it**, which reads the backup back into a database of its own and counts the rows.

Every backup of the last 7 days is kept, then the last one of each month for six months, and never fewer than the newest seven. The dashboard warns the super admin when backups are late, failed or not copied, when the disk fills up, and when the clock of the computer is wrong.

Keep a copy of `.env` somewhere else. It is not in the backups, and without its `APP_KEY` the saved e-mail and EdutrustPay passwords have to be typed again.

To put a backup back, on this computer or on a new one where EduTrust is installed:

```
C:\EduTrust\edutrust edutrust:restore "E:\EduTrust backups\edutrust_my-school_2026-12-24_160000_1a2b3c4d.zip"
```

In the place of `C:\EduTrust\edutrust`, write `php artisan` on XAMPP and `sudo -u www-data php artisan` on Linux, in the EduTrust folder. The same goes for the other commands in this guide. On Linux, copy the zip to `/tmp` first: the web server's user cannot read a USB disk that somebody else opened.

It reads the backup through and loads it into a second database first, so a damaged file changes nothing. It keeps what is there now, as far as it can still be read, and asks before replacing it. EduTrust is closed meanwhile and opens again when its database is whole. At the end it asks for the last number in the receipt book, so that no receipt number is given out twice; the same can be set in **School Settings**. If `mysqldump` is not found, set `MYSQL_BIN` in `.env` to the folder it is in; `BACKUP_FOLDER` moves the backups of the server elsewhere.

## 7. Updating a school

### Windows (setup.ps1), XAMPP and Linux

In the program's folder (`C:\edutrust\www\edutrustshsm` with setup.ps1), in PowerShell as administrator:

```
php artisan edutrust:update
```

It makes a backup first and changes nothing if the backup fails. Then it gets the new code (`git pull`), installs new libraries when they changed, closes EduTrust while the tables are updated, clears what was kept ready, and opens EduTrust again. If the tables cannot be updated, EduTrust stays closed: put right what it names and run it again, or put the backup back with `edutrust:restore`. On Linux, run it as the web server's user: `sudo -u www-data php artisan edutrust:update`.

The screens come built with the code: no Node.js and no `npm run build` at the school. **Once only**, on a school that built its own screens before 29 December 2026, delete the folder `public\build` before the first update, or `git pull` refuses to overwrite it.

**A school that reports to a body:** run `php artisan edutrustpay:doctor` after the update. The first line of its answer must say `contract v1.11`. If it says that an older one is still in use, delete the folder `vendor/edutrustpay`, run `composer install --no-dev` again, and check once more.

**The first update to contract 1.11.** During the night after it, closed months may go to the body's console once more: collected, owed and the share paid in cash are now worked out as section 6 says. The console asks about each of these months, says that the system was updated, and marks them one step less serious. Nobody changed anything in the books; the answer is the update, and one answer can be given to all of them. Let the server deliver everything within two weeks of the update: what arrives later is asked about as a change like any other. Tell the body beforehand.

A school set up with the older installer (`C:\EduTrust\app`) updates with `Update-EduTrust.ps1` in `install\windows`, as before.

## 8. XAMPP

For a demonstration, or a school that is on it already until it [moves](#9-moving-a-school-from-xampp).

1. Install the newest [XAMPP](https://www.apachefriends.org) with PHP 8.4, Composer, Node.js and Git for Windows.
2. Turn on `gd`, `intl` and `zip`, which XAMPP leaves off. Open `C:\xampp\php\php.ini` (XAMPP Control Panel → Apache → Config → PHP (php.ini)), remove the `;` at the start of these lines, save, and restart Apache:

   ```
   extension=gd
   extension=intl
   extension=zip
   ```

   Without the first and the last `composer install` stops with an error such as `requires ext-gd`, and the Excel exports cannot work.
3. Start Apache and MySQL in the XAMPP Control Panel. Then, in `C:\xampp\htdocs`, get the code and install it:

   ```
   git clone https://github.com/Atangabua-Obed-Destine/edutrustshsm.git edutrust
   cd edutrust
   composer install --no-dev
   php artisan edutrust:install
   ```

   The address is `http://192.168.1.10/edutrust/public`, and the database user `root` without a password. Use PowerShell or Command Prompt rather than Git Bash, which can hang on the password question.
4. Set up the scheduler, in Command Prompt as administrator:

   ```
   schtasks /create /tn "EduTrust scheduler" /sc minute /mo 1 /ru SYSTEM /tr "C:\xampp\php\php.exe C:\xampp\htdocs\edutrust\artisan schedule:run"
   ```

If a school works on it, even for a short time:

- **Close phpMyAdmin.** In `C:\xampp\apache\conf\extra\httpd-xampp.conf`, put a `#` before the line `Alias /phpmyadmin "C:/xampp/phpMyAdmin/"`, and restart Apache. `http://localhost/phpmyadmin` must then say "not found".
- **Make Apache and MySQL services:** in the XAMPP Control Panel, opened as administrator, click the red cross on the left of each, which turns it into a green tick. Windows then stops them properly when it shuts down.

## 9. Moving a school from XAMPP

Choose an hour when nobody works. The school loses nothing: everything is in the backup, and XAMPP stays as it is until you remove it.

1. In EduTrust on XAMPP, bring the school to the newest version ([step 7](#linux-and-xampp)). Write down the number of pupils, the last receipt and the balance of each cash box and bank: the old EduTrust cannot be opened beside the new one. Then **System Settings → Backups → Back up now**, and **Try it** on that backup.
2. Copy the zip to a USB disk, and a copy of the old `.env` with it.
3. On the same computer: stop Apache and MySQL in the XAMPP Control Panel, and if there is a green tick on the left of either, click it, so that it does not start again with Windows.
4. Run the [Windows installer](#2-windows-run-the-installer). Do not open the link it prints.
5. Put the backup in place:

   ```
   C:\EduTrust\edutrust edutrust:restore "E:\edutrust_my-school_2026-12-24_160000_1a2b3c4d.zip"
   ```
6. Open `C:\EduTrust\app\.env` as administrator and copy these lines from the old `.env`, in the place of the new ones: `APP_KEY`, which opens the saved e-mail and EdutrustPay passwords, and every `MAIL_*`, `EDUTRUSTPAY_*` and `TRUSTED_PROXIES` line. A line that the new file does not have goes at its end. If the old `APP_URL` is an `https` address, copy it too, without `/edutrust/public` at the end.
7. Sign in, and compare the number of pupils, the last receipt and the balances with what you wrote down. Choose the second folder for the backups again.
8. The address of EduTrust is shorter now: `http://192.168.1.10`, without `/edutrust/public`. Make the icon on each computer again. If there is a tunnel, point it at `http://localhost:80`.
9. So that addresses people have saved still open, write these lines in a new file `C:\EduTrust\config\extra.conf`, as administrator, and run `Restart-Service EduTrustWeb`. `edutrust` is the name the folder had in `htdocs`:

   ```
   RewriteEngine On
   RewriteCond %{HTTP:X-Forwarded-Proto} =https
   RewriteRule ^/edutrust/public(?:/(.*))?$ https://%{HTTP_HOST}/$1 [R=302,L]
   RewriteRule ^/edutrust/public(?:/(.*))?$ /$1 [R=302,L]
   ```

Keep XAMPP and the zip for a month, then uninstall XAMPP. Do not start its MySQL meanwhile: it would take the port of the new database.

### When the old computer no longer works

Windows does not start, the disk was taken out, XAMPP's MySQL will not start, or all that was kept is an `.sql` file and the `.env`. Nothing is written on the old drive.

1. Connect the old drive to a working computer (USB case or second bay) and note its letter in This PC, for example `F:`. In PowerShell as administrator, with the EduTrust code on this computer:

   ```
   powershell -ExecutionPolicy Bypass -File C:\EduTrust\app\install\windows\Save-OldSchool.ps1 -To E:\school-save -Old F:\xampp
   ```

   It copies the old database folder to `C:\edutrust-old-database`, opens the copy on port 3395, and saves `database.sql` (checked to its last line), `storage-app` (pictures, logos, receipts, documents) and `env.txt` (the old `.env`) in `E:\school-save`. If the old XAMPP is on this computer and its MySQL still runs, leave out `-Old`. Copy `E:\school-save` to a second disk before anything else: it holds passwords and pupils' data.
2. If the school only kept an `.sql` file and the `.env`, there is nothing to run here: use that file below, without `--files`. The pictures and documents are then missing.
3. Run the [Windows installer](#2-windows-run-the-installer). Do not open the link it prints.
4. Make a backup out of what was saved, then put it in place. Find the last number in the receipt book first: receipts given out after the database was saved must not be numbered twice.

   ```
   C:\EduTrust\edutrust edutrust:pack-old "E:\school-save\database.sql" --files="E:\school-save\storage-app" --school="St John's College"
   C:\EduTrust\edutrust edutrust:restore "E:\school-save\edutrust_st-johns-college_2026-12-27_192726_moved.zip" --last-receipt=4512
   ```

   `pack-old` reads the database through first and stops on a file that was cut short. `restore` brings an older EduTrust up to date once the backup is in place.
5. Go on with steps 6 to 9 above, with the lines of `env.txt` as the old `.env`.
6. When the school is checked, delete `C:\edutrust-old-database`. Keep the old drive and `E:\school-save` for a month.

**To go back to XAMPP**, in PowerShell as administrator:

```
Stop-Service EduTrustWeb, EduTrustDatabase
Set-Service EduTrustWeb -StartupType Disabled
Set-Service EduTrustDatabase -StartupType Disabled
```

Then start Apache and MySQL in the XAMPP Control Panel, and make its scheduler again ([XAMPP](#8-xampp), step 4; answer yes when Windows asks to replace the task). What was typed in the new EduTrust meanwhile is not in the old one. To try the move again, run the Windows installer once more: it turns its services on again.

## If the super admin is locked out

There is no password reset by email yet. On the server, run:

```
C:\EduTrust\edutrust edutrust:reset-admin
```

It gives the account a temporary password, which has to be changed at the first sign-in.

## For developers

Copy `.env.example` to `.env`, set `APP_ENV=local` and `APP_DEBUG=true`, then run `composer install`, `php artisan edutrust:install`, and `composer run dev`.

`php artisan test` runs the tests on an in-memory database.

`packages/reporting-contract` is a copy of the same package in the EdutrustPay repository, kept here so a clone installs on its own. Copy it again when the contract changes. Its own tests: `vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php packages/reporting-contract/tests`.
