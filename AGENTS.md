# AGENTS.md

Guidance for coding agents working in this repository.

## What this is

Abu Saleem Transactions — an internal workflow/request-approval system for
a government-style organization (departments, roles, multi-stage approvals,
committees, decisions). Arabic-first (RTL), with English as a secondary
locale.

Two codebases in one repo:

- **Backend** — Laravel 12 API at the repo root. Stateless, Sanctum
  bearer-token auth, PHP 8.2, MySQL. Served locally through Vagrant/Homestead
  at `http://abusaleem.test`.
- **Frontend** — Vue 3 SPA in [frontend/](frontend/), built with Vite. Not the
  root `resources/js` Blade/Vite scaffold — that's the unused Laravel default
  install and should be left alone; the real UI lives entirely under
  `frontend/`.

The two only talk over HTTP: the SPA calls `/api/*` with a bearer token. There
is no server-rendered Blade UI.

## Architecture

```
routes/api.php          → only routing surface that matters (routes/web.php
                           just serves the unused Blade welcome page)
app/Http/Controllers/Api → one controller per resource, thin — validation is
                           delegated to Form Requests, shaping to API Resources
app/Http/Requests/<Res>/ → Store*/Update*Request per resource, validation only
app/Http/Resources/      → response shaping (snake_case DB → JSON payload)
app/Models/              → Eloquent models

frontend/src/
  views/       → one component per route/screen
  layouts/     → AppLayout (sidebar + topbar shell for signed-in routes)
  components/  → shared UI pieces (AppSidebar, AppTopbar, AppIcon, ...)
  stores/      → Pinia stores, setup style (refs=state, computed=getters,
                 functions=actions) — see stores/auth.js as the reference
  router/      → single route table + the auth navigation guard
  lib/api.js   → axios instance, base URL from VITE_API_BASE_URL, token
                 injection, 401 → auto-logout interceptor
  i18n/        → vue-i18n setup (index.js only — the message files are one
                 level up, at frontend/src/locales/ar.json and en.json)
  locales/     → ar.json and en.json; keep the two key sets identical
  style.css    → design tokens as CSS custom properties (ported from the SCCO
                 dashboard template's Tailwind @theme — this SPA does NOT use
                 Tailwind; frontend/postcss.config.js is deliberately empty to
                 stop PostCSS walking up into the root Tailwind config)
```

Key architectural facts worth knowing before changing things:

- **Auth**: Sanctum bearer tokens, not cookies/sessions. Token lives in
  `localStorage` on the frontend; `auth:sanctum` middleware on the backend.
  Login is rate-limited (`throttle:6,1`). A token is refused on every request
  once its account is inactive or soft-deleted
  (`Sanctum::authenticateAccessTokensUsing()` in `AppServiceProvider`), and the
  Users screen deletes the tokens when it deactivates or deletes an account.
- **ERP single sign-on (user decision 2026-10-23)** is OAuth 2.0 authorization
  code + PKCE, with the EmployeePlus ERP (`ep.scco.ly`) as the authorization
  server. The ERP only proves identity. `ErpIdentity` redeems the code server to
  server (client secret + verifier), reads `sub` from userinfo, and discards the
  ERP access token. `ErpAuthController` then issues an ordinary Sanctum token
  that expires after `ERP_SESSION_HOURS`, so every route and permission works
  unchanged. The SPA (`lib/erpSso.js`) makes and checks `state` and holds the
  verifier.
  - The account is found by `users.erp_user_id`, set by self-linking from the
    user menu or typed by R08. An unlinked ERP user is refused, and an R08
    holder never signs in through the ERP.
  - The feature 404s until all six `ERP_*` values are set.
  - Don't add an ERP password field (ROPC) or accept an ERP JWT in a URL. RFC
    9700 forbids both, and both were rejected in review.
  - The ERP team's half is still owed: an authorize endpoint (code, S256,
    `state`), a token endpoint (single-use code, ≤ 60 s), a userinfo endpoint
    returning `sub` = ERP userId, and a client registration with redirect
    `<SPA>/erp-callback`. The ERP links employees to `<SPA>/erp-login`.
  - `GET /api/erp/summary` (`ErpSummaryController`) gives the ERP one
    employee's tasks, requests, meetings and notifications. The ERP sends **that
    employee's own ERP access token**, never a shared key, and we resolve it
    through userinfo. The same refusals as the callback apply, and each section
    needs its screen's `view` grant, so the ERP sees what the SPA would.
- **The login screen's test-account picker is gated by the BACKEND**, not the
  build: `GET /api/dev/test-users` (`DevTestUserController`) is public but
  answers 404 unless `app()->environment('local')`, and the SPA shows the panel
  only when that call succeeds. So the same `dist/` shows it against a local
  API and hides it against a real one. The account list lives in exactly one
  place — `TestUserSeeder::TEST_USERS`, which the controller reads — so nothing
  needs keeping in step, and no known-password address is ever compiled into
  the bundle.
