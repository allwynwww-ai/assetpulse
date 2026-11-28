# AssetPulse — Fixed Asset Management

Multi-tenant fixed asset register for Indian manufacturers. It follows Schedule II (Companies Act 2013) and is ready for Ind AS 16.
Stack: Laravel 13, PHP 8.4, MariaDB/MySQL (default) or PostgreSQL, Breeze (Blade), Tailwind 3, Alpine, Chart.js, PhpSpreadsheet (Excel), dompdf (PDF) and endroid/qr-code.

## Run it

```bash
sudo service mariadb start && sudo service php8.4-fpm start && sudo service nginx start
cd /workspace/assetpulse
composer install && npm install && npm run build      # production assets, no Vite dev server needed
php artisan migrate:fresh --seed
php artisan storage:link
chmod -R 777 storage bootstrap/cache
```

Nginx serves `public/` at **http://localhost:8080**.

**Verification.** `scripts/verify.sh` runs about 330 HTTP and database checks against a freshly seeded database and exits non-zero on any failure. Because it writes test data (an asset, a transfer, a work order, a disposal, and an Oct-2026 run that it posts and then reverses), reseed afterwards. It covers:
- every page for every role;
- export content types;
- hand-computed SLM, WDV, UOP and low-value figures;
- period locks;
- tenant isolation.

`php artisan test` runs the PHPUnit suite. It uses the `assetpulse_test` database and includes the depreciation calculator unit tests.

## Databases: MySQL (default) and PostgreSQL

MySQL/MariaDB stays the default for local work. The same code runs on PostgreSQL 13+ (the Render deployment uses it). Set `DB_CONNECTION=pgsql` plus `DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`, or set a single `DB_URL=postgresql://user:pass@host:5432/db`.

- Driver-specific SQL lives in `app/Support/Sql.php`: month and day date arithmetic, `YYYY-MM` bucketing, and a CASE-based replacement for MySQL's `FIELD()` ordering. Everything else uses the query builder.
- Search uses `whereLike`/`orWhereLike`, so it is case-insensitive on both drivers: `LIKE` with a case-insensitive collation on MySQL, and `ILIKE` on PostgreSQL.
- Reports aggregate with full `GROUP BY` lists, so PostgreSQL's strict grouping rules are satisfied.

**Testing on PostgreSQL locally.**

```bash
sudo pg_ctlcluster 17 main start
# point .env at pgsql (DB_CONNECTION=pgsql, DB_PORT=5432, ...), then:
php artisan migrate:fresh --seed && bash scripts/verify.sh
DB_CONNECTION=pgsql DB_PORT=5432 php artisan test     # uses the assetpulse_test database
```

`verify.sh` reads DB settings from exported environment variables first and from `.env` second. That lets you aim it at another database or container: `BASE=http://localhost:18080 DB_CONNECTION=pgsql DB_DATABASE=... bash scripts/verify.sh`.

## Deploying to Render (free tier, PostgreSQL)

`render.yaml` is a Render Blueprint. It defines:
- one **free Docker web service**, `assetpulse`, in Singapore, with health check `/up`;
- one **free PostgreSQL** database, `assetpulse-db`, in Singapore, reachable only from inside Render (`ipAllowList: []`).

The web service gets its connection details from the database through `fromDatabase`. `APP_KEY` is created with `generateValue`, and the entrypoint adds Laravel's `base64:` prefix to it.

1. Push this repository to GitHub or GitLab.
2. In Render: **New → Blueprint**, pick the repo, and click Apply. Render builds the `Dockerfile` and creates the database.
3. The first boot migrates and seeds the demo companies, because `DEMO_SEED=true`. Log in at the `onrender.com` URL with the demo logins below.

**Image** (`Dockerfile`, a multi-stage build):
- Composer stage: production vendor only (`--no-dev`).
- Node 22 stage: Vite and Tailwind build.
- Runtime: `php:8.4-fpm-bookworm` with nginx. Extensions: pdo_pgsql, pdo_mysql, gd, intl, zip, bcmath and opcache.
- nginx listens on `$PORT` (Render injects it; the default is 10000).

**Start-up** (`docker/entrypoint.sh`), in order:
1. Normalise `APP_KEY`.
2. `migrate --force`, retried while the database warms up.
3. `app:seed-if-empty`.
4. `storage:link`.
5. Config, route, view and event caches.
6. php-fpm and nginx.

