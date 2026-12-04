# Follow-up CRM API (Laravel 12 + Swagger)

REST API for the **Lead Generation & Follow-up** Android (Kotlin) app.
Laravel 12 · MySQL (`followup-kotlin` on XAMPP) · Sanctum token auth · L5-Swagger (OpenAPI 3) · OpenSpout (Excel/CSV).

| | URL |
|---|---|
| Swagger UI | http://localhost/followup-api-kotlin/public/api/documentation |
| API base | http://localhost/followup-api-kotlin/public/api |
| From the Android emulator | http://10.0.2.2/followup-api-kotlin/public/api |
| From a phone on the same Wi-Fi | http://&lt;PC-LAN-IP&gt;/followup-api-kotlin/public/api |

Demo login (seeded): **admin@example.com / password**

## Setup

```bash
composer install
cp .env.example .env && php artisan key:generate   # already done here
# .env → DB_DATABASE=followup-kotlin, DB_USERNAME=root, DB_PASSWORD=
php artisan migrate --seed          # or migrate:fresh --seed to reset demo data
```

Start Apache + MySQL in XAMPP and open the Swagger UI. Click **Authorize** and paste the
`token` returned by `POST /api/auth/login`.

`L5_SWAGGER_GENERATE_ALWAYS=true` rebuilds the docs on every page load. For production, set it to
`false` and run `php artisan l5-swagger:generate` after each change.

## Endpoints

All endpoints except `options`, `auth/register` and `auth/login` need `Authorization: Bearer <token>`.
Each user sees only their own leads; another user's record returns 404.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/options` | Dropdown values: sources, statuses, priorities, call statuses |
| POST | `/api/auth/register` · `/api/auth/login` | Get a token |
| GET / POST | `/api/auth/me` · `/api/auth/logout` | Current user / revoke token |
| GET | `/api/dashboard` | Total leads, today's / completed / pending / overdue follow-ups, today's list, recent leads |
| GET | `/api/leads?search=&status=&priority=&source=&sort=` | List and search by name, company or phone (paginated) |
| POST | `/api/leads` | Add lead (including `next_followup_date` + `next_followup_time`) |
| GET / PUT / DELETE | `/api/leads/{id}` | Details with timeline / edit / delete |
| GET | `/api/leads/{id}/followups` | Follow-up history (timeline) |
| POST | `/api/leads/{id}/followups` | Add a note: date, time, note, `call_status` (+ optional next follow-up) |
| GET | `/api/followups?type=today\|upcoming\|overdue\|pending\|completed` | Follow-up module lists. `is_overdue: true` means show it in red |
| POST | `/api/followups/{id}/complete` | Mark completed. Auto-schedules the next follow-up |
| PUT / DELETE | `/api/followups/{id}` | Reschedule / cancel or delete a note |
| POST / GET / DELETE | `/api/followups/{id}/recording` | Upload or replace (multipart `recording`) / play or download (`?download=1`) / delete the call recording of a note |
| GET | `/api/followups/reminders?days=7` | Upcoming pending items, for scheduling local notifications on the phone |
| GET | `/api/followups/daily-summary` | Text and counts for the daily pending-follow-ups reminder |
| GET | `/api/leads/export?format=xlsx\|csv` | Download leads as Excel or CSV |
| POST | `/api/leads/import` (multipart `file`) | Import .xlsx / .csv. Matches on ID or mobile to update; blank cells never overwrite existing data |

### Follow-up rules
- A lead has at most **one pending follow-up**, mirrored in `leads.next_followup_at`.
  Completed follow-ups are the timeline notes.
- Completing a follow-up auto-schedules the next one unless you send `schedule_next=false` or an
  explicit `next_followup_date`/`time`:

  | Status after call | Next follow-up |
  |---|---|
  | Not Answered / Callback | +1 day |
  | Interested | +1 day (High) · +3 (Medium) · +5 (Low) |
  | Not Interested | none (lead status becomes `Lost`, unless already `Won`) |
  | Closed | none |

  The time of day is kept and Sundays are skipped.
- Lead status follows obvious outcomes: Interested → `Interested`; Callback / Not Answered on a
  `New` lead → `Follow-up`; Not Interested → `Lost` (a `Won` lead is left alone).

### Call details and recordings
The phone makes the call; the app sends what happened to the backend. Both `POST /api/leads/{id}/followups` and
`POST /api/followups/{id}/complete` accept these optional fields next to `call_status` and `note`:

| Field | Example | Notes |
|---|---|---|
| `call_direction` | `outgoing` | `outgoing` or `incoming` |
| `phone_number` | `+919876543210` | number dialled / received (max 32 chars) |
| `call_started_at` | `2026-11-20T14:30:05+05:30` | ISO 8601 from the call log; used as the note's date/time when `date`/`time` are not sent |
| `call_ended_at` | `2026-11-20T14:33:10+05:30` | must be ≥ start |
| `call_duration` | `185` | seconds talked; computed from start/end when omitted |
| `recording` | *(file)* | send the request as `multipart/form-data` |

