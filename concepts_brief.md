# Manufacturing dashboard: reviewed concept

* **Author:** Project owner with Codex
* **Date:** 2026-10-30
* **Last updated:** 2026-11-30
* **Статус на 04.12.2026:** историческая концепция. Положения об исключении загрузки новых докладов, ежедневном подтверждении событий, общей сдаче всех форм и единой обработке дублей заменены решениями владельца. Текущие источники, периодичность, границы ручного ввода, открытые вопросы и порядок разработки сведены в [единый план](./manufacturing-dashboard.md). Исходное обсуждение сохранено ниже.

## Overview

**Owner update, 2026-11-30:** The final application must not expose REAL, REAL-ASR or DEMO modes or their switches/labels. All displayed business data must be stored in the application database, with indicators calculated from eligible database records. For each dataset, create or adapt the required input form, or implement a defined Excel import for the selected tables. The HTML prototype specifies the interface and required information, not a runtime data source. No embedded sample arrays, static business-data snapshots or generated demo values may fill missing production data. Previously transferred history remains in the database with its provenance and eligibility rules; remove the source-mode distinction without deleting history or counting uncertain evidence as confirmed figures. This decision supersedes earlier source-mode parity requirements. The implementation sequence and detailed acceptance criteria are recorded in [manufacturing-dashboard.md](./manufacturing-dashboard.md).

Build an authenticated manufacturing analytics dashboard alongside the existing Laravel and MoonShine application. Users sign in, explore permitted sections, and filter charts. Data-entry users follow a link to MoonShine to submit assigned daily forms. Public-facing means a separate user interface, not anonymous access.

Vue with Inertia is the agreed approach for dashboard pages, starting with an attendance pilot. Laravel owns access checks and dashboard metric calculations derived from the HTML prototype. The owner knows Laravel but has limited Vue experience and has not shipped a full Vue project. The pilot will validate implementation and maintenance before expansion.

MoonShine retains authentication, roles, departments, permissions, form creation and assignment, data entry, and management of reference data for both forms and the dashboard. Existing MoonShine analytics are not requirements for the new dashboard.

## Confirmed Requirements