SIGTERM stops both processes gracefully.

**Seeding.** `app:seed-if-empty` does nothing once any user exists. With `DEMO_SEED=true` it loads the demo data. With `DEMO_SEED=false`, set `ADMIN_EMAIL` and `ADMIN_PASSWORD` in the dashboard; it then creates only a platform Super Admin, who adds companies in the UI.

> ⚠️ **The demo logins all use the password `password` and are public in this README.** For anything other than a throwaway demo, set `DEMO_SEED=false` on a fresh database, or change every seeded password straight away.

**HTTPS.** Render terminates TLS at its proxy. `bootstrap/app.php` trusts proxy headers (`trustProxies('*')`), and `AppServiceProvider` forces `https://` URLs when `APP_ENV=production`. `SESSION_SECURE_COOKIE=true` is set in the Blueprint.

**Free-tier caveats.**
- **No persistent disk.** Asset photos and attachments go to `storage/app` inside the container, and **they are lost on every redeploy, restart or spin-down**. For real use, move to a paid instance with a Render Disk mounted at `/var/www/html/storage/app`, or switch the `public`/`local` disks to S3-compatible storage.
- **Free web services sleep after about 15 minutes without traffic.** The next request waits roughly a minute while the container boots and re-runs migrations, which are quick no-ops.
- **The Blueprint's free Render PostgreSQL expires 30 days after creation** and has no managed backups. The live app now uses a Neon Postgres database (AWS Singapore, free plan) instead. Take backups with the in-app Super Admin download described under [Database backups](#database-backups).
- Free instances have 512 MB of RAM and a shared CPU. php-fpm is capped at 6 children, and big PDF or Excel exports are slower than locally.
- `QUEUE_CONNECTION=sync` and `MAIL_MAILER=log`: there is no worker on the free tier, and mail is written to the logs.

**Trying the image locally.**

```bash
docker build -t assetpulse .
docker run --rm --network host -e PORT=18080 -e APP_KEY="$(openssl rand -base64 32)" \
  -e DB_CONNECTION=pgsql -e DB_URL=postgresql://appuser:appdev_local@127.0.0.1:5432/assetpulse_docker \
  -e DEMO_SEED=true -e APP_ENV=staging -e APP_URL=http://localhost:18080 assetpulse
```

Use `APP_ENV=staging` for plain-HTTP local testing, because `production` forces https URLs.

## Database backups

A signed-in **Super Admin** can download a full SQL dump from **Download DB backup** (`/superadmin/database-backup`), also linked from the Platform menu and the companies list. The route is limited to `auth` plus `role:super_admin`. Each download writes a `backup_downloaded` entry to the platform audit log.

The dump is generated **inside the web service** with `pg_dump` (plain SQL, `--no-owner --no-acl`). Production is Neon Postgres 17 in AWS Singapore. A developer machine or agent box cannot open a direct Postgres connection to Neon (the sandbox egress proxy does not forward the Postgres protocol), so this in-app route is the supported backup method rather than running `pg_dump` from the box.

The file starts with a comment header (generated time in IST, per-table row counts, assets per company) followed by the schema and data (`CREATE TABLE`, and `COPY` from `pg_dump` or `INSERT INTO` from the PHP fallback). Restore it into a Postgres 17 database with `psql`, after dropping and recreating the `public` schema if the target is not empty.

## Opening register import

**Asset register → Import** (company admin). Download the template (`/assets/import/template`): one row per asset, with the company's category, location, department, cost centre and vendor codes on a **Lists** sheet, and drop-downs for method and shift. Upload the filled file (.xlsx, .xls or .csv, up to 5,000 rows, 5 MB). Every row is checked against the company's masters: unknown codes, bad dates, duplicate asset codes, salvage ≥ cost, opening accumulated depreciation above cost − salvage, and a missing opening balance date. The preview lists each error by row. **Commit** creates all rows in one database transaction, so nothing is saved unless every row is valid, and writes an `imported` audit-log entry. Blank asset codes are auto-numbered. Blank salvage, life and method values take the category defaults. Depreciation starts the day after the opening balance date. Opening imports skip the approval workflow because they are a one-time takeover by the company admin.

## Email alerts and daily jobs