- **Departments** are master data (referenced by users/requests), so
  deletion is blocked whenever children or users still reference a row —
  deactivate (`toggle-active`) instead of delete. This "preserve, don't erase"
  pattern is likely to recur for other master-data resources (roles,
  request types, workflow stages) — check for it before assuming a plain
  `destroy()` is safe. `departments.manager_user_id` (the head shown by the
  Users screen's «By department» view) is a **label only**: it must be an
  active member of that department, `UserController` clears it when the head
  leaves, is deactivated or deleted, and nothing in the workflow reads it —
  manager-gated transitions follow each employee's own `users.manager_id`.
- **Request-type documents come from a managed list** (`documents`, user
  decision 2026-10-23), kept on the Request Types screen's second tab. Its id
  is the number the screen shows. Every `required_documents` row must carry a
  `document_id` (`exists`, `distinct`), and it keeps its own copy of the
  wording. A file's `required_document_key` is still index + Arabic-label hash
  (`IntakeGateService::documentKey()`), so renaming a list entry deliberately
  does not touch the types listing it: that would re-key their files. Entries
  are deactivated, never deleted. A seeder row is linked through
  `Document::link()`.
- **Screens/permissions**: `screens`, `roles`, `permissions`,
  `screen_role_permissions` model a menu-and-permission matrix, and it is
  enforced on both sides (Stage 9): the API's `screen.permission:<code>,
<action>` route middleware (`App\Http\Middleware\CheckScreenPermission`) and
  the Vue router's `beforeEach` guard (checking `meta.screenCode` against
  `auth.can()`) both read it, so a blocked route and a rejected request always
  agree. New CRUD endpoints should register per-verb routes with
  `screen.permission:<screen_code>,<action>` rather than a bare
  `apiResource()`, and new action buttons should carry
  `v-can="'<screen_code>.<action>'"` (`frontend/src/directives/can.js`).
  A grant says what you may do, not on which file: a `{requestRecord}` write
  also needs `RequestVisibility`, either the `request.visible` route middleware
  after the `screen.permission` (the after-decision writes) or an inline
  `canView()` 404.
  Roles are created and renamed on that same screen (`POST|PUT /roles`). A
  created role gets a server-assigned `C01`, `C02`… code, never `R13`, so
  `RoleSeeder`'s upsert by code can't overwrite it. Codes are immutable, and
  a custom role holds no workflow row, so it grants screen access only.
- **The committee path is single and fixed (Stage 102, user decision
  2026-09-26 — «this path is the only path»).** R02's `approve` at
  `requirements_check` (the قيد) lands straight on `receive_from_committee` +
  `registered`, and in the same transaction goes on to `under_legal_review`
  unless Settings' `legal_review_bypass` is ticked
  (`WorkflowService::sendToLegalReviewAtTheQaid()`, user decision 2026-10-31).
  The قيد's card is one PATCH (`requests/{r}/intake-gate`) carrying both
  بوابة 1 and Art. 45's `jurisdiction_test`; stages 6–8 (`reviewer_review`, `observations`,
  `forward_to_committee`) keep their rows for history but no rule reaches or
  leaves them. `CommitteeStatusService::candidatesQuery()` is the committee's
  **pending list and the agenda's only source of requests**
  (`MeetingController::addAgendaItem` refuses anything else); a request picked
  for a meeting leaves it until decided or the meeting is cancelled, and a
  deferral puts it back. Agenda items are `employee_request` or `appeal` only.
  A committee is its five Art. 10 (أ) seats, each tied to a role
  (`CommitteeMember::SEAT_ROLES`: chair R03, legal R11, hr_director R12,
  ministry_delegate R04, rapporteur R02). **Each seat role, and العميد (R07),
  has one holder in the system, named on «المناصب الفردية»** (`committee_roles`,
  `CommitteeRoleController`, `CommitteeMember::SOLE_ROLES`, user decisions
  2026-10-04): R08 names the مقرر and العميد, the مقرر names the other four,
  and naming someone takes the role from every former holder. العميد is not a
  seat (he approves the committee's decisions), and nobody holds two of these
  posts. R03 is the chair = وكيل ديوان البلدية; the old R10 «وكيل الديوان» was
  merged into it and `RoleSeeder` deletes it. Every account starts as R01, and
  the Users screen cannot grant any of these roles
  (`CommitteeMember::soleRoleIds()`). `Committee::seatRoleHolders()`
  fills every seat from those holders when a committee is formed and again at
  scheduling, so no seat is picked by hand — deliberately not at naming time,
  so a sitting already under way keeps its invitees. A former holder still
  seated until then is a stand-in, and
  carries that role's grants on the three meeting-duty screens, plus its
  workflow rows on its own meeting's requests, from the invitation until every
  meeting it was invited to is concluded and none of the files it decided is
  still before an approving body (`SeatDutyGrant`, computed live — no table,
  no expiry job). Don't widen the lent screens to the whole role. Only the مقرر sets
  a meeting's date — scheduling it or proposing a new one; R08 and the chair
  are refused (`MeetingController::refuseUnlessRapporteur()`), a meeting needs all five seats filled, invites
  them, and is `regular`. The مقرر may also invite **extra members, each with a
  صفة** (`meeting_attendees.guest_title`, user decision 2026-10-16), at
  scheduling or via `POST|DELETE meetings/{m}/guests` while the date is open.
  A guest answers the date and nothing else, and never counts toward the
  acceptances; only `meeting.member:guests` routes (the meeting, its
  duties, the answer) admit them, and `show()` withholds the agenda. The committee is **a group the مقرر picks, not a
  department** (user decision 2026-10-02): there is no committee row in
  `departments`, and its members belong to their own units. Only the active
  R02 holder forms a committee
  (`CommitteeController::refuseUnlessRapporteur()`). It meets **at least** once
  a month, with no cap, and a committee with no live meeting dated this month
  is a `meeting_due` task in the مقرر's «المهام المعلقة». A new meeting is `pending_confirmation` and becomes
  `scheduled` once Settings' `meeting_acceptances_required` seat holders (2–5,
  default 3, the مقرر's automatic yes included; a guest's yes never counts) accept through their own
  `POST meetings/{m}/respond`; answers close then, and a date change resets
  every answer. Entering the results already requires `scheduled`, so that is
  the whole gate. Don't reintroduce
  voting ad-hoc attendees, free-text agenda items, or staff-recorded RSVPs.
- **Every write on the request page and the appeals screen is a wizard act
  (decision wizard sub-projects 1–3).** The request's workflow transitions,
  committee moves and `acts` (`App\Services\Tasks\RequestActs`), and an
  appeal's `GET appeals/{appeal}/acts` (`AppealActs`), each report "blocked"
  with the refusal method the endpoint itself calls. A new act = a refusal
  method the endpoint calls + an entry in `RequestActs`/`AppealActs` + an entry
  in `frontend/src/lib/requestActs.js`/`appealActs.js`. Don't add a button or
  form for it on a panel.
- **Manager-gated transitions: R08 only unsticks.** A `workflow_transitions`
  row with `requires_submitter_manager` belongs to صاحب العلاقة's own active,
  non-deleted manager (`users.manager_id`) — while that manager is live,
  nobody else may use it, an admin included. R08 may use it **only when there
  is no live manager** (none set, deactivated, or deleted), and never on a
  file R08 itself filed or is the subject of
  (`WorkflowService::adminMayUnstick()`, user decision 2026-09-26 — it used to
  have no override at all, which stalled such files for everyone). Don't widen
  it into a general override. The five gated rows are
  `forward`/`return_to_employee`/`cancel` at `direct_manager_review` and
  `route_to_hr` plus `cancel` at `administrative_routing`. **The manager acts
  with an optional note only** (user decision 2026-10-07): none of those rows
  sets `requires_comment`, and nothing else gates them. Appendix 31's document
  validity check (2026-09-26's gate on that `forward`) is gone, and only cards
  recorded before then are still shown, read-only. **العميد's own file
  skips the manager** (user decision 2026-10-07): when صاحب العلاقة holds R07,
  `WorkflowService::skipManagerReviewForDean()` takes the `forward` row out of
  `direct_manager_review` in the same beat, at intake and on re-submit. **Approvals stay
  role-segregated** (R02/R03/R06/R07); R08 holds none of them, so an admin
  who must approve needs that role on the Users screen.
- **جهة الاعتماد is العميد or الوزير, one step, picked per request by the
  committee** (user decision 2026-10-17). The paper results require
  `approving_authority` (`dean`|`minister`, stored on `requests`) on every
  request row but a تأجيل. `WorkflowService::routesToMinister()` sends a
  minister file from the committee to `local_governance_ministry` (R06), and a
  dean file goes to `approval_by_authority` (R07). R05 approves nothing. Each
  authority enters its own paper قرار (اشاري, date, scanned pages), several files
  at a time, from the meeting page (next bullet). **The authority's decision is not the result until المقرر reviews it** (plan
  item 7, 2026-10-25): R07/R06's approve and reject land on
  `rapporteur_decision_review` (R02) as `authority_approved` /
  `authority_rejected`. There R02's `confirm_decision` (two rows keyed on that
  status) gives `final_approval_archiving` + `final_approved` / `not_approved`;
  the مقرر may confirm several of a meeting's files at once
  (`POST meetings/{m}/decision-confirmations`, all or nothing, 2026-10-31).
  Its `return_to_authority` (note required) sends the file back to the stage
  and status it decided from (`WorkflowService::authorityArrival()`), which
  covers dean, minister and escalated files. The employee's Art. 101 notice
  waits for the confirmation, and the `not_approved` one quotes the authority's
  reject note. `db:seed:workflow` on the maintenance console reseeds the path
  without touching grants. The
  request type's grade threshold only suggests (`suggested_authority` on the
  agenda item). الوزير is one sole post (`SOLE_ROLES['minister']`,
  named by R08), an account مدير مكتب العميد operates.
- **The committee meets on paper and only recommends** (user decision
  2026-10-18, slices 1–2). The مقرر prints the agenda, then enters every item's
  توصية (موافقة / عدم موافقة / تأجيل), note and جهة الاعتماد plus the scanned محضر
  in one submit (`POST meetings/{m}/results`, duty `record_results`,
  `WorkflowService::applyCommitteeRecommendation()`), which concludes the
  meeting. Approve and `reject_by_committee` both go to the authority; defer
  returns to the pending list. The authority decides **from the meeting page**,
  several files in one submit (`POST meetings/{m}/authority-decisions`, user
  decision 2026-10-25). The request page and approval queue refuse that
  decision (`RequestController::authorityStageRefusal()`).
  - **One paper قرار per submit** covers every ticked file: an `authority_decisions`
    row with its اشاري, its date and numbered scanned images, required for the
    dean too.
  - Each file still gets its own approve or reject, with a note required on reject.
  - The submit is all or nothing: each item is checked first
    (`RequestVisibility`, then `MeetingDuties::authorityDecisionRefusal()`), and a
    refusal names the request's reference.
  - `meeting_requests.authority_decision_id` links each item to its قرار. A
    re-decision after the مقرر's return points it at the new one.
  - The creator sees the قرار on the request page
    (`committee_summary.authority_decision`, pages at
    `GET requests/{r}/authority-decision/pages/{n}`), but not while the file is
    back at an authority stage (`AuthorityDecision::shownOn()`).

  There is **no execution
  leg**: `final_approved` is a final path, and HR's service-file archive closes
  the file (`RequestClosureService::archive()`, `closure_audit` null). HR alone
  archives (user decision 2026-10-25): the مقرر's committee-file archive is gone,
  its columns kept for older records, and a file with no recorded decision owes
  no archive and is closed by the `close` act. **Appeals
  sit on the paper agenda too**: an appeal row is قبول / رفض / تأجيل with a
  required note and no authority; قبول or رفض records `appeal_accept` /
  `appeal_reject` and moves it to `committee_presentation`, and تأجيل leaves it
  at `legal_review` to be nominated again (`Appeal::awaitsNomination()`). The
  committee's three rules at `receive_from_committee` (approve, defer,
  `reject_by_committee`) are R02's, the role that records them. Slice 2
  deleted the in-system sitting and its tables (2026-10-18): convening,
  readiness, roll call, votes, the live runner, conflict declarations, the
  study sequence, presentation memos, generated and signed minutes, closing a
  meeting by hand, Art. 103's soundness card and the execution card. Its
  leftovers went on 2026-10-23: the chair's adoption of the agenda (the
  agenda is fixed only once the meeting is `completed`), the committee card's
  voting and minutes rules, and the decision templates screen. Don't
  bring any of it back piecemeal; a decision is written only by
  `MeetingResultsController::store()`. The مقرر may roll the whole result
  back (`DELETE meetings/{m}/results`, `rollback()`, user decision
  2026-10-25) until جهة الاعتماد, or anything else, moves any of its files
  (`MeetingDuties::rollbackResultsRefusal()`). Each file returns to the
  committee stage through a logged `rollback_results` move, so history is
  kept, and the meeting goes back to `scheduled`. **The legal member enters a توصية
  (`approve`/`decline`) and جهة الاعتماد only** (user decision 2026-10-19,
  `request_legal_reviews.recommendation`/`approving_authority`). Either one
  returns the file to the pending list, and the results form starts the row
  from it; only a verdict recorded before then can still block the agenda.
- **RTL/i18n**: layout CSS uses logical properties (`margin-inline-start`,
  `text-align: start`, etc.), not `left`/`right`, so the UI mirrors
  automatically when `vue-i18n` flips `dir` on `<html>`. Don't introduce
  physical-direction CSS in new components.
- **Maintenance console**: the `maintenance` screen (`/maintenance`, R08-only)
  runs deployment commands from the browser, because the production target is
  cPanel shared hosting with no SSH — without it there is no way to run
  `php artisan migrate` after uploading a release.
  `App\Services\Maintenance\MaintenanceCommandCatalog` is a **fixed allowlist,
  and that is the whole security model**: the client sends a command *code* and
  nothing else, so no caller-supplied string ever reaches `Artisan::call()` or
  `Symfony\Component\Process`. Never add a free-text command/arguments field —
  that turns an operations screen into a remote shell. Adding a command means
  adding an entry to that const array. Note the two kinds: `artisan` runs
  in-process and therefore always works, while `shell` (composer/npm) needs
  `proc_open`, which shared hosting frequently disables — `EnvironmentProbe`
  reports which of the two this host can do. `GET|POST /api/maintenance/bootstrap`
  is the **only unauthenticated endpoint that can change the database** — it
  breaks the chicken-and-egg of a console that needs its own migration run,
  is gated on a 24-character `MAINTENANCE_BOOTSTRAP_TOKEN`, 404s on every
  failure, and **self-disables** once the console is reachable. It seeds
  screen *definitions* only on an existing database; running the full
  `DatabaseSeeder` there would reset the whole permission matrix and discard
  anything customised through Roles & Permissions.
  **After every upload run «بعد الرفع»** (`after-upload`,
  `maintenance:after-upload`, 2026-10-30): migrate, then `WorkflowSeeder`,
  then `WorkflowVersionValidator::publishedErrors()`; it fails listing any
  error. The same errors show on R08's dashboard (`workflow_errors`, sent
  only to `maintenance` view holders) until fixed.
- **The workflow designer is off by default** (user decision 2026-10-12):
  `WORKFLOW_DESIGNER_ENABLED=true` in `.env` (`config('app.workflow_designer')`)
  turns it on. Off, `User::screenPermissions()` clears `workflow_designer`, `GET
  requests/{r}/workflow` 404s (the payload's `workflow_view` hides the button),
  and Request Types neither lists nor accepts a `workflow_id`. The version
  tables below still run underneath: Standard is the one published workflow.
- **Workflow versions (workflow designer, slice 1).** Every `workflow_stages`
  row belongs to a `workflow_versions` row of a named `workflows` row
  (`standard` is seeded). A transition's version is its from-stage's and a
  request's is its current stage's — neither has a column — so a request is
  pinned to the version it was filed on, and `WorkflowService::reopenAtStage()`
  refuses a stage of another version. Code that needs a stage **row** by code
  goes through `Request::stageByCode()` / `WorkflowVersion::stage()`; never
  `WorkflowStage::where('code', …)->first()`, which picks an arbitrary
  version. Comparing `currentStage->code` is fine. The workflow seeders only
  ever write Standard v1 (`WorkflowVersion::seededStandard()`).
  **Slice 3 (drafts):** a draft is edited only through
  `PUT workflow-versions/{v}` (`WorkflowDraftWriter`, the whole graph). A
  stage or rule is *custom* iff its code/action starts with `custom_`
  (`WorkflowTransition::CUSTOM_PREFIX`), minted by the server.
  **Slice 5 (built-ins):** every built-in step and rule is editable on a draft
  and every one is deletable, except the anchors (`WorkflowStage::ANCHORS`:
  intake, the committee, the final stage). Three things stay fixed: built-ins
  keep their relative order (`order_no` is read by the outputs screen and
  appeal redo), a built-in stage takes no checklist, and a built-in rule keeps
  its from-stage, action and label. A rule left out of the PUT is deleted. The
  validator refuses a publish that breaks what the code depends on:
  - an unreachable anchor;
  - a missing required rule (`required_rule_missing`: a normal `submit` at
    intake and `forward` at the manager, neither requiring a note; every
    committee decision outcome);
  - `status_unmet` (a file reaching a stage with a status none of its exits
    accept).

  A Request Types save may not re-key a document a published checklist names.
  Publish refuses while `WorkflowVersionValidator::report()` has errors and
  retires/publishes in one transaction under the workflow's row lock; only a
  draft can be deleted. `request_types.workflow_id` picks the workflow intake
  files onto (null = Standard). A custom outcome has no locale key, so every
  screen names a rule through `lib/workflowActions.js`'s `actionLabel()`
  (its `label_ar`/`label_en`).
  **Slice 4 (checklists):** a custom step's `checklist` (yes_no / attachment /
  note / attestation; item keys server-minted, `c…`) gates the outcomes marked
  `requires_checks`. `StepChecklistService` is read first by
  `RequestController::controlGateRefusal()`, and its card
  (`request_step_reviews`) belongs to one *arrival*: a self-loop keeps it, a
  return and re-arrival starts afresh. `PATCH requests/{r}/step-review` records
  it for whoever is offered a checked outcome; `actorMayUse()` keeps the filer
  and صاحب العلاقة off those outcomes.

- **Learning centre (user decision 2026-11-12)**: «مركز التعلم» lists narrated walkthrough videos. The catalogue is
  `walkthrough_videos`, seeded by `WalkthroughVideoSeeder` (also run by «بعد الرفع»), one row per clip.
  `WalkthroughVideo::isVisibleTo()` is the only place the visibility rule lives (the `action` on its `screen_code`,
  plus `roles` for a workflow task). R08 uploads each MP4 to the private `local` disk, and playback is a relatively
  signed stream URL whose handler re-checks the rule on every range request. Don't serve the files from `public`.
- **Staged build-out**: [STAGE_PLAN.md](STAGE_PLAN.md) is the source of truth
  for what each stage number means (goal, what gets built, done-when) —
  consult it before starting or referencing a stage. **Tracks A–O (Stages
  1–102) are all built**; a stage's own bullet states the counts that were true
  when it was written, so verify any figure against the seeders rather than
  quoting it. There is no built-vs-stubbed map any more: Stages 25–27 gave the
  last three screens real UIs and deleted both `PlaceholderView` and the
  `placeholderScreens` list that used to track them (a tombstone comment at the
  top of `frontend/src/router/index.js` records this). **Every seeded screen
  now has a real route and a real view** — `database/seeders/ScreenSeeder.php`
  is the screen roster, and adding a screen means a seeder row plus a route,
  not an entry on a stub list.
- **Employee Affairs Committee process standard**: for anything touching the
  committee/workflow subsystem (`WorkflowService`, `CommitteeStatusService`,
  the `meetings_management` screen group, STAGE_PLAN.md Track I), the
  authoritative process reference is the pair of documents indexed at
  `docs/employee-committee-lifecycle/README.md` (git-ignored, local-only) —
  `دليل إجراءات لجنة شؤون الموظفين` (114-Article procedures manual) and its
  companion 21-stage detailed flow, both dated "الإصدار الأول يوليو 2026".
  Two older, informal design documents drove the meetings/committee UI
  actually built in Track H and remain useful for screen layout, but are
  **not** authoritative on process shape, roles, or stage sequencing where
  they disagree with the pair above.

## Conventions

- **Implementation plans first**: before making implementation changes, write
  a concise implementation plan that identifies the intended scope, affected
  areas, and verification approach. Update the plan if new findings materially
  change the work. add the plan to AGENT_NOTES.md with prefix of date,time and the agent before starting the implementation.
- **Comment the _why_, not the _what_**. This codebase leans heavily on doc
  comments that explain non-obvious reasoning (why a check exists, why an
  order matters, why a shortcut is safe) — see
  `app/Http/Controllers/Api/DepartmentController.php` or
  `frontend/src/stores/auth.js` for the house style. Match it: no comments
  that just restate the code.
- **Backend namespacing**: `App\Http\Requests\<Resource>\Store<Resource>Request`
  / `Update<Resource>Request`, one Form Request per write operation.
  `authorize()` returns `true` — access control is via route middleware, not
  request-level checks. The one resource this pattern doesn't apply to
  verbatim is `App\Models\Request` (the core domain entity, renamed from
  `Transaction`) — see the next bullet.
- **`App\Models\Request` vs. `Illuminate\Http\Request`**: the domain model is
  named plain `Request`, which collides with Laravel's own HTTP request
  class. Any file that needs both imports the framework one aliased —
  `use Illuminate\Http\Request as HttpRequest;` — and leaves
  `use App\Models\Request;` bare, so the domain model's name stays
  consistent everywhere. A route-bound `Request` instance is never assigned
  to a variable named `$request` (it would collide with the conventional
  Form Request parameter of the same name); use `$requestRecord` instead,
  and make sure the route's own wildcard segment matches
  (`{requestRecord}`, not `{request}`) — Laravel's implicit route-model
  binding matches by parameter name, not by type. Form Request classes for
  this one resource drop the doubled word rather than becoming
  `StoreRequestRequest`: `app/Http/Requests/Request/StoreRequest.php`,
  `IndexRequest.php`, `TransitionRequest.php`.
- **Validation error messages are Arabic**, matching the resource's primary
  audience (see `UpdateDepartmentRequest::messages()`). Follow that pattern for
  new resources unless told otherwise.
- **Route registration order matters**: explicit routes (e.g.
  `toggle-active`) are declared _before_ `apiResource(...)` so a wildcard
  route can't shadow them.
- **Resources over raw models**: controllers never return Eloquent models
  directly; always wrap in an `Http\Resources` class.
- **Pinia stores use setup-style** (not options-style) — refs for state,
  computed for getters, plain functions returned as actions.
- **Vue components**: `<script setup>` SFCs.
- **A high-risk act asks first, through `lib/confirm.js`** (user decision 2026-10-26),
  never `window.confirm`. A wizard passes `WizardShell` a `confirm` prop that states that
  act's consequence (`confirmAction.consequence.<action>`), and a delete awaits
  `confirmDelete(name)`. A new act that ends, refuses, returns, escalates or finalises a
  file joins that list.
- **A create/edit form on a screen that also lists records goes in a modal**
  (user decision 2026-09-26): wrap it in `components/AppModal.vue`
  (`v-if` on the view's own open flag, `:title`, `wide` for big forms,
  `@close` → the view's cancel function) and open it from a button. Never
  render such a form inline above the table. Filter bars stay inline.
- **No Tailwind in `frontend/`** — style with the CSS custom properties
  defined in `frontend/src/style.css`. The root-level `tailwind.config.js` only
  applies to the unused Laravel Blade scaffold.
- **Never hard-code a colour in a component.** The SPA has light and dark
  themes, and both palettes live in `frontend/src/style.css` — a literal hex in
  a component is invisible to the theme and will stay light-mode on a dark
  page. Use the tokens (`--color-surface`, `--color-border`,
  `--color-black-*`, `--color-danger|success|warning|info-{fg,bg,border}`,
  `--color-overlay`); if the shade you want isn't there, add a token rather
  than a literal. The brand green is three tokens, not one: `--color-nav` is
  the sidebar SURFACE, `--color-brand`/`--color-on-brand` is the button FILL
  pair, and `--color-brand-text` is the accent green for TEXT on a page
  surface — picking the wrong one is invisible in light mode and unreadable in
  dark. The dark palette is declared twice (`:root[data-theme='dark']` and the
  `prefers-color-scheme` block) and the two must stay identical. The theme
  itself is chosen in `frontend/src/lib/theme.js`, which mirrors
  `i18n/index.js`: a stored preference, one `apply` function, applied at import
  time.
- **New feature comment marker**: when you add a new feature (a new
  route/endpoint, a new UI screen, a new store action, a new significant
  capability — not a bug fix or refactor), add a one-line comment directly on
  or immediately above the entry-point line noting which stage/feature it
  belongs to, e.g. `// Stage 6 — department tree management.` (see the
  `departments` route in `frontend/src/router/index.js` for the pattern).
  This keeps the stage-by-stage build-out traceable in the code itself.