**Recording formats:** `m4a` (recommended: AAC in MP4, small and plays in Android MediaPlayer/ExoPlayer and browsers),
`mp4`, `aac`, `mp3`, `amr`, `3gp`, `ogg`, `opus`, `wav`, `webm`. Both the file extension and the detected content must be
audio. Max size `CALL_RECORDING_MAX_MB` (default 25 MB). `GET /api/options` returns `call_directions`,
`recording_formats` and `recording_max_mb`.

Recordings are stored on the private disk (`storage/app/private/recordings/{user_id}/`), never under `public/`.
Each note's JSON has `has_recording` and `recording: {url, format, mime, size}`; fetch `url` with the Bearer token
(Range requests are supported, so seeking works). A recording can only be attached to a completed note (409 on a pending
follow-up). If the upload is large or fails, save the note first and upload later with `POST /api/followups/{id}/recording`.
Replacing or deleting a recording, or deleting the note, removes the file. In the web panel the lead timeline shows
direction, number, duration and an audio player (owner, their manager, admin).

### Notifications
Local notifications are the Android app's job. The API supplies what it needs:
`/api/followups/reminders` (each due time) and `/api/followups/daily-summary` (the daily message).

## Web panel (Bootstrap 5, English + தமிழ்)

Open the site root (`/`) and log in. Same database as the app; the web panel uses a normal session login,
the Android app keeps using API tokens.

| Area | Pages |
|---|---|
| CRM | Dashboard · Leads (search, filters, add/edit, details + timeline, call notes) · Follow-ups (today / overdue / upcoming / pending / completed, complete & reschedule) · Import / Export |
| Business Finder | Finder dashboard · Search (Google Maps / Search links) · Add Business to CRM (live duplicate check, website check) · Saved businesses (filters, CSV/Excel/PDF export of filtered or selected rows) · Business details (contact & website verification, save to CRM, schedule a call) · Search history |
| Team (admin, manager) | Team reports per salesperson with period filter, Excel/PDF export, recent activity |
| Admin | Users: create, role, manager/team, language, enable/disable, reset password |

**Roles**

| Role | Sees | Can change |
|---|---|---|
| `researcher` | own businesses (Business Finder only) | own businesses; no leads, follow-ups or CRM saving |
| `sales` | own leads, follow-ups, businesses + businesses assigned to them | own records; assigned businesses (edit, verify, save to CRM, not delete) |
| `manager` | own + the salespeople and researchers assigned to them (`manager_id`) | own + team records (edit, call notes, follow-ups, save to CRM); assigns businesses and reassigns team leads |
| `admin` | everyone + team reports + users | everyone's records; assigns businesses and reassigns any lead; manages users |

Changes a manager or admin makes to someone else's record stay on that person's record (the lead and its follow-ups keep their owner).
Leads and follow-ups in the API stay owner-only for every role. Businesses in the API follow the same visibility as the
web panel (found by or assigned to you; managers/admins can ask for their team with `owner=team`).

**Researchers** search, add and verify businesses, but never create CRM leads (`save_to_crm` is ignored for them). In the web panel the CRM menus are hidden and
`/` opens the Finder dashboard. In the API, `/api/business-finder/*` works and the lead, follow-up and dashboard endpoints
(and `business-finder/leads/{id}/convert`) return 403. The login and `/api/auth/me` responses include `role` and
`can_use_crm`: when `can_use_crm` is `false`, the app should show only the Business Finder screens.

**Assigning businesses to salespeople** (managers within their team, admins for everyone). A business keeps its finder
(`user_id`, e.g. the researcher) and gets an assignee (`assigned_to`), the salesperson who works it:

| Business | Assign | Result |
|---|---|---|
| Not in the CRM | to a salesperson | They see it in their list (web and app, filter `assigned_to=me`), check it and *Save to CRM* when ready; the lead goes to them |
| Not in the CRM | to a salesperson + *save to CRM* | The CRM lead (and optional first call) is created for them at once |
| Not in the CRM | to nobody | Assignment taken back |
| Already in the CRM | to another salesperson | The lead and all its follow-ups move to them (same as reassigning the lead) |

Do it one at a time on the business page, or tick many rows on **Saved businesses** and use **Assign selected**
(up to 200). Each business succeeds or fails on its own; for example, a salesperson who already has a lead with that
phone gets a message for that row. Only the finder or their manager can remove a business; the assignee cannot.
`/api/auth/me` includes `can_assign_businesses` (managers, admins) so the app can show these screens.

- The oldest existing user becomes **admin** when the roles migration runs. To promote someone else:
  `php artisan crm:make-admin someone@example.com`
- **Public registration is off** (`ALLOW_REGISTRATION=false`): the admin creates accounts. `POST /api/auth/register`
  returns 403 until you set `ALLOW_REGISTRATION=true`.
- Disabled users cannot log in (web or app); disabling or resetting a password also revokes their app tokens.
- Language switch in the top bar (saved per user). Translations: [lang/ta.json](lang/ta.json). Data stays in English
  in the database, so the app and exports are unaffected.