**What is sent:** one daily digest email per user, covering:
- warranty, insurance and AMC expiry (at 60, 30 and 7 days before, and on the expiry day)
- PM tasks due within their alert window, or overdue
- approvals waiting on you
- spare parts at or below reorder level

Approval requests and decisions are emailed immediately. Each milestone is emailed once: `alert_logs` de-duplicates them, so a missed day never causes a repeat or a gap. The same items also appear in the app on **Alerts** (`/alerts`) and in the bell.

**Who gets it:** each user sets their own preferences under **Profile → Email alerts** (a master switch plus four categories). By default, admins and asset managers get every category, and viewers get none.

**How it runs (the free Render plan has no cron):**
1. The container starts `php artisan schedule:work` (turn it off with `RUN_SCHEDULER=false`). It runs `app:daily` every hour from 07:00 to 22:00 IST. `app:daily` is idempotent per day, so the first time the instance is awake after 07:00 the day's jobs run, and later runs that day are skipped.
2. A free instance sleeps after about 15 minutes without traffic. To guarantee a daily run, set `CRON_TOKEN` (any long random string) on the Render service. Then have a free external scheduler (cron-job.org, UptimeRobot or a GitHub Actions `schedule:`) call `https://<app>/cron/daily?token=<CRON_TOKEN>` once a day, for example at 07:05 IST. You can also send the token in the `X-Cron-Token` header. The endpoint returns 404 while `CRON_TOKEN` is unset.
3. Other ways to run the jobs: `php artisan app:daily [--company=ID] [--force]`, or **Alerts → Run daily jobs now** (company admin). On a paid plan, a Render Cron Job running `php artisan app:daily` works as well.

**Mail settings (Render → Environment):** `MAIL_MAILER` defaults to `log`, which writes emails to the service log and delivers nothing. To deliver email, set:
`MAIL_MAILER=smtp`, `MAIL_HOST` (e.g. smtp.gmail.com, smtp.zoho.in, email-smtp.ap-south-1.amazonaws.com, smtp-relay.brevo.com), `MAIL_PORT` (587, or 465), `MAIL_SCHEME` (leave empty for STARTTLS on 587; `smtps` for 465), `MAIL_USERNAME`, `MAIL_PASSWORD` (an app password or SMTP key), `MAIL_FROM_ADDRESS` (a sender verified with that provider) and `MAIL_FROM_NAME=AssetPulse`. To check delivery, use **Alerts → Send me a test**.

## Auto work orders from PM schedules

Each PM schedule has **Raise work orders automatically** (on by default) and **Raise WO days before due** (default 3). The daily job, or **PM schedules → Raise due WOs**, creates a preventive work order with these rules:
- **Calendar PMs** get a work order once `next_due_date` falls within the lead days.
- **Meter PMs** (running hours or shots) get one once the units since the last service reach the interval, or once the forecast due date falls within the lead days.
- **Work order contents:** the PM's title, checklist, vendor and assignee. Priority is *high* if the PM is already overdue.
- **No duplicates:** nothing is created while the schedule has an open, in-progress or on-hold work order. A unique index on (company, schedule, `pm_due_date`) also allows only one work order per due date, even if two runs overlap.
- **Next occurrence:** completing the work order rolls the schedule forward as before, and the next occurrence gets its own work order.

Auto work orders are marked **AUTO · PM** in the list (filter with `?auto=1`). They also appear in the PM email digest.

## Approval workflows (maker-checker)

**Approvals → Approval rules** (company admin) has one rule each for **asset additions** (amount = cost), **transfers** (amount = NBV) and **disposals** (amount = NBV at the disposal date). Each rule has:
- an on/off switch
- a "from amount" threshold
- a level-1 approver role
- an optional level-2 role, with its own threshold

**How a request works:**
- **Raising it:** at or above the threshold, the form creates a *pending* request, numbered `APR/2627/0001`, and nothing changes in the register. The approvers are emailed straight away, the request shows in their **Approvals → Waiting for me** inbox and the bell, and it appears in the daily digest until it is decided.
- **Applying it:** on final approval, the action is applied in one transaction with the same checks as a direct posting (period lock, dates, disposed asset). The maker is recorded as requester or creator, and the approver as approver.
- **Rejecting it:** this needs a comment. Both outcomes are emailed to the maker.