- Initial sections: safety, attendance, SSZ (meaning and data mapping still to verify), quality, equipment, and map.
- Assign dashboard section access to departments independently of assigned input forms.
- Future access restrictions may cover individual blocks. Row-level restrictions are not currently requested.
- Filters can affect a whole section or a group of blocks. Precedence and reset behavior remain unspecified.
- Expected concurrency is up to 50 users with the dashboard open.
- Initial devices are desktop PCs and laptops. Mobile adaptation may be needed later and is outside the first delivery. Keep component boundaries suitable for later layout changes.
- Target browsers are Firefox, Edge, Chrome, and Yandex Browser. Safari is a possible additional target. Required versions and whether Safari is mandatory remain unspecified.
- A daily report belongs to a department for a reporting date, not to an individual manager, and groups the department's assigned forms. Each form can be saved independently as a draft. The daily report can be completed only after all assigned forms are filled and pass the required validation. Existing empty-table handling (explicit no-data mark) remains the reference principle, subject to the adapted form definitions.
- A newly assigned form immediately becomes required for an open, unfinished report to which the assignment applies, even if other forms are already saved. Completion must check the current assignments on the server rather than relying on the set loaded when the page opened.
- Operational assumption confirmed by the owner: new forms are assigned after 09:00 Europe/Moscow, after the preceding reporting deadline. Do not design a special case for assigning a new form to an already completed report before that deadline. New assignments do not reopen closed historical reports. This is a workflow assumption, not a request to implement a time-based restriction on the assignment UI.
- Monthly forms and values effective until changed require daily confirmation of the applicable values before completing the daily report. This supersedes the earlier decision that applicable values alone were sufficient. A proposed interaction is to display applicable values for confirmation without requiring manual re-entry; exact UI remains to be designed. Draft edits must not replace previously published values.
- Confirmed historical-data rule: retain the confirmed values (or an immutable source version) with each completed daily report. Later changes to source plans or other shared values must not silently recalculate prior days. During permitted corrections, the dashboard continues to use the last completed version until successful completion of the revision.
- Reporting follows the enterprise's own calendar, not the Russian national production calendar. For reporting workday D, submission is due before 09:00 Europe/Moscow on the next working day in the enterprise calendar. On the ordinary Monday-to-Friday schedule, Friday's report is due Monday, not a combined Friday-to-Sunday report. No submission deadline or overdue status is created on a calendar non-working day. Enterprise-calendar exceptions determine holidays and transferred working days.
- One shared enterprise reporting calendar applies to all departments; department-specific calendars are outside the first-stage scope. An administrator fills the calendar in MoonShine once for each year. The first stage assumes an established annual calendar rather than ongoing edits and deadline rescheduling. Mid-year revision scenarios are outside this workflow assumption, not an approved automatic rescheduling policy. Completed historical reports must not be silently changed by calendar edits. Design must handle missing annual coverage explicitly, including deadlines crossing a year boundary.
- Entry opens at 00:00 Europe/Moscow on the reporting date itself. The window remains open until 09:00 on the next working day in the shared enterprise calendar; at that deadline manual editing is locked and automatic closure applies. For an ordinary Friday, the window is Friday 00:00 through Monday before 09:00; no separate weekend reports are required. The reporting date and entry date are distinct. This supersedes the earlier D+1-calendar-day deadline, current-calendar-day-only editing rule, and midnight closure.
- Enforce the agreed editing window on the server, including requests from forms left open past the cutoff. Browser or execution-host timezone must not change the boundary. The owner wants to prevent alteration or concealment of closed reports: historical deletion, date changes, and indirect changes through shared data must not bypass the lock. No manual historical-edit exception for superusers has been requested. Excel import has a separately approved date exception below. This is an application access rule, not a claim of protection against direct privileged database access.
- Confirmed closure fallback at the applicable 09:00 Europe/Moscow deadline: a saved unfinished daily report is retained and marked as incomplete. Only fully filled forms that pass completion validation, including required confirmation of carried values, contribute to dashboard calculations. Incomplete or empty forms remain saved but are excluded as whole forms; their populated rows/fields are not partially counted and missing data must not be converted to zero. Show the incomplete-report status on the dashboard. Closed reports are not manually editable. This is an explicit exception to normal all-forms-together publication, not normal completion.
- If a required department report has neither a completed version nor any saved draft at its deadline, show it as overdue. Missing reports contribute no invented zero values to calculations. Distinguish overdue (nothing submitted), incomplete (saved draft fallback), and completed reports.
- Confirmed priority at report closure: if a completed version already exists, the dashboard keeps that version in full. Unfinished draft corrections do not replace any of its forms, even if some corrected forms are fully filled. The incomplete-report fallback applies only when no completed version exists. Preserve unpublished draft corrections separately without using them in calculations; closed reports are not manually editable.
- Preserve the current input-access principle for form editing and daily-report completion: authenticated ordinary users can work with active assigned forms of their own department; superusers can work across departments. Ordinary users without a department cannot save reports. Assignment management is restricted to superusers. There is no separate editor-versus-completer role in the current save path, and none is requested for the daily report. Evidence: DataEntryService::canAccessDivision, scopeAssignments, save, updateAssignments and DataEntryTest. Dashboard viewing grants remain a separate concern.
- Current code saves each assignment independently, with drafts and completion but no whole-day completion gate. The agreed daily-report workflow therefore requires changes; it is not already implemented. Evidence: DataEntryController::store, DataEntryService::save, DataEntryValidator, and DataEntryTest (inspected, not executed).
- Normal dashboard publication occurs when the whole daily report is completed. Draft saves do not change dashboard values. While a completed report is being corrected, the dashboard continues to use its last completed version. Successful completion of the corrected report replaces the published version for all its forms together; a failed completion leaves the prior published version unchanged. Publication of eligible forms in an incomplete report at closure is the explicit exception described above. The storage design for draft and published versions remains to be specified.
- Open dashboards should refresh automatically almost immediately after report publication (normal completion or eligible closure fallback) or an import completes; draft saves do not trigger publication. A short delay is acceptable. Up to five seconds is a proposed design target, not yet an explicitly approved limit. The refresh mechanism remains undecided and must preserve active filters and interactions.
- Another person edits the standalone HTML prototype with AI. The owner compares each delivery and manually updates application components. Changes are mainly appearance and interactions.
- `dashboard_demo_data1.html` is the current source of dashboard requirements and is fixed until production release. Its REAL, REAL-ASR and DEMO modes are explicitly excluded from the final application. Earlier references to `dashboard_v3_6.html` document the historical transfer baseline. Do not use existing MoonShine attendance, quality, or equipment filters/calculations as a baseline or acceptance criterion. Resolve missing or ambiguous prototype behavior explicitly instead of falling back to old analytics.
- Embedded prototype records are not automatically production data. Map the prototype's required inputs to actual reports, imports, and reference data. Implement its calculation rules on the server.
- MoonShine retains authentication, roles, departments, permissions, form creation/assignment, daily input, and reference-data management for forms and the dashboard. Excel import remains part of the input scope.
- Database tables and input forms may change to meet prototype requirements; the dashboard is not limited to currently collected fields.
- The database contains test data. Preserve existing reference records, departments, and their meaningful relationships when changing schemas. Test reports may be recreated as needed. A blanket database reset is not the migration approach.
- Users, roles, permissions, and form assignments may be reconfigured. Preserve the required administration/input capabilities, not the current test configuration. No database changes are performed during this brainstorm.
- Selected predefined database tables need Excel import. Headers correspond to predefined fields; each row represents a record. No first table or sample workbook has been supplied.
- Excel import currently has no reporting-date restriction: files may contain historical periods. This is an explicit exception to the date window for manual report editing. Access checks, predefined field mapping, value validation, and duplicate handling still apply. This does not authorize overwriting existing records or bypassing confirmed daily-report versions. Historical imports may add data for earlier periods; define their dashboard publication behavior with the first import contract.
- Manual entry and import are not expected to be combined for one table. The user accepts either rejecting an import containing duplicates or skipping duplicate rows with a final warning. Whole-file rejection is only a proposed default. Uniqueness must be specified per table later.