- **Commit finished work**: when a task is complete and verified, commit
  it rather than leaving it in the working tree for the user to deal with.
  "Verified" means the full PHPUnit suite green, Pint clean on every touched
  PHP file, `npm run build` passing, locale key-parity checked,
  `npx --yes aislop@0.16.1 ci` passing, and any new
  migration/seeder applied to the real database. **A task that changed
  anything under `frontend/` ends with `npm run build` and the rebuilt
  `frontend/dist` committed with the work** — `dist/` is what gets uploaded
  to the host, so a stale one ships the old UI. A task with no frontend
  change leaves `dist/` alone (revert it if a build touched it). Put the
  AGENT_NOTES.md entry in the same commit as the work it
  describes, so the record and the change cannot drift apart. Pushing and
  opening a PR stay on explicit request — this covers committing only.
- **A task that changes what a screen shows names the clips to re-record**: add the affected `walkthrough_videos`
  codes to the OPEN_ITEMS entry «Walkthrough clips waiting to be re-recorded». **Re-recording is halted** (user
  decision 2026-11-13): don't script, record or replace any clip until the user says to resume. Only add to that list.
  The recording toolkit lives outside the repo in `C:\Users\Dev\walkthrough` and runs only against a scratch SQLite
  database.
- **One branch per task** (user decision 2026-10-09): start every new task on
  a fresh branch cut from `main` (`git switch main && git switch -c
  <type>/<short-name>`). When the task is verified, commit on that branch,
  then `git switch main && git merge --no-ff <branch>` and
  `git branch -d <branch>`. If the working tree holds unrelated uncommitted
  work when a task starts, ask before switching.