**Rules that keep the control intact:**
- The maker can never approve their own request.
- One person cannot approve both levels.
- A level's role is a minimum: a Company Admin may approve an Asset Manager level.
- A request that nobody could approve is refused when it is raised.
- An approver who is the only person able to approve level 2 is not allowed to take level 1.
- While a transfer or disposal is pending, no other transfer or disposal can be raised for that asset. The asset page shows a banner.
- The maker or a company admin can cancel a pending request.

**Demo setup:** Precision Polymers has these rules:
- additions of ₹10 lakh or more need an Asset Manager, plus a Company Admin from ₹50 lakh
- transfers of ₹50 lakh NBV or more need an Asset Manager
- disposals of ₹1 lakh NBV or more need an Asset Manager, plus a Company Admin from ₹10 lakh

It also has a second approver, `plant@precisionpolymers.in` (Plant Head, Asset Manager), and three pending requests raised by Sneha Patil.

## Journal export (Tally XML / CSV)

**Accounting → Journal export** (Company Admin and Asset Manager) builds double-entry journals for a date range:
- **Depreciation:** one voucher for each posted or finalised run, dated the period end. It debits the depreciation expense ledger and credits accumulated depreciation, summed by category.
- **Disposals:** completed disposals. The voucher debits accumulated depreciation, sale proceeds receivable and any loss on sale. It credits the asset ledger at gross block, disposal expenses payable and any profit on sale.
- **Capitalisation:** new assets, dated the capitalisation date. The voucher debits the asset ledger and credits the vendor's ledger (or Capital Creditors). Opening-balance takeover assets are not re-journalised.

**Preview and download:**
- The preview shows each voucher, a debit-equals-credit check, and the list of ledgers used.
- Download as **Tally XML** (TallyPrime `ENVELOPE / IMPORTDATA / VOUCHER`, voucher type *Journal*) or as **CSV** (date, voucher type, number, source, ledger, debit, credit, narration).
- Each depreciation run page also has *Tally XML* and *Journal CSV* buttons.
- Every download is written to the audit trail.

**Ledger names:**
- Set them under **Journal export → Ledger mapping** (Company Admin): company defaults, plus asset, accumulated depreciation and expense ledgers for each category.
- A blank field falls back to the category's GL code, and then to the default name.
- The names must exactly match the ledgers in Tally. Create them in Tally first, then import via **Gateway of Tally → Import → Transactions**.
- Importing the same file twice creates duplicate vouchers, so export each period once.

## Spare-parts inventory

**Operations → Spare parts** is the maintenance stores. Each part has:
- a code and name
- a category
- a unit
- a minimum (safety) level and a reorder level
- a reorder quantity
- a preferred supplier and a bin

Stock is held **per location**.

On a part's page, Company Admins and Asset Managers can post the following. Everyone else can view.

| Posting | What it does |
|---|---|
| **Receive** | Takes quantity, unit cost, supplier and invoice/GRN, and re-averages the **moving average cost**. |
| **Issue** | Issues to an open work order at the moving average. The value is **added to the WO's parts cost**, and the WO page also has a quick *Parts from stores* issue form. |
| **Return** | Returns unused parts from a WO, up to what was issued. The value comes off the WO's parts cost. |
| **Count** | Records a physical count, and the difference is posted as an adjustment. |
| **Transfer** | Moves stock between locations. |

**Records and checks:**
- Every posting gets a number (`STK/2627/0001`) in the **stock ledger**, with quantity, rate, value and the running balance at that location. The ledger can be filtered by part, location, type and date.
- Stock can never go negative.
- A WO can't be completed with a parts cost lower than the value issued from stores.

**Low-stock alerts:**
- Parts at or below the reorder level (or the minimum) show in the list filter, the sidebar badge and the bell.
- They are also included in the daily email digest under the *Spare-parts stock* preference, once per low-stock episode. The part alerts again after the next receipt if it runs low again.

**Demo setup:** Precision Polymers has eight demo parts, with heaters and seals issued to an open WO and a few parts below reorder level.

## Income-tax block-of-assets book

