# START HERE — Clone on another laptop (ready for demo)

Follow these steps **in order**. Do not skip MySQL.

## Prerequisites (install once)

1. **XAMPP** with PHP 8.3+ and MySQL  
2. **Composer**  
3. **Node.js 20+**  
4. Start **MySQL** in the XAMPP Control Panel  

## Setup (one command)

```bash
git clone https://github.com/imranshabbir-developer/etpb-regularization.git
cd etpb-regularization
```

Or if you already cloned: `git pull`

Then double-click **`setup-laptop.bat`**  
(or run: `powershell -ExecutionPolicy Bypass -File .\setup-laptop.ps1`)

That script will:

- copy `.env.example` → `back-end/.env`
- create MySQL database `etpb_regularization`
- `composer install` + `npm install`
- `php artisan key:generate` (only if `APP_KEY` is empty)
- **replace this laptop’s database** with `database/snapshot` (exact records, accounts, uploaded files from the last save)  
  - any older data already on that laptop is wiped from `etpb_regularization`  
  - a backup of the previous records is written under `back-end/storage/app/private/db-backups/` first  
  - if there is no snapshot, it falls back to `migrate:fresh --seed`
- `npm run build`
- verify seed / snapshot counts
- print login details

If MySQL root has a password, put it in `back-end/.env` as `DB_PASSWORD=...` and re-run the script.

## Run

```bash
cd back-end
php artisan serve --port=8000
```

Open: **http://127.0.0.1:8000**

## Login (demo)

**All officers — password:** `Etpb@2026#Change`

| Email | Role |
|---|---|
| `chairman@etpb.gov.pk` | Chairman (charts + reports) |
| `secretary@etpb.gov.pk` | Secretary (charts + reports) |
| `admin.lhr@etpb.gov.pk` | Administrator (approvals) |
| `do.lhr@etpb.gov.pk` | District Officer / Deputy Administrator |
| `legal.lhr@etpb.gov.pk` | Legal Officer |

| Applicant | Password |
|---|---|
| `demo.applicant@example.com` | `Demo#Portal2026` |
| `imran.shabbir@example.com` | `Imran@Portal2026` |
| `sohan.lal@example.com` | `Sohan#Portal2026` |

Full list: [`ACCOUNTS.md`](ACCOUNTS.md)  
**End-to-end flow (Word):** [`docs/ETPB_Application_End_to_End_Flow.docx`](docs/ETPB_Application_End_to_End_Flow.docx)  
**Cycle (markdown):** [`docs/APPLICATION_COMPLETE_CYCLE.md`](docs/APPLICATION_COMPLETE_CYCLE.md)

## Current workflow (short)

- Applicant files (basic step-1 **or** full 6-step form) → **District Officer (Deputy Administrator)** of the **property district**
- No separate Accounts fee gate / Dealing Assistant desk in this deployment
- DO: scrutiny → inspection → rent → notice → arrears → forwards to Administrator
- Administrator approves → DO executes agreement + regularization order → **REGULARIZED**

**Routing rule:** choose the correct property district (Lahore DO only sees Lahore).

## Moving between laptops (keep the same data and accounts)

| On the laptop you worked on | On the other laptop |
|---|---|
| 1. Double-click **`save-data.bat`** | 1. `git pull` |
| 2. `git commit -m "Update data snapshot"` | 2. Double-click **`setup-laptop.bat`** |
| 3. `git push` | 3. `php artisan serve --port=8000` |

`save-data.bat` writes every record, account and uploaded file to `database/snapshot/`.  
`setup-laptop.bat` **loads that snapshot and replaces** the other laptop’s app database (after a local backup).

To restore a backup from that laptop:

```bash
cd back-end
php artisan etpb:data-import --from="<that backup folder>" --force
```

## Reload the seeded demo only (wipe snapshot data too)

```bash
cd back-end
php artisan migrate:fresh --seed --force
php tools/verify-seed.php
```

## What migrations / seeders include

- All Laravel migrations under `back-end/database/migrations` → full schema  
- Seeders: reference data, geography, roles/permissions, users, applicants, trimmed demo cases  
- Portable snapshot: `database/snapshot/` (preferred on another laptop)  
- Language packs: `back-end/lang/en.json` + `back-end/lang/ur.json`

You should **not** need to invent data by hand before the demo.