- Static files, no build step: [public/css/crm.css](public/css/crm.css), [public/js/crm.js](public/js/crm.js),
  logos in `public/images/`. Bootstrap 5.3.3 and Bootstrap Icons load from jsDelivr.

## Business Lead Finder (`/api/business-finder/*`)

Free, manual prospecting across Tamil Nadu. **No Google Places API, no scraping, no paid services.**
Laravel only builds Google Maps / Google Search links; the salesperson researches by hand and saves the business.

| Method | Path | Purpose |
|---|---|---|
| GET | `options` · `categories` · `locations?district=` | Dropdowns: categories, website/contact statuses, 38 districts + towns |
| GET | `search-links?category=&city=&district=&area=&pincode=&business_name=&match_type=&keywords=&quantity=` | Maps + Search links (`Hospitals in Chennai`), saved to history; returns `search_id` |
| GET / DELETE | `history` · `history/{id}` | Search history (each entry includes its links again) |
| GET | `suggestions` · `dashboard` | What to search or verify next · statistics + summary text |
| GET | `check-duplicate?phone=&business_name=&city=` | Check before saving |
| POST | `verify-website` (`url`) | Ad-hoc website check (not saved), 10/min |
| GET / POST | `leads` | List with filters (`website_status`, `contact`, `scope`, `saved`, `lead_status`, `owner=me\|team\|{id}`, `assigned_to=none\|any\|me\|{id}` …) / **Add Business to CRM** |
| GET / PUT / DELETE | `leads/{id}` | Details with the CRM lead + timeline / edit (synced to the CRM lead) / remove (finder or their manager) |
| POST | `leads/{id}/convert` | Save a researched-only business to the CRM (+ first call). Lead goes to `assign_to` (managers), else the assignee, else the finder, else you |
| GET | `assignees` | Managers/admins: salespeople you can assign to |
| POST | `leads/{id}/assign` | Managers/admins: `assign_to` (or `null`), optional `save_to_crm` + `priority` / `next_followup_date` / `time`. Moves the lead when already in the CRM |
| POST | `leads/bulk-assign` | Same for up to 200 `ids`; returns a `summary` and a per-business `results` list |
| POST | `leads/{id}/verify-contact` | Manual contact verification (Pending, Verified, Incorrect number, Disconnected, Do not contact) |
| POST | `leads/{id}/verify-website` | Check the website and store last checked date, HTTP status and result |
| GET | `export/csv` · `export/excel` · `export/pdf` | Export with `scope=all\|verified_contacts\|no_website\|followups`, `ids[]=` or list filters, 10/min |

**CRM integration.** Saving creates a normal lead in `leads`: business name → `company`, contact person (or business
name) → `name`, phone → `mobile`, email → `email`, source `Business Finder`, status `New`, priority `Medium`;
category, location and website are added to `notes`. The first call (`next_followup_date` / `time`) goes through
`FollowupService`, so the existing rules apply (one pending follow-up, auto-scheduling, Sunday skipping).
Later calls use the existing `/api/leads/{id}` and `/api/followups/*` endpoints. `/api/leads/{id}` now includes `business_lead`.

**Duplicates.** Phone numbers are compared by digits (`+91 98765 43210` = `098765 43210`). A phone already used by
one of your leads returns **409** with that lead; resend with `on_duplicate=link` to attach to it instead.

**Do not contact.** Setting contact status to *Do not contact* sets `leads.do_not_contact`, cancels the pending
follow-up, blocks new scheduling (422) and leaves the record out of exports (unless `include_do_not_contact=1`).

**Website checker.** Optional and polite: only http/https on ports 80/443; refuses localhost, private, link-local and
metadata IPs (each redirect hop is checked again and the connection is pinned to the checked IP); reads robots.txt
first; 5 s connect / 10 s total timeout; up to 5 redirects; on SSL errors it retries without verification and reports
`ssl_valid=false`; results are cached for 10 minutes. It only ever *suggests* "Website available". A failed check is
reported as "could not reach right now", never as "does not exist", and the status is left to the salesperson.

Every change, verification and export is written to `audit_logs`. Settings: [config/business_finder.php](config/business_finder.php).
PDF export uses `barryvdh/laravel-dompdf` (max 1000 rows).

## Code map
```
app/Enums/                      LeadSource, LeadStatus, LeadPriority, CallStatus, FollowupStatus
app/Models/                     Lead (soft deletes), Followup, User (HasApiTokens)
app/Services/FollowupService    scheduling rules (sync next, add note, complete, auto-suggest)
app/Services/LeadTransferService  Excel / CSV export + import (OpenSpout)
app/Http/Requests/              validation (next follow-up date/time parsing in Concerns/)
app/Http/Resources/             JSON shapes + OpenAPI schemas
app/Http/Controllers/Api/       endpoints + OpenAPI attributes
app/OpenApi/                    global Swagger info, security scheme, shared components
tests/                          php artisan test (in-memory SQLite, never touches MySQL)
```