**Configuration → Income-tax blocks** (Company Admin) defines the blocks with their Appendix I rates, for example Plant & machinery 15%, Computers 40%, Furniture & fittings 10% and Buildings 10%. Each block is flagged for **additional depreciation u/s 32(1)(iia)** if it qualifies.
- Each **asset category** maps to a block.
- An **asset** can override its block, mark itself not eligible for additional depreciation (e.g. second-hand machinery), and carry an **opening tax WDV**.
- Taken-over assets without an opening tax WDV fall back to book NBV at go-live.

**Accounting → Income-tax book** computes every financial year from the first one up to the chosen year. Each block is worked out like this:

| Item | Rule |
|---|---|
| Opening WDV | Opening WDV + additions − sale proceeds of assets of the block sold in the year |
| Normal depreciation | Full rate on (opening + additions used ≥ 180 days − sales), plus half rate on additions used < 180 days. Sales reduce the full-rate part first. |
| Additional depreciation | 20% of the cost of new eligible plant & machinery, or 10% if used < 180 days. The other 10% is carried to the next year and shown as brought forward. It is capped at the WDV. |
| Block below nil | Short-term capital gain u/s 50(1), with WDV nil and no depreciation |
| Block ceases (all assets sold) with WDV left | Short-term capital loss u/s 50(2) |

**Saving and storage:**
- *Compute & save* (Admin or Asset Manager) stores the block-years.
- It also stores a **per-asset IT book**, which allocates the block's normal depreciation to the assets still in it; additional depreciation is asset-specific.
- Each asset's **IT accumulated depreciation and tax WDV** are stored in their own columns. The Companies Act book, runs and entries are never touched.
- The page flags when the register has changed since the last save.

**Reports** (Reports → Income tax, Excel / PDF):
- **Form 3CD clause 32(a)** schedule
- **IT additions with put-to-use dates**
- **Income-tax asset book**
- **Deferred tax summary**: book NBV vs tax WDV by block, opening and closing DTL/(DTA) at the company tax rate, and the P&L charge. The default rate is 25.168% (s.115BAA), and it can be changed on the page.

**Limitations:**
- GST/forex/subsidy adjustments (cl. 32(a)(iii)) are shown as nil.
- Cost is the asset's original cost.
- Assets acquired before the first FY in the system must carry an opening tax WDV, or they use book NBV.

**Demo setup:** Precision Polymers is seeded with five blocks and FY 2024-25 to 2025-26 computed.

## Logins (password for all: `password`)

- plant@precisionpolymers.in: Plant Head (Asset Manager). This is the demo second approver.

| Role | Email | Company |
|---|---|---|
| Super Admin | superadmin@assetpulse.test | Platform. Use **Companies → Enter** to work inside a company |
| Company Admin | admin@precisionpolymers.in | Precision Polymers Pvt Ltd, Pune |
| Asset Manager | assets@precisionpolymers.in | Precision Polymers |
| Viewer / Auditor (read-only) | auditor@precisionpolymers.in | Precision Polymers |
| Company Admin (isolation test) | admin@acme.test | Acme Test Industries Ltd |

## What each role can do
- **Super Admin:**
  - Creates and edits companies. Creating a company also provisions its system masters and its first Company Admin.
  - Sees all users and the platform audit log.
  - "Enters" a company to work on that company's data.
- **Company Admin:**
  - Full CRUD on every master and on users for their own company.
  - Edits the company profile.
  - Full access to the asset register.
- **Asset Manager:** creates, edits, deactivates and restores assets and manages attachments. Masters are read-only.
- **Viewer / Auditor:** read-only everywhere, including the audit log. Any write attempt returns 403.

## Design notes
- **Tenancy:**
  - Every business table has a `company_id` column.
  - The `BelongsToCompany` trait adds a global `CompanyScope` and fills `company_id` automatically.
  - The scope fails closed: an authenticated request with no company context sees no rows.
  - Form Requests check every foreign key with `existsInCompany`, so IDs from another tenant are rejected.
  - Route model binding is scoped, so URLs pointing at another tenant's records return 404.
- **Audit:** the `Auditable` trait records created, updated, deactivated and restored events (plus logins). Each record holds old and new values, the user, IP, user agent, URL and timestamp. You can see it on every show page under History, and under Configuration → Audit Log.
- **Soft deletes:** "Deactivate" soft-deletes a record and "Restore" brings it back. A master can't be deactivated while assets still reference it.
- **Asset code:** the category prefix plus a sequence per company, e.g. `IMM-0007`. Sequences use row locks. Type a code on the form to override it.
- **Money:** amounts are stored as `decimal(18,2)` and shown in Indian digit grouping (₹12,34,567.00).
- **Opening balances:** the seeded assets put to use before 1 Apr 2024 carry SLM opening accumulated depreciation as of 31 Mar 2024. NBV = cost − accumulated depreciation.