## Analysis: second review

All six reviewers completed in fresh conversation contexts after explicitly reading their persona and this concept. They received no earlier findings. Codebase and zoom-out reviewers also inspected selected project files. No reviewer found a concept blocker or a material contradiction among confirmed decisions. This was a concept review, not an implementation audit or test run.

| Reviewer | Second-review status | Main contribution |
| --- | --- | --- |
| `egm-design` | Completed | Fallback history, reporting obligations, and deadline/publication races. |
| `egm-codebase-details` | Completed | Existing input permissions and revision primitives; closure failure visibility. |
| `egm-zoom-out` | Completed | Make publication a pilot prerequisite; keep scope bounded. |
| `egm-comprehension` | Completed | Explain report states, no-data semantics, and actual deadlines. |
| `egm-implementation-readiness` | Completed | Coherent rollout, historical interpretation, and calendar readiness. |
| `egm-structural` | Completed | Replace stale staging and separate decisions from recommendations. |

The findings below are deduplicated. **Major** means a risk to resolve during design before the affected feature ships, not a blocker to continuing this concept. **Nit** means a clarity or scope improvement. Reviewer recommendations are not newly approved requirements.

### 1. Publication belongs in the attendance pilot — major

**Lenses:** all six. The previous pilot checklist emphasized charts and filters but omitted the confirmed reporting lifecycle. Attendance figures must consume the agreed publication state, not mutable drafts. Define and exercise the attendance slice and its required daily-report dependencies before judging the pilot successful; this does not require designing all six sections first.