## Build / run / test commands

Backend (run from repo root):

```bash
composer install                # install PHP deps
php artisan migrate              # run migrations (MySQL: abu_saleem, or sqlite for quick local use)
php artisan db:seed              # seed departments/roles/permissions/screens/etc.
composer dev                     # serve + queue:listen + pail logs + vite, concurrently
php artisan serve                # backend alone, if not using Homestead at abusaleem.test
vendor/bin/phpunit                # run the full test suite
vendor/bin/phpunit --filter=Name  # run a single test
vendor/bin/pint                  # fix code style (Laravel Pint)
vendor/bin/pint --test           # check code style without fixing
```

Frontend (run from `frontend/`):

```bash
npm install                      # install JS deps
npm run dev                      # Vite dev server (expects API at VITE_API_BASE_URL, see frontend/.env)
npm run build                    # production build
npm run preview                  # preview a production build locally
```

There is currently no JS test runner or linter configured in `frontend/` —
don't assume `npm test` or `npm run lint` exist. The one automated frontend
check is `node scripts/check-layout.mjs` (headless Chrome, no sideways
scrolling on any route × 5 widths × both locales; needs Homestead and
`npm run dev` up) — run it after any layout/CSS change.

**Code-quality scan**: [aislop](https://github.com/scanaislop/aislop), configured
in `.aislop/config.yml`. `npx --yes aislop@0.16.1 scan` shows findings, and `… ci` is
the gate (exit 1 below `ci.failBelow`). Claude Code also runs it after every
Edit/Write through a project hook (`.claude/settings.json`, about 20 s each). Three
rules are off **because they contradict this file**, not to raise the score:
`ai-slop/meta-comment` flags the Stage markers, `ai-slop/narrative-comment` flags
the why-comments, and `react-hooks/rules-of-hooks` misreads Pinia's
`useXStore()`. Where aislop's own instructions (`.claude/AISLOP.md`) disagree
with this file, this file wins. Silence a single false positive with
`// aislop-ignore-next-line <rule> -- <reason>`, never by turning a rule off.
Telemetry is off in the config. Keep it off.

**Deploying the SPA**: see [frontend/DEPLOYMENT.md](frontend/DEPLOYMENT.md).
Only `frontend/dist/` is deployable — uploading the source tree serves an
`index.html` that points at `/src/main.js`, whose bare `import … from 'vue'`
no plain web server can resolve, giving a black screen. `VITE_API_BASE_URL` is
baked in at **build** time from `frontend/.env.production`, so it cannot be
changed on the server; and `frontend/public/.htaccess` (the `createWebHistory()`
fallback) must reach the server or every sub-route 404s on refresh.

**Run pending migrations whenever there are any** — after creating a new
migration file, or after pulling changes that added one — run
`php artisan migrate` before testing or handing off the backend. Don't leave
migrations unapplied for the next agent or the user to discover as a runtime
error.

## Cross-agent handoff (Codex ↔ Claude Code)

This repo is worked on by both Codex and Claude Code, in alternating
sessions, neither of which sees the other's conversation. `AGENTS.md` (this
file) is the shared, stable reference both read automatically — Codex natively,
Claude Code via the `@AGENTS.md` import in `CLAUDE.md`.