## Modules

### Depreciation (`/depreciation`)
**Methods.**
- **SLM** = (cost − residual) / life.
- **WDV** = rate × opening WDV. The rate comes from the method master (Schedule II rate, 1 − (residual/cost)^(1/n), e.g. 31.2344% for 8 years at 5%).
- **UOP** = (cost − residual) × units used / total capacity. Units come from `units_consumed`, i.e. meter readings.

**Proration.**
- Proration is by days: days in the period ÷ days in the financial year (365 or 366).
- The first period starts on the put-to-use (capitalisation) date.
- A period that crosses a financial-year boundary is split per FY.
- WDV takes its opening value at the FY start. In the year of capitalisation the base is cost.

**Guards.**
- The charge never takes NBV below residual.
- Depreciation stops at the end of useful life, and the last charge trues the asset up to exactly residual.
- An asset whose cost is at or below the run parameter's low-value threshold (default ₹5,000) is charged in full down to residual in its first period.
- Disposed, scrapped, CWIP and inactive assets are skipped.
- Assets that are Under Maintenance keep depreciating (Schedule II is time-based).

**Workflow.**
1. **Preview:** a dry run that shows the line items and validation messages.
2. **Post:** writes the entries and updates the asset balances.
3. **Finalize** (Company Admin only): creates a period lock.

**Locks and corrections.**
- Only the newest run that is not finalized can be **reversed**. Reversing soft-deletes the entries and restores the balances.
- A locked period refuses:
  - a new run;
  - back-dated transfers or disposals;
  - edits to cost, capitalisation date, life or method.
- Only a Company Admin can **unlock** a period, and the unlock needs a reason. The run then returns to "posted".
- Runs must be continuous (no gaps or overlaps) and cannot be for a future period.
- Every action is written to the audit log, and each entry stores its calculation details (base, rate, days, FY split).

### Transfers (`/transfers`)
- A transfer moves an asset between location, department, cost centre or custodian. Each one gets a document number (`TRF/2627/0001`) and is kept in the history on the asset page.
- Transfers cannot be future-dated and cannot fall in a locked period. They also cannot be dated before the asset's last transfer.
- **Cost-centre split.** Each entry is tagged with the asset's cost centre, location and department as they stood in that period, so back-dated history keeps reporting correctly. When a transfer marked "affects depreciation" falls mid-period, the entry also records a day-based split of the charge between the old and new cost centres. The run screen flags these entries as "split".

### Maintenance (`/pm-schedules`, `/work-orders`)
**PM schedules.**
- A PM schedule can run every N **days**, **months** or **running hours**.
- For hours-based schedules, the next-due date comes from the current meter reading and the average daily hours.
- Completing a PM work order rolls `last_done` and `next_due` forward automatically.
- Overdue PMs and PMs due within their alert window appear on the dashboard. The sidebar shows a badge with the count.

**Work orders.**
- Work orders can be preventive, breakdown, corrective or inspection. Each one tracks priority, assignee, vendor, labour, parts and external costs, downtime and root cause.
- An open **breakdown** sets the asset to **Under Maintenance**. Completing or cancelling the last open breakdown sets it back to Active.

### Disposal (`/disposals`)
Disposal types are sale, scrap, write-off, donation, theft/loss and insurance claim.

**Preview.** Before you confirm, the screen shows:
- the pro-rata depreciation from the last run up to the disposal date;
- NBV at the disposal date;
- **P/L = (proceeds − disposal cost) − NBV**.

**On confirm.**
- The pro-rata charge is posted as a "disposal" depreciation run.
- The asset becomes **Disposed** or **Scrapped** and is read-only: no edits, transfers, work orders or deletion.
- Its PM schedules are deactivated and its open work orders are cancelled.
- Disposals dated inside a locked period are refused.

### Dashboard and reports
**Dashboard.**
- KPIs: gross block, NBV, accumulated depreciation, FY-to-date depreciation, asset count, maintenance alerts and disposals this FY.
- Charts: monthly depreciation, NBV by category, assets by location, and maintenance cost.
- Lists of recent runs, upcoming and overdue PMs, and open breakdowns.