The following table summarizes confirmed behavior; it does not choose a storage design.

| Event or state | Dashboard contribution | Report outcome |
| --- | --- | --- |
| Draft saved without a completed version | No normal publication | Open draft until deadline |
| Whole daily report successfully completed | All forms published together | Completed |
| Correction saved or completion fails | Last completed version remains in full | Correction stays unpublished |
| Deadline with an existing completed version | Last completed version remains in full; no corrected forms mixed in | Closed; unpublished corrections retained separately |
| Deadline with saved drafts and no completed version | Only eligible whole forms; no partial fields/rows | Incomplete, even if no forms qualify |
| Deadline with no completed version and no saved draft | No values; no invented zeros | Overdue |

**Recommendation:** test daily confirmation of carried values, successful/failed completion, unfinished correction, fallback, and absent reports. Keep draft, published version, and closure outcome distinguishable in design. An incomplete report is not normal completion.

### 2. Historical integrity covers values and meaning — major

**Lenses:** design, comprehension, readiness. Completed reports already require stable historical values, and closed-history protection is confirmed. Make its application to published fallback forms explicit in the design. Retaining numbers alone may not retain their meaning after a field definition, unit, reference relationship, or shared plan changes.

**Recommendation:** identify the minimum historical values and interpretation that must survive edits or deletion of forms, assignments, and reference data. Use retained values, retained source versions, or appropriate deletion restrictions; do not assume a universal versioning system. Cover date changes and administrative paths as well as the ordinary save screen. Historical import remains a date exception, not authority to overwrite confirmed versions. Its publication behavior must be agreed with the first import contract.

### 3. Calendar, cutoff races, and closure failures — major

**Lenses:** design, codebase, readiness. A shared enterprise calendar and the 09:00 boundary are settled. Following the review, the owner confirmed entry opens at 00:00 on the reporting date and the administrator fills the calendar once per year. Ongoing calendar revisions and deadline rescheduling are outside the first-stage workflow assumption. Preserve established obligations for overdue and incomplete reports; current assignments/calendar alone must not silently erase historical reporting obligations.

**Recommendation:** verify calendar coverage before enabling closure and show reporting date with actual deadline. Design atomic publication and authoritative server checks so concurrent saves, assignment changes, completion, and cutoff produce one consistent result. A request opened before the deadline must not bypass it; delayed or repeated closure must preserve completed-version priority and avoid mixed versions. Choose transaction and scheduling details during design.

Make missed or failed closure visible with enough context to diagnose and safely retry: department, reporting date, applicable deadline, outcome, and published version. This does not require a new monitoring platform.

### 4. Rollout must preserve the new publication rules — major

**Lenses:** readiness, codebase. Hiding the dashboard is not enough if an older input path can still replace published values with assignment drafts.

**Recommendation:** activate adapted saving, whole-report completion, closure, and dashboard reads coherently. Specify how existing test reports are recreated or classified before enabling publication. A code rollback must not reinterpret newly published data or bypass locks. Preserve reference records, departments, and meaningful relationships through targeted migrations or verified transfers; no blanket reset. Keep required MoonShine administration and input capabilities working under the agreed rules.

### 5. Clarity and bounded access scope — nit

**Lenses:** design, comprehension, zoom-out, structural. Distinguish explicit no-data confirmation, unsaved absence, saved invalid content, and numeric zero. In adapted form definitions, clarify when a valid no-data mark satisfies completion without contributing numeric values; “empty form” must not ambiguously mean both untouched and explicitly confirmed empty.

Dashboard section grants remain independent of input assignments. Specify effective viewing access and navigation for dashboard-only, forms-only, combined, and ungranted users. Reusing the current single-department model is a proposed first-stage default; multiple membership should be explored only if a concrete user journey requires it. These suggestions do not change the confirmed input-access principle.

### Design work retained from the first review