For anything short-lived that the _other_ agent should know before continuing
— a decision made, a workaround left in place, something left half-done, a
question you couldn't resolve — leave a note in [AGENT_NOTES.md](AGENT_NOTES.md)
instead of cramming it in here. Rules:

- **Check `AGENT_NOTES.md` at the start of a session** for anything the other
  agent left. Claude Code gets it automatically (also imported in
  `CLAUDE.md`); Codex should read it explicitly if not surfaced automatically.
- **Add new entries at the top, don't rewrite history** — keep the newest
  entry first.
- **Preserve every previous entry** — adding a handoff note means inserting
  one new note in descending chronological order only. Never edit or delete an
  older note. The only thing that moves one is the size cap: `CLAUDE.md`
  imports this file into every session, so when it passes 150 KB run
  `node scripts/archive-agent-notes.mjs`, which moves the oldest entries
  byte-for-byte unedited into [agent-notes-archive/](agent-notes-archive/)
  `YYYY-MM.md`. Search the archive before assuming history is missing.
- **Format**: `### YYYY-MM-DD HH:MM TZ — <Codex|Claude> — <short title>` followed by 2-4
  sentences: what happened, why it matters to the next agent, any open
  question.
- **Open items live in [OPEN_ITEMS.md](OPEN_ITEMS.md)** — every unfinished,
  unclear or deferred point (including a stage note's "Open items") gets its own
  entry there; mark it resolved in place when closed.
- **Mark stale notes through a newer entry** — if an older concern is resolved
  or no longer relevant, record that resolution in a new top entry instead of
  deleting the original note. Durable facts still belong in `AGENTS.md`
  proper.
- If something you learn is actually durable (a convention, an architectural
  fact, a standing gotcha) — put it in the relevant section of `AGENTS.md`
  itself instead of (or in addition to) a note, so it doesn't get lost when
  the note is archived.

## Gotchas

- Don't touch `resources/js`, `resources/css`, root `vite.config.js`, or root
  `tailwind.config.js` for frontend work — those belong to the unused Laravel
  default scaffold, not the real SPA in `frontend/`.
- `database/database.sqlite` exists but the real `.env` points at MySQL
  (`abu_saleem`); don't assume sqlite is the active connection.
- A JSON API Resource re-indexes any nested array whose keys are all numeric,
  so a map keyed by ids (e.g. a gate record's `documents`, keyed by attachment
  id) reaches the SPA as a plain list. Read a list of `{id, …}` objects instead
  (the gate panel reads `record.items`).
- `frontend/postcss.config.js` is intentionally empty — don't "fix" it by
  adding Tailwind or removing it; the comment in the file explains why.
- **Homestead serves the main checkout** (`/home/vagrant/code/AbuSaleemTransactions`), not a
  git worktree such as `main-wt`. So `abusaleem.test` runs `main`'s code, and a branch's new routes
  404 there, although the MySQL is shared. To browser-check a branch, run `php artisan serve
  --port=8010` from the worktree, then `VITE_API_BASE_URL=http://127.0.0.1:8010/api npx vite
  --port 5174` in its `frontend/`.
- `frontend/.env` and `frontend/.env.production` are git-ignored, so a new git
  worktree starts without them. Copy both in from the main checkout first.
  Without `.env` the dev SPA calls `/api` on Vite itself and every screen reads
  «تعذّر الاتصال بالخادم». Without `.env.production`, `npm run build` bakes no
  API URL into `dist/`. Before committing a build, check that the bundle
  contains the production URL (`grep -o 'https://[^"]*/api' frontend/dist/assets/index-*.js`).