**Reports** (`/reports`). Each report takes filters for date or FY, category, location, cost centre and status, and exports to **Excel (.xlsx)** or **PDF**. The PDF export is capped at 1,500 rows; use Excel for larger results. The reports are:
- Asset register
- Assets by location
- Assets by category
- Depreciation detail (per asset per period)
- Depreciation summary (Schedule II style: opening, additions, deductions and closing, for both gross block and depreciation)
- Asset movement (transfers)
- Maintenance history
- Disposal register (with P/L)
- Audit trail

### Roles (Phase 2 additions)
| Action | Admin | Asset Manager | Viewer |
|---|---|---|---|
| View runs, transfers, maintenance, disposals, reports and exports | ✓ | ✓ | ✓ |
| Preview, post or reverse a depreciation run | ✓ | ✓ | – |
| Finalize a run or unlock a period | ✓ | – | – |
| Transfers, PM schedules, work orders, disposals | ✓ | ✓ | – |

## Seeded data (Precision Polymers Pvt Ltd)
- **Assets.** 49 assets across 13 categories, put to use between 2016 and Oct-2026. They include IMMs, moulds, auxiliaries, utilities, the tool room, QA equipment, IT, vehicles and furniture. Methods:
  - Cap Closure mould: **WDV**.
  - EV Connector mould: **UOP** (1.5 million shots).
  - Vernier caliper: low-value (₹4,800).
  - Everything else: SLM.
- **Depreciation.** Runs every month from **Apr-2024 to Sep-2026** in the order a real user would post them:
  - Apr-2024 to Aug-2026 are finalized and locked (29 locks).
  - Sep-2026 is **posted** and not finalized, so you can try finalizing it or reversing it.
  - Oct-2026 is open.
- **Transfers.** 7 transfers, including a temporary move and return of a mould to the tool room.
- **Disposals.**
  - Tata 407: scrapped Dec-2024, gain ₹33,250.
  - Tata Intra V30: sold Feb-2026, loss ₹50,756.30, after pro-rata depreciation of ₹2,814.21.
- **Maintenance.**
  - 14 PM schedules (days, months and running hours) with about 90 completed PM work orders.
  - Breakdowns with downtime and costs.
  - Overdue PMs (two on the seed date; more fall due as days pass).
  - An open breakdown that keeps the EV Connector mould *Under Maintenance*.
- **Totals.** Live gross block ₹26,61,83,800 · NBV ₹17,41,95,214.28 · FY 2026-27 depreciation (Apr–Sep) ₹84,66,848.59.
- **Isolation tenant.** A second company, Acme, has its own runs, a transfer, a PM, a work order and a disposal, all marked "ACME Secret". This lets you check that nothing leaks between tenants.

## Judgement calls
- **Proration basis.** Proration is by days rather than by month, and leap years use 366 days. The engine cuts periods by calendar month and splits any period that crosses a financial year.
- **WDV rate.** The WDV rate comes from the method master, not per asset. This mirrors how Schedule II rates are applied.
- **Low-value assets.** Low-value treatment is a threshold on the run parameter. It is not a separate method.
- **Shift basis.** The shift basis (single, double or triple, giving factors of 1, 1.5 or 2) is set on the run parameter and applies to the whole run. The seed uses single shift.
- **Under Maintenance.** Assets keep depreciating while Under Maintenance.
- **Disposal and the period lock.** A disposal posts its own small run, which is finalized together with the period lock. Disposals are therefore always dated after the last posted periodic run.
- **Reversal order.** Only the latest run can be reversed, which keeps balances consistent. To correct an older period, reverse the later runs first.
- **Unlocking.** Unlocking needs a reason and is audited. It does not delete anything.

## Known gaps
- No maker-checker approval on transfers or disposals; they take effect immediately.
- No per-asset shift tracking (shift basis applies to the whole run), impairment (Ind AS 36), revaluation or Income-Tax-Act block depreciation (the book is "companies_act" only).
- No partial disposal or splitting an asset into components.
- PDF exports are capped at 1,500 rows.
- Reports run synchronously; there are no queued exports.
- No email or notification delivery for PM alerts; they appear in the app only.