- **Identity and permissions:** investigate reuse of the existing MoonShine identity rather than assume the default Laravel login shares it. Enforce viewing grants on pages and every data/detail response, including revoked access. Forbidden data must be absent from payloads. Define landing pages and the dashboard/form return journey.
- **Prototype contracts:** extract attendance blocks, required source fields, formulas, units, date scopes, missing-data behavior, and expected-result examples from `dashboard_v3_6.html`. Map inputs to real reports, imports, and reference data; adapt schemas/forms where needed. Resolve ambiguity explicitly, without using existing MoonShine analytics as a fallback specification.
- **Filters:** document affected blocks, overlap precedence, resets, navigation persistence, and invalid combinations. Show active scope and prevent older responses from replacing a newer selection. Preserve active interactions during automatic refresh.
- **Maintainability:** rehearse one real HTML revision in the selected Vue/Inertia implementation. Track visual, interaction, and formula changes; do not import demo records or browser storage as production data. A short handoff checklist is sufficient; automatic conversion and a second production prototype are unnecessary.
- **Performance:** agree representative data volume, response time, freshness, and maintenance effort. Measure with up to 50 open dashboards before adding caching, background aggregation, or infrastructure. Five-second freshness remains a proposal. Retain useful request/error and filter context for diagnosis.
- **First import:** wait for a target predefined table and sample workbook before choosing a package or detailed design. Then settle mapping, values, uniqueness, duplicate/invalid-row behavior, file limits, authorized users, atomicity, historical publication, correction, and retry. Check workbook/internal and database duplicates, including concurrent imports. Results should state saved/skipped/rejected rows and useful errors. Provenance is a recommendation; batch IDs, queues, and generic import management are not approved schema or infrastructure choices.

### Evidence and limits

- Reviewers verified the stated input-access principle in `DataEntryService`, controller/model/resource code, and `DataEntryTest`. Existing saves recheck assignment activity under a lock. This supports reuse of permission and validation code, not a claim that the new lifecycle exists.
- Existing `version` and `DataEntryRevision::snapshot` are per-assignment concurrency/audit primitives. A draft save can replace that assignment's current payload/status; these primitives do not already provide whole-report publication or immutable shared-value history.
- `DataEntryReportResource` has GET-based access and excludes delete actions. The review did not demonstrate an existing generic report-deletion bypass; historical-integrity checks cover relevant future mutation paths.
- Existing configuration distinguishes the MoonShine guard/user from Laravel's default web provider. Shared identity integration remains to be verified.
- `package.json` declares ApexCharts and ECharts, but not Vue or Inertia. Assess existing chart tooling before adding another library. Declarations are not installed-version verification.
- Earlier Boost inspection reported Laravel 13.32.0, MoonShine 4.19.2, and PHP 8.4. Prospective Vue/Inertia package compatibility remains unverified. No new compatibility claim, dependency change, database change, or test execution is part of this review.

## Goals vs. Non-Goals

**In scope:** six authenticated prototype-derived sections; server-enforced section access; grouped filters; maintainable components; the confirmed daily-report/publication lifecycle; MoonShine identity, permissions, input, assignments, and reference-data administration; schema/form adaptation; preservation of reference records and departments; reconfiguration of test users/access/assignments; imports into selected predefined tables. Attendance is the first pilot, not the entire product.

**Outside initial scope unless separately agreed:** preservation/migration of existing MoonShine analytics; anonymous access; generic BI or import engines; arbitrary tables from workbook headers; automatic HTML conversion; block-permission editor; row-level security; department-specific calendars; mobile adaptation; a second account system by default; speculative infrastructure. Removing old analytics code is a separate implementation decision.

## Alternatives Weighed

| Option | Benefit | Strongest objection | Decision meaning |
| --- | --- | --- | --- |
| Blade components with JavaScript | Closer to existing stack and owner experience. | Connected interactive state still needs clear ownership. | Not selected; fallback only if the pilot shows unacceptable maintenance cost. |
| Vue with Inertia | Components and UI state support grouped interactions while Laravel owns server behavior. | Learning, integration, dependencies, and manual HTML translation. | Selected; validate through attendance and one real revision. |
| Separate frontend/API | Could support independent clients. | Extra contract and delivery surface without a stated need. | Reviewer recommendation: do not pursue now. |
| Generic engines or automatic conversion | Might reduce repetition after stable use cases emerge. | Insufficient examples and boundaries today. | Outside current scope. |

Do not build two full pilots or reopen framework selection without concrete evidence.

## Key Decisions & Staging for Next Steps

Vue with Inertia, attendance first, prototype authority, independent dashboard grants, MoonShine administration/input, and the confirmed publication rules remain settled. The sequence below is recommended design work, not authorization for implementation or dependency changes.

1. **Extract the attendance contract.** Map prototype blocks, interactions, filters, formulas, and expected examples to real sources. Identify form/schema gaps and define shared-login and permission-dependent journeys.
2. **Specify remaining pilot details.** Design annual calendar entry and coverage checks, including the year boundary, without ongoing deadline rescheduling. Clarify explicit no-data handling for adapted forms. Agree viewing grants and pilot workload/acceptance targets.
3. **Design the bounded publication slice.** Include attendance's daily-report dependencies, draft/published separation, snapshot interpretation, cutoff races, repeatable closure, failure visibility, and coherent rollout. Choose storage and scheduling details here without building a generic platform.
4. **Implement and assess the pilot only when authorized.** Verify installed versions and prospective package compatibility, obtain dependency approval, then check the examples below and rehearse a prototype revision.
5. **Expand from evidence.** Extract remaining sections, including SSZ and map meaning/data, from the HTML. Define the first import separately when its table/workbook is available; its missing sample does not block concept progress.

Suggested pilot acceptance checks:

- Presentation, interactions, formulas, missing-data distinctions, and figures match the prototype-derived contract and agreed examples; old analytics tests are not expected results.
- Normal completion publishes all forms together; drafts/failed corrections preserve the last publication; current assignments and carried-value confirmation are checked on completion.
- Deadline examples cover completed-version priority, eligible whole-form fallback, saved-but-entirely-ineligible incomplete reports, and absent overdue reports without zeros.
- Enterprise-calendar weekends/exceptions, late open forms, concurrent changes, delayed/repeated closure, and failed closure are handled according to the designed contract.
- Published history survives source edits/deletion/date changes; relevant import paths cannot silently overwrite confirmed versions. First-import publication tests belong to that importer delivery.
- Unauthorized page/data/detail access is rejected; shared login, form entry, and return journeys work. Required MoonShine capabilities and preserved reference relationships remain intact through rollout.
- Filter overlap, reset, rapid changes, navigation, and automatic refresh preserve the agreed scope and interactions.
- The owner can understand and maintain one transferred HTML revision; response time and freshness meet agreed targets under the representative workload.

## Open Owner Decisions and Deferred Design Inputs

- Design annual calendar entry and explicit handling of missing coverage, including deadlines crossing into the next year. Ongoing calendar revisions and deadline rescheduling are outside the first-stage workflow assumption.
- What viewing grants and landing/return journey apply to each department/user situation, including no department or no grants? Is there any concrete need beyond current single-department membership?
- Which prototype ambiguities, field mappings, filter overlap/reset/persistence cases, and adapted no-data rules remain after extraction, and who resolves them? Extract SSZ/map behavior before asking for missing detail.
- What data volume, response time, freshness, revision-transfer effort, browser versions, and Safari requirement define acceptance? The proposed five-second refresh target is not approved yet.
- Which predefined table and sample workbook come first, with what uniqueness, duplicate/invalid-row, correction/retry, and historical-publication behavior? Decide before that importer ships, not before continuing this concept.

Storage structure, locking, scheduling, refresh transport, and detailed component boundaries belong to design. They are not new owner policy questions or grounds to reopen the selected stack.
