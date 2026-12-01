# Manufacturing dashboard and departmental reporting

* **Author:** Project owner with Codex
* **Status:** Approved design, finalized 2026-11-09; administration, database-only data sources and delivery sequence updated by the owner on 2026-11-30.
* **Date:** 2026-11-02
* **Predecessor:** [Reviewed concepts brief](./concepts_brief.md)

## Overview

Provide an authenticated manufacturing dashboard separate from the MoonShine administration interface. Department users explore the sections they may view, apply filters, and inspect supporting details. Users responsible for reporting enter assigned forms in MoonShine and publish a departmental report. Dashboard viewing permissions are independent of form assignments.

The agreed frontend is Vue with Inertia within the Laravel application. Laravel owns access checks and production calculations. MoonShine retains authentication, roles, departments, permissions, form creation and assignment, data entry, imports, and reference-data management for both interfaces. These are predecessor decisions, not newly selected architecture.

The full dashboard includes safety, attendance, SSZ, emergency assignments, quality, equipment, and a map. Attendance is the first pilot and must exercise the reporting lifecycle as well as its interface. The current reference [dashboard_demo_data1.html](./dashboard_demo_data1.html) is fixed until production release by the owner's decision on 2026-11-30. It defines the required appearance, interactions, filters, and metric behavior. Earlier archive imports and section implementations used dashboard_v3_6.html; their historical provenance remains unchanged. Existing MoonShine analytics do not define the new dashboard's formulas or acceptance results.

A separate person develops HTML prototypes with AI, and the project owner translates them into application components. No further prototype revisions are expected before release. Components remain separate so future maintenance preserves authorized data access and publication rules.

### Database-only data contract — owner decision, 2026-11-30

The released application must have no REAL, REAL-ASR or DEMO modes, labels, badges, source selectors or mode-dependent data branches. The frozen HTML remains the reference for layout and interactions, but its source-mode controls are explicitly excluded from the production interface. This decision supersedes earlier requirements to reproduce those controls or archive-mode labels exactly.

All business data displayed by the dashboard must be persisted in the application database: input facts, plans, reference records, imported records and retained history. Laravel derives totals and indicators from the authorized eligible database records. Calculated values need not be stored again if they can be reproduced from those records. Production requests must not read business values from embedded HTML/JavaScript arrays, static JSON snapshots, browser storage, generated demo records or fallback constants. With no eligible database data, show the agreed empty/incomplete state instead of sample values. Static visual assets are not business data sources.

For every dataset required by a section or block, define its database tables and fields and provide its planned input path before accepting the block:

- **Manual input:** create or adapt the required MoonShine form, its validation and reference data, assign it to the responsible department, and preserve the approved reporting/publication rules where it is part of a daily report.
- **Excel input for selected datasets:** implement a table-specific import into predefined database fields. Confirm the workbook, sheet/header mapping, types, business key, duplicate handling and publication/update behavior for that dataset. Excel is an input channel; the dashboard reads the committed database records rather than the uploaded workbook. An importer does not become a replacement for all manual forms.

Record the primary input path per dataset. Manual entry and import are not assumed to write the same table; any necessary combination requires an explicit ownership and conflict rule. Existing historical-date, validation, duplicate-rejection and immutable-publication requirements remain in force.

Previously approved historical transfers are retained in the database. They are not a separate REAL-ASR runtime mode or an ongoing HTML-based source. Present historical periods through normal period/history views, with authorized record details where needed. Keep source identifiers and eligibility/ambiguity metadata internally for traceability and reconciliation; removing a mode must not make unverified evidence a production figure or count the same fact twice. New business data must have a form or a defined Excel import path. Do not delete retained history as part of removing source modes.

## The Problem

The application already supports departmental data entry, but its administrative analytics are not the chosen presentation for production users. The standalone HTML prototype expresses the intended experience yet contains its own data and browser behavior. Copying it directly would not establish production data ownership, access enforcement, or reliable reporting history.

The current save model handles individual assigned forms. The agreed workflow instead publishes a daily departmental report only when all required forms are ready, with a specific fallback at the submission deadline. An editable draft must never replace the last completed report in dashboard calculations. This publication boundary is necessary even for the first attendance page.

Reports also need an unambiguous reporting date and deadline. Users must be able to enter a day's figures from that day's start until the next enterprise working morning, then lose manual editing access. Missed and incomplete reports must remain visible as such rather than appear as zeros or silently disappear. Changes to shared values must not change previously confirmed report values.

The project owner has limited Vue experience. Componentization must be validated by a real prototype revision, not merely by producing a working first screen. Schema and form changes are allowed, but existing departments and reference data must survive them.

## Goals

1. **Deliver the agreed user-facing interface.** Build the agreed authenticated sections from the HTML prototype, starting with attendance. Support section-wide and grouped filters and detail interactions. Resolve prototype ambiguities explicitly rather than substituting existing MoonShine analytics.

2. **Separate viewing and input access.** Enforce department section grants on server responses as well as navigation. Preserve the existing input principle: ordinary users work with active forms of their department; superusers may work across departments and manage assignments. Do not introduce a separate report-approver role. Retain one sign-in journey across dashboard and MoonShine; its integration details remain to be designed.

3. **Publish dependable departmental figures.** Group assigned forms into a report for a department and reporting date. Allow independent draft saves. Normal completion requires every assigned form to pass validation, including daily confirmation of applicable monthly or continuing values. Publish all forms together. While corrections remain unfinished, calculations use the last completed version in full.

4. **Apply the agreed reporting calendar and cutoff.** Use one enterprise calendar, entered by an administrator once per year, for all departments. Entry opens at 00:00 on the reporting date and closes at 09:00 on the next working day, in Europe/Moscow. A normal Friday report therefore remains open until Monday before 09:00. No separate reports or deadlines are required for calendar non-working days. Closed reports cannot be edited manually, including through alternate application paths.

5. **Represent missed reporting honestly.** Apply the following outcomes at the deadline without substituting missing data with zeros:

   | Saved state at cutoff | Published outcome |
   | --- | --- |
   | A completed version exists, with or without unfinished corrections | Keep that completed version in full. |
   | Drafts exist but no completed version | Mark the report incomplete; include only fully filled, validated whole forms with required confirmations. Exclude incomplete or empty forms as whole forms. |
   | Neither a completed version nor a saved draft exists | Mark the required report overdue; publish no invented values. |

   An explicit valid no-data confirmation remains distinct from an untouched form. Precise adapted-form behavior will be specified with the form definitions. Unpublished corrections remain separate from the published outcome.

6. **Keep closed history dependable.** Preserve confirmed values so later changes to plans or other shared data do not silently recalculate earlier days. New assignments become mandatory for applicable open, unfinished reports, but do not reopen closed reports. The operational assumption is that new assignments occur after 09:00. The design must identify how to preserve the meaning of historical values as forms and reference data evolve.

7. **Support the agreed input and import scope.** Adapt tables, forms, and reference structures to prototype requirements. Import into predefined tables using mapped headers. If any incoming row duplicates an existing record, reject the entire workbook atomically, show the Excel row numbers of the duplicates, and allow resubmission after correction. Historical dates are allowed. Confirmed report versions remain immutable.

8. **Make component maintenance demonstrable.** Transfer one subsequent HTML revision into the attendance pilot and verify its visual and interaction changes without altering unrelated behavior or publication rules. The owner must be able to understand and maintain the resulting code. Detailed component boundaries remain an architectural decision.

9. **Meet the actual usage context.** Verify the first release on desktop PCs and laptops in Firefox, Edge, Chrome, and Yandex Browser. Defer Safari verification until there is a business need. Support up to 50 simultaneously open dashboards. In the Attendance pilot, for periods up to one year under that load, at least 95% of filter applications must display the updated chart within two seconds. Measure in the browser from applying the filter until the chart shows the selected data. Check for published changes every 60 seconds while retaining active filters and interactions.

   Run acceptance checks on the latest stable releases of all four required browsers as of the test date. Record the exact versions tested and account for any necessary workstation browser updates at rollout.

   Verify Attendance performance in an isolated test database with synthetic data covering one full year of the enterprise working calendar and the actual list of divisions required to report attendance. Include complete and incomplete reports and overdue outcomes. Keep the production report history empty at cutover.

10. **Preserve required project data during adaptation.** Retain departments, reference records, and meaningful relationships. Test reports can be recreated; users, roles, permissions, and assignments can be reconfigured. Do not use a blanket database reset. Verify the required MoonShine administration and input capabilities under the new reporting rules.

## Non-Goals

- Anonymous dashboard access or an independently deployed frontend/API platform.
- Preserving the formulas, filters, presentation, or analytical test expectations of existing MoonShine analytics. Removing that code is a separate implementation decision.
- A generic BI builder, generic form/import engine, arbitrary database tables generated from spreadsheet headers, or automatic HTML-to-Vue conversion.
- A full block-permission editor, row-level data restrictions, or department-specific reporting calendars in the first delivery. Component boundaries should allow later block restrictions without implementing them now.
- Mobile adaptation in the first delivery; it remains a possible later extension.
- Ongoing calendar editing and retroactive deadline rescheduling. The administrator fills the enterprise calendar in advance, including next-year dates needed to close December reports.
- A manual historical-edit exemption, a new moderation stage, or a special workflow for assigning forms to an already completed report before 09:00.
- Selecting storage structures, locking, scheduling, refresh transport, new packages, or a universal history/versioning framework in this first section.

## Technical Plan (Architecture)

### Evidence and scope

The current `DataEntryReport` belongs to one assignment, not to a department-wide daily publication. `DataEntryService::save` checks assignment activity and the submitted version, then overwrites current form values/rows in a transaction. It appends a `DataEntryRevision` containing a JSON snapshot. Draft correction can therefore replace the current payload even though an older revision exists.

Current migrations put business values in typed tables such as `entry_attendance`. The later `2026_10_07_082113_remove_legacy_json_data_entry_storage.php` removed generic JSON business-data storage while keeping revision snapshots. Neither alternative below proposes returning all analytical values to generic JSON blobs. Existing field definitions are evidence of structure only; they do not determine the new dashboard formulas.

The initial schema inspection failed because the local database was unavailable. Subsequent successful Boost queries verified the actual `dashboard` schema, including assignments, reports, audit revisions, attendance, and reference tables. No database writes were performed.

### Decision A: editable and published data

**Owner selected alternative B: typed tables with distinct report versions.** The alternatives below record the choice and its trade-offs. Normal whole-report completion, unchanged completed versions during corrections, and eligible-form publication at closure remain required. This does not change the approved access rules, calendar, or Excel date exception. Exact table names and implementation files remain to be designed.

Both alternatives need a department/date report record that identifies the published version and separates that version from work in progress. Normal completion must select a consistent set of forms; the fallback must publish only eligible whole forms. A publication also needs retained carried values and the context necessary to interpret them. Neither option makes historical data immutable automatically: every mutation path must enforce that boundary.

| Alternative | Mechanism | Trade-offs | Where it becomes unsuitable or fails |
| --- | --- | --- | --- |
| A. Separate working tables and published tables | Continue editing typed form records as work in progress. At completion, copy validated values into typed publication tables associated with a new daily-report version. Switch the report's published-version reference only after the entire publication is ready. Dashboard calculations read the publication tables. | Clear separation of editable data and analytical data; corrections cannot alter published rows through an ordinary draft write. Requires copying and mapping for each form and coordinated schema changes in working and publication tables. | Frequent field changes become expensive if both representations drift. Missing copied fields or a non-atomic publication can produce incomplete results. Versioned publication rows still need protection from later edits/deletes. |
| B. Typed tables with distinct report versions | Store typed business rows under explicit versions. Published versions are read-only; a correction starts or uses a separate editable version with its own rows. Completion changes which complete version the daily report exposes to calculations. | One typed representation per form can serve both draft and publication versions, reducing duplicate schemas and copy mappings. Requires version-aware reads, relationships, unique constraints, editing, and cleanup throughout the input paths. | Any query that forgets to restrict to published versions can include drafts or count several versions. Shared mutable rows, broad delete operations, or incorrectly scoped uniqueness can damage history or prevent valid revisions. |

Alternative A was not selected. Alternative B avoids maintaining separate working and publication schemas, but requires explicit version selection in every analytical query. The assignment-oriented save lifecycle must change; the existing audit revision number is not by itself a daily publication version. Query performance must be checked against the prototype-derived attendance workload.

### Selected version behavior

- The department/date report has a current published version, when one exists, distinct from its working version. Historical published versions remain identifiable.
- Typed form values belong to a specific form version. A daily-report version selects a form version for each included form. Saving a correction must not update rows used by any published report version. Shared monthly or continuing values used in a publication retain the confirmed values or immutable source references required by the brief.
- Completing a report checks the current assignments, all required forms, confirmations, access, and deadline. The published reference changes only after successful completion of the whole operation. Failure leaves the previous publication unchanged.
- Dashboard calculations select only the current published version for each report and only eligible forms within it. They must not aggregate all historical versions or include a working version.
- At closure, an existing completed version takes priority. Otherwise, saved drafts produce an incomplete publication containing only eligible whole forms; no saved report produces the overdue outcome without numeric values. Detailed representation of form eligibility is still to be designed.
- Unchanged immutable form versions are reused, as selected in Decision C. Exact uniqueness constraints and retained interpretation metadata will be resolved before the file-level implementation plan.

Example: publication V1 contains attendance 100. A separate working V2 contains 95 after editing. The dashboard continues to read 100 until V2 is successfully completed and selected as the publication. If closure occurs first, V1 remains selected. Queries never sum V1 and V2.

### Decision B: how open dashboards learn about publication changes

**Owner selected alternative A: periodic checks every 60 seconds.** The dashboard checks for changed publication state through authorized server requests and loads affected data only when necessary, using its active filters. Draft saves do not trigger publication refresh. The alternatives below retain the reasoning for the selection; WebSockets are not selected. In normal active-tab operation, detection may take up to one interval, followed by request and calculation time. Network loss or suspended browser tabs can delay it further.

| Alternative | Mechanism | Trade-offs | Where it becomes unsuitable or fails |
| --- | --- | --- | --- |
| A. Periodic checks | An open dashboard makes an authorized change check every 60 seconds, then reloads affected data when necessary. | No persistent connection service; update delay includes the check interval plus network and calculation time. Requests continue even without changes. At 50 active tabs, the baseline is 50 checks per minute (about 0.83 per second on average), excluding data reloads and user actions. This is arithmetic, not a measured capacity claim; requests may arrive in bursts. | Expensive checks, synchronized clients, or frequent full recalculation can create avoidable load. Browser timer throttling can delay background tabs; connection recovery needs a fresh check. |
| B. Server notifications over WebSockets | After publication commits, the server notifies authorized connected dashboards that data changed; clients request the affected data with current filters. | No repeated change checks during normal connected operation and potentially lower notification delay. Requires a persistent connection service, connection authorization, deployment support, and reconnect handling. No provider/package is selected yet. | Lost notifications or disconnected clients can leave stale data unless reconnect/resynchronization is designed. Incorrect channel authorization can disclose activity or data. Additional service operations may outweigh the benefit for infrequent publications. |

For either option, displayed filters and detail interactions must survive refresh, obsolete responses must not replace newer results, and server-side permissions remain authoritative. WebSocket transport does not itself replace data authorization. Laravel documentation confirms private channel authorization; exact integration with MoonShine and the installed package set remains unverified: [Broadcasting](https://github.com/laravel/docs/blob/13.x/broadcasting.md).

### Decision C: representing unchanged forms in a new report version

**Owner selected alternative B: report versions reference immutable form versions.** This refines the selected typed-version model; it does not reopen the choice between separate publication tables and versioned tables. The unselected full-copy alternative is retained below for its trade-offs. Normal publication still selects a whole daily-report version, not independent form publications.

| Alternative | Mechanism | Trade-offs | Where it becomes unsuitable or fails |
| --- | --- | --- | --- |
| A. Full copy per report version | Starting a correction copies the prior version's typed form rows into a new working report version. Edits affect only that new set. | Each report version is self-contained; ownership and analytical joins are direct. Unchanged forms are duplicated, increasing storage and copying cost. | Large reports or many corrections can make copying slow and storage-heavy. An incomplete copy must never become an editable or published version. |
| B. Report version references immutable form versions | A report version selects a version of each form. Unchanged forms reuse immutable form versions; editing a form creates a separate working copy of that form. Publication selects a consistent set of immutable form versions. | Avoids copying unchanged forms, but introduces separate report and form version relationships and more complex cleanup and access paths. | Editing a shared form version or deleting it while still referenced can change multiple historical reports. Queries must consistently follow the selected form versions rather than current form records. |

No shared published row may be modified. Daily carried-value confirmation and report-level eligibility belong to the reporting date/version, even when the underlying unchanged values are reused. Exact schemas and copying/locking operations remain to be specified.

### Selected form-version flow

1. An editable daily-report version identifies the forms required for that reporting date. For an unchanged form, it can reference an existing immutable form version. An unchanged numeric value alone does not imply that daily confirmation has been given.
2. Editing a previously published form creates a separate working form version. Only that form's values/rows need copying. Other forms retain their existing immutable references. Saving further draft edits does not alter any published form version.
3. Completion validates the report's required forms, their selected versions, carried-value confirmations, access, and deadline as one consistent operation. It makes newly published form versions immutable and selects the completed daily-report version for dashboard reads. No partial switch is visible if completion fails.
4. Incomplete-report fallback selects only eligible whole form versions when no completed daily-report version exists. Excluded draft content remains separate. Where a completed daily-report version exists, closure keeps its entire selected set of forms unchanged.
5. Analytical queries follow the report's current publication to its selected eligible form versions. They must not sum all revisions or read a form's latest draft merely because it is newer. History retention or cleanup must not delete a form version still used by any retained publication.

Example: published report R1 references attendance A1 and quality Q1. Correcting attendance creates report draft R2 referencing new attendance draft A2 and unchanged Q1. The dashboard reads A1 + Q1 until R2 completes, then reads A2 + Q1. Q1 remains unchanged in both reports. This example does not prescribe the actual attendance or quality fields.

### Decision D: sign-in entry page

Existing code routes MoonShine login through `HybridLoginRequest` and `HybridAuthenticationService`: local accounts and LDAP authentication both produce the existing `MoonshineUser` identity; the request signs in with the MoonShine guard and regenerates the session. Preserve that identity and authentication behavior for the agreed shared sign-in. Choosing the page below does not authorize a second user store, password mechanism, or independent session.

**Owner selected alternative A: the existing MoonShine login page.** Guests reaching the dashboard use the existing sign-in page and return to an authorized dashboard destination after successful authentication. Preserve the existing local/LDAP authentication service, user identity, and guard. Do not introduce a separate dashboard login page or a second session. The alternatives below retain the trade-offs; exact redirect and logout integration still needs verification against the installed package.

| Alternative | Mechanism | Trade-offs | Where it becomes unsuitable or fails |
| --- | --- | --- | --- |
| A. Existing MoonShine login page | Guests reaching the dashboard use the existing login form, then return to an authorized dashboard destination. | Reuses the current login UI/request path; the entry page retains MoonShine's appearance. Intended redirects, users with no dashboard grants, and logout still need verification. | A default admin redirect may send dashboard-only users into the wrong interface unless explicitly handled. The existing appearance may not meet the desired entry experience. |
| B. Separate dashboard login page using existing authentication | Provide an application login page in the dashboard UI while reusing the existing identity/authentication service and guard. | Allows a separate entry experience, but adds login-page and request integration to maintain and test. Local/LDAP behavior, validation, rate limits, session renewal, remember policy, and errors must stay aligned with the existing path. | Duplicated authentication handling can drift or miss protections; a separate guard/session would break the shared-login requirement. |

No new login-page layout or styling is required. The owner selects the general overview as the dashboard landing page after login, not the last visited section. The overview includes only indicators belonging to sections the user may view; the administrator sees all. Check these permissions before assembling response data, not only when rendering cards. Successful login alone must not grant access to a section. Any internal return routing must respect this selected post-login overview behavior.

The owner confirms an operational assumption: a user assigned input forms is also granted dashboard access; a forms-only user journey is not expected and will not receive a separate landing workflow. Input assignments and dashboard viewing grants remain independent permissions: assigning a form does not automatically grant viewing access. This assumption does not bypass server authorization if a configuration is incomplete or permissions are later revoked.

### Decision E: component reuse across sections

The prototype contains shared presentation helpers such as `panel`, shared range state, and section-specific rendering functions for quality, equipment, and the map. These are evidence of repeated presentation, not a ready-made Vue component contract. Do not carry its global mutable state or successive renderer overrides directly into Vue.

**Owner selected alternative A: section-owned chart and table components.** Each section owns its domain blocks, chart configuration, table behavior, and interactions. Calculations and access checks remain in Laravel. Small shared controls such as buttons, panel shells, and date inputs may be reused. Do not introduce a universal chart/table component that couples independent section revisions. The alternatives below retain the trade-offs.

| Alternative | Mechanism | Trade-offs and failure conditions |
| --- | --- | --- |
| A. Section-owned chart and table components | Attendance, equipment, and quality own their chart/table components. Reuse small controls, but keep chart configuration and interactions local to each section. | A prototype change stays local and is easier to trace. Similar chart/table behavior may be duplicated and fixes may need repetition. Unsuitable if many sections must evolve identically. |
| B. Shared chart and table components with section wrappers | Common chart/table families implement repeated presentation and interaction behavior; section blocks supply data and supported settings. | Shared fixes propagate across sections and reduce repetition. Changing a common component requires checking every consumer; divergent prototype revisions can produce excessive options and conditional behavior. Unsuitable if most blocks evolve independently. |

Actual component names and boundaries will follow extraction of the attendance prototype. This choice concerns the extent of reuse, not permission to change appearance or choose new UI dependencies. Section-owned components may use the same underlying chart library without sharing a universal product-level chart component. Section/group filter ownership must remain explicit; independent component files do not imply independent or conflicting filter state.

### Attendance data and retained history

The owner previously approved transferring the existing selector archive as well as implementing operational attendance. The 2026-11-30 database-only contract retains that content but supersedes the separate archive/source-mode selector. This is a one-time historical transfer, not an ongoing meeting-ingestion feature. Preserve the distinct historical records and their meaning in the database; do not replace them with ordinary daily-report history or expose a REAL-ASR mode.

Historical extraction sources: `renderPersonnel` (line 13199), `attendanceHeat35` (13296), `archivePersonnel35` (13298), and `attendanceEvidence35` (13299) in `dashboard_v3_6.html`. These references document the original transfer baseline, not a required runtime file or the current production mode structure.

- Operational attendance includes plan/fact comparison, a ratio indicator, data-coverage information, department/date items, absence values, and detail interactions.
- The archive provides selector-meeting dates, a department-by-date matrix, a selected department's series, collapsible reported values, and a table of primary records with source-fragment access.
- The archive distinguishes meeting date from the period described by a reported value. It can contain multiple candidate records for one department/date; do not silently pick one or sum ambiguous candidates.
- In the prototype, records failing its `asrSafe` check remain visible as recognized evidence but are excluded from numerical comparisons. Preserve that separation; the exact safety predicate and source metadata must be extracted before defining the import contract.
- Archive evidence and published daily forms are different sources. Do not add the same attendance twice or merge their publication/confirmation rules implicitly. The current archive refers to embedded selector records, not a demonstrated production ingestion service.

Archive scope is limited to the existing content embedded in the prototype. New selector-meeting uploads, speech recognition, and an ongoing archive import workflow are outside this delivery. Extraction, source storage, viewing permissions, and provenance still need a bounded technical design. The transfer must preserve source identifiers, reporting periods, ambiguity markers, and source evidence without treating recognized text as automatically validated production figures.

### Decision F: storage for the one-time selector archive

Historical transfer acceptance compares the retained content and meaning against the v3.6 source: dates, report lists, unit/role information, evidence, unit history, source fragments, empty cells, multiple candidates and uncertain values excluded from numeric comparison. The final interface follows the current frozen prototype subject to the database-only contract; reproducing REAL-ASR badges, separate source modes or old source selectors is no longer an acceptance requirement.

The embedded ASR_ARCHIVE baseline contains 9 selectors, 755 report records and 1,046 facts. Of 189 Attendance facts, 164 satisfy the prototype's asrSafe predicate. Preserve metadata, source ordering, IDs, raw fragments, date/period and all flags and candidate values. Compare all source records by ID and content after transfer. As a spot check, open uncertain fact fact:2026-09-01:020:001 from the archive and compare its evidence to the prototype. Repeat the import and verify identical counts, links and values.

**Owner selected alternative B: dedicated archive database tables.** Import the existing prototype archive once into separate archive tables, retaining source identifiers, dates/periods, original fragments, and eligibility/ambiguity metadata. Laravel authorizes each archive data/detail request; Vue receives only permitted data. Do not bundle the complete archive into public JavaScript or place it at a publicly downloadable path. The file-storage alternative below is not selected. This decision does not change the typed version model used for new departmental reports.

| Alternative | Mechanism | Trade-offs | Where it becomes unsuitable or fails |
| --- | --- | --- | --- |
| A. Private structured archive files | Extract the fixed content into structured files outside the public directory. Laravel loads the archive and returns authorized filtered views and details. | Keeps a one-time historical collection separate from operational tables; few database changes. Parsing, indexing, and file deployment must be handled explicitly. | Large files or repeated full parsing can become costly. Public file exposure bypasses access checks. A growing editable archive would no longer fit this simple approach. |
| B. Dedicated archive database tables | Import meetings, records, and evidence into separate archive tables once. Laravel queries those tables for matrices, lists, and detail views. | Supports database filtering and relationships; fits database backup and inspection workflows. Adds schema, mapping, and a one-time import that must preserve all evidence and distinguish duplicate candidates. | Over-normalization can lose original context; unsafe re-import can duplicate records. Future schema changes and cleanup must not alter or remove historical evidence accidentally. |

The selected database approach adds no archive editor, new meeting uploads, or speech recognition. A transfer verification must compare source/record counts, stable identifiers, relevant values, and numeric exclusions with the prototype before acceptance. Repeating the transfer must not create duplicate archive records. Exact tables, relationships, extraction, and import execution details follow inspection of the embedded archive structure and verification of the intended database schema.

### Attendance field and calculation extraction

The prototype's structured attendance form (`dashboard_v3_6.html`, lines 13214 and 13223) contains four independently entered fields: plan, fact, absent, and absent without valid reason. Each accepts a non-negative integer. `nullableNumber35` (13218) preserves blank input as null, not zero. The prototype explicitly states that absent is entered independently; do not silently derive it as plan minus fact or inherit old MoonShine validation assumptions.

`sumPF` (12640) computes totals across selected records and the ratio of total fact to total plan, not the average of per-record percentages. If any selected row lacks plan or fact, it returns unavailable totals and an invalid-row count. Production queries first apply the agreed publication and whole-form eligibility rules; do not include excluded drafts as incomplete numerical rows. Every eligible operational form has a positive plan. If no form qualifies, show no data. Display 100% only when summed actual equals summed plan; retain sufficient precision to keep any lower result below 100%.

`asrSafe` (13151) permits archive numerical use only when `numeric_use` is true and `asr_uncertain` is not true. Archive exclusion remains separate from daily-report validation.

**Owner confirmed Today semantics:** Today means the most recent reporting day preceding the current date in the shared enterprise calendar, evaluated in Europe/Moscow. Thus an ordinary Monday displays Friday's reporting date, not Sunday. This intentionally replaces the prototype's `operationalRange` shortcut that subtracts one calendar day. Select the reporting date independently of whether its report has been submitted; do not silently fall back to an older completed report when the expected day's data is missing. The 09:00 cutoff changes publication/closure state, not the reporting date selected by Today.

The prototype's `coverage35` counts represented dates against calendar days. Production coverage uses the enterprise calendar to determine expected department reporting obligations.

**Owner confirmed completeness rule:** all four attendance fields (plan, fact, absent, absent without valid reason) are required for a fully filled form. Plan must be a positive integer. Actual, absent and absent without valid reason must be non-negative integers and may be zero. Blank/null is missing. Drafts may remain incomplete. Normal report completion rejects an incomplete attendance form; at the 09:00 fallback, the entire attendance form is excluded if any required field is missing or invalid. No-data markers must not bypass these four required values.

**Owner confirmed balance rule:** fact + absent must equal plan. Validate this on the server during draft saving when all three values are present, before normal completion, and when determining whole-form eligibility for fallback publication. A mismatch rejects the save or completion, or excludes the form from fallback. Do not silently adjust entered values. The rule is an explicit owner requirement, not an inherited MoonShine formula.

**Owner confirmed absence rule:** absent without valid reason must not exceed absent. Check this during draft saving whenever both values are present, as well as before completion and fallback publication. Invalid attendance is excluded as a whole form, not partially corrected or counted.

**Owner confirmed draft rule:** do not save inconsistent numeric values as a draft. Missing fields remain allowed in drafts, but a supplied plan must be a positive integer and all other supplied counts must be non-negative integers, and relationships are checked when their operands are available. Missing values must not be converted to zero to run a relationship check. A rejected draft save preserves the previous saved state and any published version; return field-specific errors. Normal completion and fallback eligibility additionally require all four values and both relationships to pass.

### Report publication and closure contract

The following flow follows the approved report/form-version model. It defines required outcomes without yet selecting concrete table names or a scheduler transport.

1. Resolve the reporting date and next working date from the prefilled enterprise calendar. Determine the department and its required assignments. Set the cutoff to 09:00 Europe/Moscow on that next working date.
   Use the Moscow launch date as the inclusive lower bound for manual reporting obligations. The first possible reporting date is the first enterprise working day on or after launch. Apply the same bound to scheduled catch-up and coverage denominators, including after restarts. Dates before launch create no expected or overdue reports. Historical Excel imports retain their separate date policy.
   When a department first receives the Attendance form after launch, its first required Attendance date is the first enterprise working day on or after the Moscow assignment date. Retain this effective date for readiness, closure, and coverage. An assignment on a working Monday after 09:00 applies to Monday, including an already open unfinished Monday report. Even if Friday’s closure runs late, Friday does not acquire that obligation. A weekend assignment starts on the next enterprise working day.
   The operating workflow assumes form assignments continue once made. Assignment removal and its effective date are outside the current scope.
2. On each draft save, authenticate and authorize the department, check the authoritative editing window and assignment activity, validate supplied values, and detect conflicting edits. Save only the editable form version. A failed save must leave the last saved draft and publication unchanged.
3. On normal completion, check the whole current required form set and daily confirmations, not just the form that was edited last. Publication must select one consistent report version and make its newly included form versions immutable together. Concurrent saves must not produce a publication assembled from different points in time.
4. For both draft saves and report completion, use the time the server received the request. A valid request received before 09:00 Europe/Moscow remains eligible even if it commits after 09:00. Reject requests received at or after the cutoff even if scheduled closure has not run. Closure must account for the outcome of eligible in-flight requests before finalizing the report. Verify both sides of the boundary for each action, including closure racing with a draft save or completion.
   Begin automatic closure no earlier than 09:01 Europe/Moscow. If a request received before 09:00 is still pending, wait for its committed success or recorded failure before closing that department’s report for that date. Wait for every such request on that report. Apply the closure rules to the last successfully saved state. A failed save leaves that state intact. Other reports close independently. Test both outcomes for a request still pending at 09:01, including a request queued before PHP starts.
5. Closure preserves an existing completed version. Otherwise it publishes only eligible whole forms from saved drafts as an incomplete report, or records an overdue outcome if nothing was saved. Repeating closure must return the same established outcome without creating new publications or duplicate obligations.
   Acceptance case for the overview: when drafts exist, no completed version exists, and zero forms pass completion validation at closure, show “Неполный отчёт · 0 из N форм заполнено”. Replace N with the number of forms required for that department and reporting date. This zero counts eligible forms only. The report contributes no numeric values to production indicators.
6. A dashboard request checks section grants and reads current publications only. It applies the selected date/department filters and returns the matching values together with completeness information. A permission failure does not return hidden values inside the payload.
7. Every 60 seconds, an open dashboard checks authorized values, report status and coverage for changes. On the next check after closure, refresh the affected blocks even if the numeric totals are identical. Keep the active filters and ignore responses for an obsolete selection. Draft saves alone do not trigger a refresh. Acceptance case: leave Attendance open for a department that owes a report but has saved nothing. After closure, verify that the next check shows the overdue status and current coverage with unchanged totals and filters.

### Critical user journeys for the attendance pilot

| Given | When | Then |
| --- | --- | --- |
| A user with attendance access is signed out | They open the dashboard and sign in through MoonShine | They return to an authorized dashboard destination using the same identity/session. |
| A department report is within its editing window | A user saves a valid but incomplete attendance draft | The draft is retained; it contributes no new published figures. |
| A working report contains every required valid form and confirmation | The user completes it before its deadline | All selected forms become the current publication together. |
| Attendance 100 is published | A user drafts a correction to 95 but does not complete the report | The dashboard continues to display the publication containing 100. |
| A completed version exists at the deadline | Automatic closure runs, including after a delay or retry | That completed version remains the sole current publication; unpublished corrections are not mixed in. |
| Only drafts exist at the deadline | Automatic closure runs | The report is incomplete; eligible whole forms contribute, other forms do not. |
| No draft or completed version exists for an expected report | Its deadline passes | The report is overdue and has no invented numeric values. |
| An ordinary Monday is the current Moscow date | The user selects Today | Filters select Friday's reporting date even if Friday's report is missing. |
| An archive record has uncertain recognition metadata | The user opens archive details | Source evidence remains visible, but excluded values do not enter numerical comparisons. |

### Decision G: totals when some departments have no eligible attendance

**Owner selected alternative A: display the available-data total.** Sum eligible published attendance forms for the active filter scope even when some expected departments have no eligible attendance. Explicitly label the result as based on supplied data and show which expected reports are missing, incomplete, or overdue. Do not present this subtotal as complete enterprise coverage. The alternatives below retain the trade-offs; withholding the total is not selected.

| Alternative | Behavior | Trade-off |
| --- | --- | --- |
| A. Display the available-data total | Sum eligible published forms and label the result as covering only supplied data, with missing/incomplete/overdue reporting coverage shown nearby. | Users can monitor available information, but the interface must prevent interpreting it as a full-enterprise result. |
| B. Withhold the overall total until coverage is complete | Keep available department values visible but show the overall total as unavailable while any expected attendance is missing/ineligible. | Avoids a partial number being mistaken for a complete total, but delays the overall indicator when even one department is late. |

Missing forms are never replaced with zero. Department details and overdue/incomplete statuses remain visible. Calendar date coverage and department attendance coverage need separate labels. For a multi-day selection, completeness must account for expected department/reporting-date pairs rather than counting a department as complete because it submitted on only one date. Exact display copy and component layout follow prototype implementation. A selection with no eligible forms has no numeric total; it is not a zero-valued complete selection.

### Dashboard administrator access

The owner confirmed three fixed roles on 2026-11-30. They use the existing MoonShine role relationship, with ID 1 retaining the framework's superuser meaning:

| Role | Public dashboard | MoonShine |
| --- | --- | --- |
| Administrator (1) | Every section automatically | All administration and reporting capabilities |
| Moderator (2) | Sections permitted to the user's department | Assigned forms and reports of their own department only |
| Basic (3) | Sections permitted to the user's department | No access, including direct page, resource, save and publication requests |

Every user managed through the administrator's user form requires one of these roles and a valid department. Roles are a fixed catalogue, not editable records. Existing users and departments are preserved: Admin becomes Administrator, Operator becomes Moderator, and Director becomes Basic. New users default to Basic; LDAP provisioning uses Basic by default and can use only a configured existing non-admin role. An LDAP user without a department has no departmental grants or reporting access until the administrator assigns one.

Only the administrator manages users, reference data, the enterprise calendar, department viewing grants and form assignments. Moderators cannot edit these settings, even for their own department. Role changes take effect on the next server request; the existing 60-second public refresh also updates navigation after a role change.

MoonShine groups navigation by task: **Отчётность** contains data entry and the enterprise calendar; **Подразделения** contains the department list and adjacent **Доступ подразделений** / **Назначение форм** pages; **Пользователи и роли** contains users and the fixed role catalogue; **Справочники** contains production reference data. The public overview remains a direct link. Moderators see the overview, reporting entry, and the emergency register when its daily form is assigned to their department. Both department settings pages select a department independently of the reporting date or calendar. The first saves the current public section grants; the second saves the assigned input forms. These controls are removed from the data-entry tabs. Granting a section never assigns forms, and assigning forms never grants viewing access. Only implemented public sections are selectable initially; add further section keys when their server-side authorization and pages are ready. Block-level grants remain a future extension.

A section grant covers all departments represented in that section, including the enterprise total and individual departments available through the filter. For example, an Assembly user with Attendance access may view any workshop’s attendance. Data entry still follows the user's assignments, reporting cutoff, and publication rules. The archive inherits section access, and administrators can view it.

Recheck current grants on every section, detail and polling request. If access to the open section has been revoked, the next request or 60-second check clears its displayed data, removes its menu item and returns the user to the authorized overview. Reject later direct requests for the section. Test that an earlier in-flight response arriving after the redirect cannot restore the revoked data.

### Single reporting owner per department

The owner states that each department has one responsible reporting person and does not expect monthly values to change between confirmation and completion. Treat this as an operating assumption; do not add a special reconfirmation workflow for that scenario in the first delivery. Retain the confirmed values with the published report as already required.

This assumption does not introduce a new responsible-user assignment model or revoke the existing superuser input access. Basic protection against stale saves and save/closure races remains necessary even with one person, because repeated requests or browser tabs can overlap. Those are implementation safeguards, not a new collaborative reporting workflow.

### Reporting period scope

The owner limits the initial viewing period to one year, with possible future support for multi-year analysis and arbitrary date ranges. Do not treat this display/query scope as permission to delete older reports or versions. Keep dates explicit in the data contract rather than assuming a single fixed year in storage.

Allow arbitrary inclusive date ranges of up to one calendar year, including ranges crossing year boundaries. Apply the same limit in the date picker and on the server. For example, accept 1 January through 31 December 2024 (366 days), and 1 July 2023 through 30 June 2024. Reject 1 July 2023 through 1 July 2024. Multi-year querying is future scope; the selection limit does not set a data-retention period.

### Deployment environment and offline operation

The owner specifies an on-premises Linux server with Nginx and no internet access. The application must run without public network services. Do not depend at runtime on CDN JavaScript/styles, hosted fonts, remote map tiles/geocoding, public authentication services, or cloud notification services. Existing LDAP connectivity is a local-network integration to verify, not permission to assume access to public networks.

Serve frontend bundles and required assets locally. The prototype scan found no literal HTTP/HTTPS URLs; this is not proof that all derived dependencies and future packages are offline-safe. Verify the map implementation, embedded source evidence, chart assets, and generated production build individually. The one-time selector archive must be available locally after transfer.

The server needs PHP/application/database runtime support plus an operating-system scheduler for closure work. Nginx alone does not execute scheduled Laravel commands. The exact process/scheduler arrangement, required extensions, permissions, and recovery checks belong in the deployment portion of the implementation plan; they have not yet been verified on the target host.

The owner confirms that development is not isolated. Prepare dependencies and compiled frontend assets in the connected development/build environment, then transfer a complete release to the offline Linux server. Do not plan production Composer/npm downloads from public registries. Build preparation must match the target PHP version/extensions and Linux platform; do not assume a Windows development dependency directory is a verified Linux release. Transfer and rollback must preserve local configuration, reference data, publications, and the agreed cutoff enforcement. The exact release packaging and deployment procedure will be specified in the implementation plan.

The target runtime is PHP 8.5 and MySQL 8 on Linux with Nginx. The exact MySQL 8 minor version remains a deployment inventory detail. Inspected Composer constraints allow PHP 8.5: project and locked Laravel 13.32.0 require `^8.3`, MoonShine 4.19.2 requires `^8.2`, and LDAPRecord Laravel 4.0.5 requires `>=8.1`. This is a check of selected declared constraints, not proof that every dependency, extension, or runtime behavior has been tested on PHP 8.5. Verify the complete dependency set and relevant tests on the target platform before release. Prospective Vue/Inertia versions remain to be checked before dependency installation.

### Architecture boundary and data flow

```text
Browser
  |-- existing MoonShine sign-in --> existing local/LDAP identity
  |-- MoonShine forms -----------> authorized draft/save/completion operations
  |-- Vue/Inertia overview ------> authorized publication queries
  |      and section blocks           |-- selected report + form versions
  |      60-second change checks      |-- separate selector archive tables
  |
Linux scheduler ----------------> deadline closure using enterprise calendar
                                      |-- keep completed publication
                                      |-- publish eligible fallback forms
                                      `-- record overdue obligation

MySQL: departments, grants, calendar, report obligations,
       report versions, form versions + typed values, archive evidence
```

These are logical responsibilities, not approved new top-level directories or final table/class names. Extend the existing Laravel structure and MoonShine input paths instead of leaving an older save route able to bypass publication rules. The shared calendar determines expected reporting obligations even when no user has opened a form. Section queries enforce viewing grants; draft operations enforce input access and deadlines separately.

The attendance page owns its chart/table blocks and filter state. Small common UI controls may be reused; domain blocks remain independent between sections. Inertia page delivery and periodic authorized change checks connect this UI to Laravel. Precise route names, response field shapes, locking/scheduler operations, component files, and migration details belong to the file-level implementation work and require repository verification before being treated as executable instructions.

## Alternatives Considered

This section consolidates the predecessor's `Alternatives Weighed` and the owner's subsequent architecture choices. The stated benefits and costs explain the decisions; they are not claims of measured superiority. The chosen approach still requires the pilot and target-platform checks.

| Alternative not selected | Benefit | Cost or limitation | Why it is not used in this design |
| --- | --- | --- | --- |
| Blade components with JavaScript instead of Vue/Inertia | Familiar Laravel templates and less Vue learning. | Connected filters and interactive blocks still require explicit client-state ownership. | Vue/Inertia was selected for the interactive component workflow. Blade remains a possible fallback only if the pilot demonstrates unacceptable maintenance cost, not a second parallel implementation. |
| Independently deployed frontend with a separately designed API | Could serve independent clients and release cycles. | Adds a separate interface and deployment surface without an identified client requirement. | The brief recommends against it; the approved plan keeps one Laravel application with Inertia. |
| Generic BI/form/import engines or automatic HTML conversion | Could reduce repetitive work after many stable patterns emerge. | Current forms and prototype revisions do not establish stable enough contracts; conversion would not settle metric meaning or authorization. | These are outside the agreed scope. Transfer concrete prototype blocks and design the first importer from a real table/workbook. |
| Separate working and publication table structures | Clearly separates mutable entry records from analytical records. | Every field change needs coordinated schemas and copying; mappings can drift. | The owner selected typed versioned tables instead, accepting stricter version-aware queries to avoid maintaining two business-data structures. |
| Full copy of all forms for every report revision | Each report version is self-contained and straightforward to inspect. | Duplicates unchanged forms and increases copying/storage with repeated corrections. | The owner selected report versions referencing immutable form versions, so only changed forms need new data. This requires protecting shared versions and their references. |
| WebSocket publication notifications | Can reduce notification delay and avoid periodic checks while connected. | Requires a persistent connection service, channel authorization, reconnect handling, and offline-server deployment support. | The owner selected periodic checks at 60 seconds and accepted that interval. No WebSocket service is needed in the current design. |
| A separate dashboard login page | Allows a dedicated entry appearance. | Adds request/UI integration and risks divergence in local/LDAP handling, throttling, and session behavior. | The owner selected the existing MoonShine login page, followed by the authorized general overview. |
| Shared universal chart/table components across sections | Common fixes can propagate once across all consumers. | Independent prototype changes can create excessive settings and cross-section regressions. | The owner chose section-owned graph and table components to keep revisions local. Small controls and underlying libraries may still be shared. |
| Private structured files as the archive's runtime store | Keeps a fixed dataset separate with few database changes. | Requires file loading/indexing/deployment handling and has weaker integration with database query workflows. | The owner chose separate archive tables and a one-time verified transfer. This does not add an ongoing archive ingestion service. |
| Suppress the overall attendance total until all departments report | Avoids displaying a partial number as if it were enterprise-wide. | One missing department hides otherwise usable aggregate information. | The owner chose totals from eligible supplied data with explicit coverage/missing-report information. Missing data is never treated as zero. |

These decisions do not authorize additional dependencies or production changes. The implementation plan must still select and verify concrete package versions, actual schema changes, routes, processes, and files within the approved architecture. New impactful alternatives discovered during that work require owner review rather than silent selection.

## Open Questions

- Source inspection confirmed that the root currently redirects to /admin and MoonShine uses its configured guard. Its login controller uses the intended URL with moonshine.index as fallback. For the first release, clear any saved destination on successful local or LDAP sign-in and send the user to the authorized general overview, including when sign-in followed an expired session on a form link. Test both direct sign-in and a stored form URL; changing only the fallback leaves the latter case uncovered. With a valid session, a permitted direct form link opens the form. Verify logout invalidates access to both interfaces.
- What exact data fields, units, formulas, and filter behavior does the prototype require for attendance and then the remaining sections? Which cases require clarification after inspecting the prototype?
- How should the selected report/form-version model represent form eligibility, daily confirmation, historical interpretation, and automatic closure? Reuse of unchanged immutable form versions is settled.
- How will closure enforce the agreed cutoff consistently during concurrent requests and retries?
- Which predefined table and workbook come first, and which fields identify a record? Publication timing is settled: a successful import makes its data available as soon as the transaction commits. Open dashboards with access to the affected section pick up the change on their next 60-second refresh. Rejected imports leave published values unchanged.
- Define the one-time extraction and storage of the existing selector archive, preserving source evidence and numeric-eligibility rules. Future meeting ingestion is excluded.

## Detailed Implementation Plan

### Current delivery order — owner update, 2026-11-30

**Overview operational-state layout — 2026-11-30.** The “01 / Оперативное состояние” block follows the frozen prototype's six-card order, three-column desktop grid, category icons and colors, headings, centered indicators, rings, timeline, small charts and footers. `OverviewCard.vue` owns the shared card shell; `OverviewOperationalState.vue` owns this block. Existing database queries, latest-reporting-day semantics and department grants remain in force. Safety, Attendance, SSZ, Emergency Assignments and Quality cards appear only with their corresponding access grant; Reports remains an inactive placeholder without invented values. Historical SSZ bars and Quality bars link to the corresponding day, and a Safety marker opens its event without navigating away. Source-mode labels remain excluded. Browser checks cover light/dark themes, keyboard and nested-chart interaction, restricted access, and 1920/1366/760/390-pixel layouts.

**Sales and marketing (ОПиМ) — 2026-12-01.** The departmental `opim` grant covers the two contract registers, their dashboard card and workbook downloads. Both source sheets dated 10 November 2026 seed the test database (32 and 45 positions). Each sheet has independent period and currency filters, drill-down, a searchable register and a printable workbook. MoonShine assigns manual entry and Excel import separately to departments. An import appends previously unseen engine designations within the selected sheet, reports duplicate counts and publishes the batch atomically. Manual changes use the sheet revision to detect concurrent updates. Amounts are stored in minor currency units, with RUB and USD reported separately.

**Service KPIs — 2026-12-01.** The KPI menu and overview card open the service-by-month matrix under a separate department viewing grant. The 2026 database archive contains the January–October sheet with 57 services, 167 indicator rows and 1,660 filled values. The unweighted mean uses individual numeric values. A service deviates when any selected indicator is below 100%, while the overview chart counts services whose monthly mean is below 100%. The cell detail retains the source book, sheet and original coordinates. Administrators assign the separate XLSX import permission to departments. An import appends only unpublished months for the chosen year. Published months and wholly empty months are skipped and listed in the result. A zero is a reported value. Validation completes before publication. The import page provides a worksheet template for the missing months.

**Shift production targets (ССЗ) — 2026-12-01.** The current reference covers 2,494 department rows and 191 daily reconciliation totals from January 26 through November 20, 2026. After migrations, `php artisan dashboard:import-ssz-archive` loads the bundled archive into the database and can be repeated. The revised October 13 sheet supersedes the earlier snapshot while retaining its source links. Department totals for the full selection are 78,547 planned and 78,504 actual. Daily plan and actual forms continue to feed the section only after report publication. The yearly entry view offers independent workshop/category groupings in the ranking and matrix, a shortfall filter, monthly and workshop drilldowns, and source records. The chart labels its visual offset by number of shortfalls. The October workshop 18 snapshot is accessible from the collapsed legacy link on the overview under the SSZ grant.

**Fan production schedule — 2026-12-01.** The Key Results card and the Production menu open monthly schedules, date and product charts, and the sortable release matrix. The fans department grant controls viewing independently of the workshop 18 data under SSZ. The database starts with 11 prototype releases: October 2026 has 23 planned and 23 completed, November has 23 planned and 15 completed as of November 20. Missing actuals remain empty. MoonShine has a separate form for advance plans and subsequent actuals, outside the daily report. The administrator assigns manual entry and XLSX import independently to departments. The «Вентиляторы» worksheet adds releases by model and planned date. Duplicates are skipped and counted. Invalid data cancels the entire import. Published changes reach open dashboards on their next refresh (up to one minute).

**Cash flow — 2026-12-01.** The Financial Reports menu and the Key Results card open cash flow, bank balances and monthly income/expense detail down to the source row. The annual statement is stored in MySQL. The owner approved the 2026 prototype amounts for the test database; new installations receive the blank structure, and the optional CashFlowArchiveSeeder loads the initial test figures. The cash_flow department grant controls viewing. Administrators may import, and moderators require an independent import assignment for their department on the form assignments page. The XLSX worksheet «Данные ДДС» replaces only the selected year after validation of all rows. It retains explicit zeroes, missing amounts, the January opening balance, balances on the first of the following month, and the month-specific article hierarchy. Summary flows remain independent of calculated detail totals. Duplicate keys cancel the import. Import assignments do not contribute to daily report requirements.

**Attendance update — 2026-11-30.** The owner selected attendance history from the frozen `dashboard_demo_data1.html`, superseding the previous v3.6 dataset. The new archive has 15 selectors and 322 attendance facts, including 314 numerically eligible records. A forward migration stores them separately in `attendance_history_meetings` and `attendance_history_facts`; public attendance history reads only these tables. The previous selector tables are preserved for other sections. The initial JSON is a deployment seed, not a runtime source. The new dataset changes some old facts: `fact:2026-09-01:020:001` is numerically eligible in this version but carries an arithmetic-conflict flag. Its source values are retained and the interface warns of the discrepancy. Uncertain values remain excluded from numerical comparison. Published daily form values remain the ongoing input path, distinct from historical selector records, and are never added to them.

The personnel page opens on the current calendar year and selects the latest meeting in that period. Explicit period and department selections take precedence. The day preset follows the enterprise calendar even before reporting launch. When the selected period has only historical data, the page opens the meeting timeline and department-by-date matrix directly. On the overview, published attendance takes precedence for the whole period. When only selector data is available, the card counts one unambiguous eligible plan/actual pair per department or role and meeting date. An explicitly chosen overview period carries through to the personnel page. The default empty overview card opens the year view. Empty periods offer a shortcut to the stored meeting date range for the selected department. Filtering uses the selector meeting date and the evidence dialog preserves the reported period. The matrix, meeting cards and evidence table share the prototype’s compact attendance ring. A Chrome comparison at 1440 × 900 verified the 20 rows across 15 dates, all meeting cards and primary record values, and the dimensions of the timeline and matrix. Date selection, department filtering, sorting, drill-down, source fragments, dark theme and horizontal containment at 390 px were exercised.

**Overview period filter — 2026-11-30.** The overview now uses the prototype's day, seven-day, month, quarter, year and custom-date controls. Day means the latest reporting day from the enterprise calendar; other presets use Moscow calendar dates. Custom ranges may cross years, are limited to one calendar year and cannot end in the future. Attendance, SSZ, quality and emergency cards query the selected interval, preserving publication and department grants. SSZ fallback history remains separately labelled and cannot include dates after the selected end. Quality bars aggregate the chosen interval and open the corresponding subperiod; card navigation preserves the overview period. As in the prototype, Safety's injury-free counter remains current while its timeline follows the selection. The removed attendance report-status block stays absent. Tests cover presets, ranges, publication, grants and missing values; browser checks cover applying dates, navigation and responsive light/dark layouts.

**Emergency assignments — implemented 2026-11-30.** The owner approved importing the nine issuance documents dated 20–26 October 2026 and allowing assigned moderators to register new tasks as well as report execution. `Emergency.vue` follows the active `renderAz37` renderer: issue-date range, recipient/state/text filters, count and period, clickable issuance bars, recipient distribution, sortable register, source details, and a wide task card with positions, full transcription and daily messages. The overview tile and production navigation are protected by the independent `emergency` department grant. Basic users cannot write through either public or administrative endpoints.

`emergency_tasks` stores issued-document identity, issue date, original recipient wording, optional confirmed department, owner, short/full instructions, reason, original deadline/urgency, supplied department, object, source, initial state, uncertainty marker and structured positions. Registration is a separate issuance operation in **Отчётность → Аварийные задания**, immediately adding the document to the register; it is not an execution report. Administrators can register any department; moderators require an active `emergency_updates` assignment and are restricted to their own department. The database enforces uniqueness of number plus issue date. Only administrators can map archived recipients to departments; no relationship is guessed from labels such as `10` or `18(145)`. Mapping cannot change after any execution message has been saved. Issued documents are not deleted or rewritten through this interface.

The assigned **Аварийные задания — ежедневные сообщения** form writes typed `entry_emergency_updates` rows: existing task, optional one-based position, message/state, work done, cumulative fact, actual and expected dates, remaining work, changed deadline with its basis, and message basis. The report supplies the date and department. A task must belong to that department and have been issued by the reporting date; one task/position message per report is allowed. Completion requires an actual date; a new deadline requires its basis. Explicit no-data confirmation remains available. These rows use the existing draft, immutable form-version, whole-report publication and cutoff mechanisms; corrections are invisible until publication. The query uses only versions selected by each daily report's current publication. Cumulative facts are not summed across reports. As in the prototype, the latest explicit execution state is shown; administrative message types do not reset it, and only a whole-task deadline change changes the register deadline. Position-specific details remain identified in the message history.

The historical JSON is a deployment seed only; public requests read the database. Preliminary numbers, unknown quantities, source references and full transcriptions are retained without source-mode badges. The previous `emergency_daily` summary form and its stored data remain separate and are labelled as the former summary form; their quantities are not converted into individual tasks. Assign the new form through department form assignments, and grant public viewing separately. No Excel dependency is added for this dataset. Feature coverage verifies archive reconciliation, filtering, grants, creation, duplicate rejection, department isolation, mapping, message validation, publication/corrections and polling. Isolated Chrome checks cover actual registration and report submission, date drilldown and document details. The shared modal-row change handler is guarded because MoonShine moves its editor outside the HTML form.

**Safety completion — 2026-11-30.** The section now follows the frozen prototype's heading, period controls, compact statistics, timeline, journal, wide incident card and document card, without source-mode badges or the “Класс” column. Journal rows and timeline markers open with a mouse or keyboard; incidents on the same date have a chooser, and measures can be sorted by deadline. Data comes only from `entry_safety_events`: the retained historical incident plus immutable versions selected by published daily reports. The existing `safety_events` form supplies the incident number/date, circumstances, severity, equipment, causes, measures, document number/date/form and source; department comes from the report. The journal shows incidents through the end date, while the timeline and period counter use the selected interval. Days without injuries are calculated from the latest occurrence date. Unpublished corrections remain invisible; missing reports are not silently converted into zero incidents. Internal historical source identifiers remain in the database and are omitted from public props. A targeted migration removes the old prototype filename from the historical document's display label, preserving its record and provenance. Automated coverage verifies fields, dates, permissions, duplicate handling, publication/correction and refresh tokens; isolated browser checks exercise form submission, same-day events, document details, sorting, historical periods, keyboard access, escaped text and light/dark layouts.

**Quality reconciliation — 2026-11-30.** `Quality.vue` now follows the frozen production/quality screen: production tabs filtered by grants, period and department selection, cause exclusion, compact record/quantity totals, the heat matrix with weekly/daily mini-series, record dynamics, three sortable rankings, the sortable register and source/act dialogs. Cause exclusion ignores case, comma spacing and repeated whitespace and applies to every displayed count and drilldown. Ranking order is shared by the three panels; matrix columns and register date, product and quantity can be sorted independently. Empty selections and unknown quantities remain absent values, and zero quantities remain zero. The trend retains zero-count intervals inside the selected range and stops after the latest recorded act month/day; it does not invent future records. Source-mode badges are removed. Public records retain workbook, sheet and row references while internal import keys are omitted.

The frozen prototype adds nine November records to the unchanged 23 previously transferred records. A forward migration imports only these nine rows into `quality_act_records`, retaining their separate workbook label `Сводка по актам на брак за 2026г(1).xls`. The complete archive contains 32 rows dated 13 February–11 November 2026, with quantity sum 91. Seed JSON is used only at deployment; page requests and filters use database rows. The assigned `quality_act_link` form continues to associate an existing eligible act row with a daily report or explicitly confirm no events. It does not create a duplicate quality event. Only current published report versions supply act mentions; draft corrections stay invisible. New register rows are to arrive through the selected Excel import, whose mapping and end-to-end acceptance remain pending the actual workbook promised by the owner. The section's interface and archive are implemented; this does not mark its ongoing import path complete.

Quality feature checks cover the extended archive, exact source references, combined filters, normalization, null/zero behavior, permissions, validation and report publication/correction. Isolated Chrome checks compare the layout with the prototype and exercise ranking and matrix sorting, cell drilldown, act/source dialogs, cause exclusion/reset, single-day and empty selections, light/dark themes and 1920/1366/760/390-pixel layouts.

1. **Administration foundation — implemented and verified on 2026-11-30.** Three fixed roles, required user role/department selection, server-side admin access checks, moderator isolation, standalone department access and form-assignment pages, and safe default roles are implemented. The role migration has been applied to the development database; existing users, departments, dictionaries, assignments and reports are preserved. Automated tests cover the role/department matrix, direct URLs and writes, independent grants/assignments, and role downgrade. Browser checks cover saving both settings forms, user role/department selection, moderator and basic-role navigation, login and logout. The old “Основные показатели” menu and its three links have been removed.
2. **Inventory data and finish input administration for the implemented sections.** For every displayed block in Attendance, Safety, SSZ, Emergency Assignments, Quality and the overview, map the required fields and units to database tables, the responsible department, a manual form or selected Excel import, required dictionaries, validation, and the query/publication rule. Identify and replace remaining business-data snapshots, embedded constants and demo fallbacks. Create missing forms and database structures; a populated prototype block is not complete without its real input path. Preserve approved historical database records and their eligibility rules.
3. **Reconcile the public shell and implemented sections with the frozen prototype.** The new header is implemented, with future menu items disabled. Remove REAL, REAL-ASR and DEMO labels, switches and mode-dependent branches. Integrate historical database records into ordinary period/history navigation without double counting. Check the layout and interactions against dashboard_demo_data1.html with those source-mode controls explicitly excluded. Preserve reporting publication and access rules.
4. **Equipment archive and Map.** Equipment uses the 143 frozen prototype records for 13 workshops from January through the November 11, 2026 snapshot. The overview includes all months. The detail page initially excludes partial November, and shows its plan and unplanned repairs when included. Missing actual repairs stay null. The park is counted once per workshop. The equipment section grant controls the overview card and the detail page. The owner deferred new entries and the choice of input workflow. Map reads the operating fleet from the engine register seeded with 839 prototype records. It uses bundled Natural Earth geometry and separate division grants for viewing and manual register maintenance. The delivery layer awaits a data source.
5. **Complete the selected Excel imports as their workbooks become available.** The quality workbook is still an external input. Keep a per-dataset import list; verify actual sheets, headers, types and duplicate rules before implementing each mapping. Imports write committed database records and participate in the agreed update/publication behavior. The existing quality register and daily report act links remain usable while its import is pending.
6. **Run release acceptance.** In addition to full isolated tests, browser verification, offline assets, Linux/Nginx deployment rehearsal, deadlines and a 50-user performance check, verify the database-only contract for every displayed block. With a clean database there must be no demo numbers; form completion and successful Excel import must produce the corresponding database-backed results. A release must run without loading prototype data files and expose no REAL, REAL-ASR or DEMO mode. Updated role and administration behavior is part of acceptance.

The original implementation details below remain applicable except where this update explicitly supersedes them. The data-source audit, mode removal and remaining input paths are planned work, not already implemented by this documentation change. A user-managed generic form/schema builder remains outside scope; developers create or adapt the required typed forms, tables and table-specific Excel mappings for each dataset.

### Database verification prerequisite

The application resolves its default connection to MySQL and database `dashboard`. An initial connection refusal at `MySQL-8.0:3306` is resolved: Boost `SHOW TABLES` and detailed schema inspection now succeed. The earlier empty schema responses were not evidence of an empty database. Only read-only metadata queries were used.

Verified constraints: `data_entry_reports` uniquely identifies `(assignment_id, report_date)` and stores the current form state; `data_entry_revisions` uniquely identifies `(report_id, version)` and stores JSON audit snapshots. `entry_attendance` has a unique `report_id` referencing `data_entry_reports` with cascading deletion, plus nullable unsigned integers `plan`, `actual`, and `unexcused`. It lacks the independently entered `absent` field required by the agreed prototype contract. Existing typed form tables use `report_id`, so the integration choice below affects their foreign keys, model relationships, and existing resource routes.

### Decision H: integrate form versions with existing storage

**Approved: option B.** Create a dedicated table and model for immutable form versions. Typed values belong to a form version, and each published daily report version references the form versions it includes. Move the existing save and read paths together.

**Approved transition policy: start with an empty report history.** Exclude existing test reports, their typed values and revision snapshots from the new history. Preserve divisions, reference records and their relationships. Verify the new workflow with freshly entered reports. The separately agreed meeting archive still comes from the HTML prototype.

| Alternative | Mechanism | Trade-offs and failure conditions |
| --- | --- | --- |
| A. Adapt the existing form-report entity | Make each `data_entry_reports` row represent a form version; add explicit revision identity/immutability and replace its one-per-date uniqueness. Keep typed rows attached through existing `report_id`. Add separate daily-report/version references above it. | Fewer foreign-key and resource changes, but the existing name and old assumptions become misleading. Any remaining save/query path that assumes one mutable row per date can bypass versioning or select the wrong record. |
| B. Introduce an explicit form-version entity | Create a separately named form-version table/model and retarget typed form values to it. Adapt input services/resources to that explicit entity and introduce daily-report/version references. Retire or deliberately preserve the old form-report/audit path through the migration plan. | Clear distinction between daily reports, form versions, and audit changes; more migration, relationship, resource, and test changes. An incomplete transition can leave two competing save paths. Test report data may be recreated as agreed, while departments and reference records must survive. |

Both choices need `absent`, publication-safe relationships, stale-save protection, and an explicit separation between a draft's edit counter and an immutable form-version identity. Do not simply remove the existing unique index and call the current mutable save path versioned.

### Verified existing files requiring implementation work

Paths are repository-relative. The inventory below and the staged work packages together describe the proposed changes. New filenames are proposed names. Generate migration timestamps at implementation time.

| File | Intended change and reason |
| --- | --- |
| `routes/web.php` | Replace the unconditional root redirect to admin with the authorized overview flow; add dashboard routes and whole-report actions while closing legacy save bypasses. |
| `bootstrap/app.php` | Register the selected Inertia integration and dashboard authentication handling after package APIs are verified. |
| `app/Providers/MoonShineServiceProvider.php` | Register calendar and viewing-grant administration, and preserve existing local/LDAP login wiring. |
| `app/Http/Controllers/DataEntryController.php` | Route form saves and report completion through the new version/publication boundary rather than independently publishing an assignment. |
| `app/Services/DataEntry/DataEntryService.php` | Adapt context/save behavior to daily reports and form versions, with deadline and stale-write protection. |
| `app/Services/DataEntry/DataEntryValidator.php` | Apply all four attendance fields, integer checks, balance rules, and draft-versus-completion validation. |
| `app/Services/DataEntry/DataEntryFormRenderer.php` | Show form draft state and daily confirmations without treating a form save as whole-report completion. |
| `app/MoonShine/Pages/DataEntryPage.php` | Present the department/date report, deadline, readiness, whole-report completion, and closed states. |
| `app/MoonShine/Resources/DataEntry/DataEntryReportResource.php` | Ensure existing report access paths cannot mutate published history or bypass the reporting window. |
| `app/Models/DataEntry/AttendanceEntry.php` | Adapt the typed attendance fields and version association to the agreed prototype-derived contract. |
| `config/data_entry.php` | Adapt attendance definition and completeness/confirmation metadata to the new workflow. |
| `routes/console.php` | Register closure scheduling with the chosen reliable execution contract; exact command and locking details are not yet finalized. |
| `composer.json`, `composer.lock` | Record verified server-side Inertia dependencies only after dependency approval. |
| `package.json`, `package-lock.json`, `vite.config.js` | Add compatible Vue/Inertia build integration and explicit local dashboard assets while preserving necessary MoonShine assets. |

The existing build configuration includes a Bunny font integration. Connected build-time fetching is permitted; verify that final served assets do not require external font requests. Do not assume a build-time provider URL implies a production network dependency without inspecting output.

Existing data-entry, authentication, division, form-resource, and modal-row tests require compatibility assessment. Their input/security guarantees remain relevant; old analytics expectations are not the new dashboard's metric specification. Do not delete old tests merely to avoid their failures. Add behavioral coverage for each newly designed public request and publication transition using existing PHPUnit tooling, and run tests only against an explicitly isolated test database.

### 1. Establish and rehearse the storage transition

The application is in development and has no operational users. Implement the storage and caller changes in stages and verify them together before first use. Port DataEntryService, DataEntryFormRenderer, DataEntryPage, the assignment and typed-entry relations, the shared report resource, its index/form pages, and every specialized resource under app/MoonShine/Resources/DataEntry. Trace callers of AttendanceStatisticsService, DashboardStatisticsService, EquipmentStatisticsService, InjuryFreeDaysService and QualityStatisticsService. Remove retired analytics routes and links together; keep form inputs and shared reference lookups accessible.

Rehearse each supported form using its normal URL with a department account: open, save a draft, reopen and compare values, then complete the daily report. Check that direct requests to old endpoints either reach the new authorized workflow or cannot mutate data. Compare division/reference IDs and relationships before and after. Run this matrix on the isolated copy.

The first deployment starts with empty report history. During development, adapt typed foreign keys, readers, writers and routes, then verify them as a set. Check login, form access, reference relationships and scheduled closure before admitting the first operational users. No maintenance window or morning cutoff applies to this development migration.

Use an isolated MySQL 8 copy to rehearse the switch. Capture division and reference IDs, values and relationship pairs before migration, including product types and their product divisions. Compare those sets after migration. Inventory every FK referencing the old report table, including typed tables for forms outside the Attendance pilot. Keep existing form assignments identifiable by division and form key. Take a restorable backup before the coordinated application/schema cutover. MySQL DDL can commit independently, so recovery from a failed migration means restoring the matched database and application release.

| Proposed file or group | Change and purpose |
| --- | --- |
| `database/migrations/<timestamp>_create_enterprise_calendar_and_dashboard_grants.php` | Unique calendar date with explicit working-day flag. Store unique division/section grants with validated stable section keys. |
| `database/migrations/<timestamp>_create_daily_report_storage.php` | Unique daily report per division/date, stored cutoff and lifecycle state. Persist required assignments and confirmations per report. Store daily publication versions with unique report/sequence, form versions scoped to report/assignment, and immutable publication-to-form links unique per publication/assignment. Keep a pointer to the current publication. Index reporting date, division and publication references used by aggregate queries. |
| `database/migrations/<timestamp>_switch_typed_entries_to_form_versions.php` | Start new history empty under maintenance. Redirect typed FKs to form versions and preserve one-row versus multi-row cardinality. Add nullable unsigned absent to attendance. Preserve unrelated data. Retire obsolete test revisions/reports after checking all callers. |
| `app/Models/{EnterpriseCalendarDay,DashboardSectionGrant,DailyReport,DailyReportVersion,FormVersion}.php` | Map calendar, access, daily state, publications and typed form ownership. Enforce same report/assignment when linking a form version. |
| `app/Models/DataEntry/ReportEntry.php`, existing typed models under `app/Models/DataEntry/` | Change the common parent relationship and each subclass’s old FK in fillable fields or explicit relationships. Preserve existing business fields except agreed prototype changes. |
| `app/Models/{DataEntryAssignment,DataEntryReport,DataEntryRevision}.php`, `app/MoonShine/Resources/DataEntry/Pages/{DataEntryReportIndexPage,DataEntryReportFormPage}.php` | Move assignment queries and resource navigation to the new model. Remove obsolete mutable report/revision models only after replacing their active consumers. |

### 2. Implement one complete reporting day

Use `app/Services/DataEntry/ReportingCalendar.php` for Today, reporting windows and next working day. Use `DailyReportPublication.php` in the same directory for draft readiness, version reuse, confirmation, publication and closure. Snapshot the applicable obligations for the reporting day and retain their historical meaning when assignments or reference labels change. Store confirmation against the specific reporting date. Opening the same report twice must resolve to the same daily record.

Serialize saves, completion and closure per department/date. Capture trusted server receipt time at ingress and register eligible in-flight mutations before closure can finalize. Carry their receipt time and order through processing. A database lock acquired only after validation cannot establish whether an earlier request is still waiting. During implementation, prove admission and closure ordering on the target Nginx/PHP setup with a deliberately delayed pre-cutoff request. Persist mutation identity and outcome so retrying an acknowledged completion cannot publish twice; recover abandoned admissions without publishing uncommitted data. Check authorization, assignment, edit counter and field validity before committing. For attendance, require a positive integer plan and three non-negative integer counts on completion, including independently supplied absence; validate actual + absent = plan and unexcused ≤ absent. Show validation failures on the relevant form.

Add `app/Console/Commands/CloseDailyReports.php`. Schedule a minute-by-minute catch-up for all due department/date obligations, including reports never opened. Recheck the report under lock before committing. Retain an existing published version during unfinished corrections; otherwise publish eligible complete forms as incomplete, or mark overdue when nothing was saved. Repeated closure must leave publication identity and totals stable.

In MoonShine add `app/MoonShine/Pages/{EnterpriseCalendarPage,DashboardAccessPage}.php` and register them in the provider and `app/MoonShine/Layouts/MoonShineLayout.php`. Limit annual calendar and grant administration to administrators. Keep assigned forms accessible from the existing data-entry page. Remove old analytics navigation when its dashboard replacement is ready. Verify direct resource URLs cannot bypass publication or edit a foreign department.

### 3. Deliver the Attendance vertical slice

| Proposed files | Responsibility |
| --- | --- |
| `app/Http/Middleware/HandleInertiaRequests.php`, `resources/views/dashboard.blade.php`, `resources/js/dashboard.js` | Protected Inertia entry point and Vue bootstrap. Verify installed versions before coding. Build with approved compatible versions of inertiajs/inertia-laravel, @inertiajs/vue3, vue and @vitejs/plugin-vue. |
| `app/Http/Controllers/DashboardController.php`, `app/Services/Dashboard/{DashboardAccess,AttendanceQuery}.php` | Serve overview, authorized section, change check and filtered data. Use the MoonShine identity on every route. Apply grants before totals or serialization. Return dates, units, eligible values, coverage and change identity. Empty data and numeric zero have distinct representations. |
| `resources/js/Pages/Dashboard/{Overview,Attendance}.vue`, `resources/js/Components/Dashboard/{DashboardLayout,PeriodFilter,DivisionFilter}.vue`, `resources/css/dashboard.css` | Port navigation, overview, layout and filter controls from the HTML. Store section and group filters separately. Check dates on the server and in the picker. Render only permitted tiles and provide a link to assigned data entry. |
| `resources/js/Components/Dashboard/Attendance/{AttendanceSummary,AttendanceDetails,AttendanceArchive}.vue`, `resources/js/Composables/useDashboardRefresh.js` | Port active renderPersonnel and archive interactions. Scope refresh to visible authorized data, preserve selection, discard stale responses, and handle revoked access. |
| `database/migrations/<timestamp>_create_selector_archive_tables.php`, `app/Console/Commands/ImportSelectorArchive.php`, `app/Services/Dashboard/SelectorArchiveQuery.php` | Extract the embedded archive from the approved HTML offline, using stable selector/report/fact IDs. Store source text, dates, periods, ambiguity flags and alternatives. Reconcile counts and IDs on repeat import. Restrict every evidence/detail request. Include numbers in comparisons only when numeric_use is true and asr_uncertain is not true. |

Verify login → overview → Attendance → assigned form → draft → completion → refreshed totals. Compare the pilot side by side with the active HTML rendering, including filter changes, archive matrix cell, evidence and return navigation. Use published form versions for operational data; keep archive candidates separate. Exercise the agreed maintenance workflow with a subsequent HTML revision and review the component diff.

### 4. Extend the accepted pilot

Use the following section-specific file pairs under `resources/js/Pages/Dashboard/` and `app/Services/Dashboard/`: `Safety.vue / SafetyQuery.php`, `Ssz.vue / SszQuery.php`, `Quality.vue / QualityQuery.php`, `Emergency.vue / EmergencyQuery.php`, `Equipment.vue / EquipmentQuery.php`, and `Map.vue / MapQuery.php`. For each section trace the active renderer, list the displayed fields and units, identify its authoritative sources, then adapt its form definition and typed schema. Verify filters, drilldowns, grants, empty and partial data against the prototype before exposing its overview tile. Bundle map assets locally and test them offline. Do not populate a section from prototype demo records. Detailed field migrations for these sections depend on the per-section mapping.

Implement the first Excel importer once a real workbook and target table are available. Planned entry points are `app/MoonShine/Pages/ExcelImportPage.php` and `app/Services/DataEntry/ExcelImportService.php`. Define the allowed headers, types and unique business key for that table. Validate the entire workbook and row numbers before committing; enforce uniqueness in the database to handle concurrent uploads. Reject duplicates atomically, allow historical dates, and signal section changes only after commit. Verify any reader dependency before requesting its installation.

The first importer is the initial mapping, not the whole import scope. The block-to-database inventory determines which additional datasets need Excel and which need manual forms. For each implemented mapping, prove that the public block queries the saved database records, an invalid workbook leaves previous data unchanged, and the input path respects the dataset's publication and access rules.

### 5. Verify and release

Add `tests/Feature/{DashboardAccessTest,DailyReportPublicationTest,ReportingCutoffTest,AttendanceDashboardTest,SelectorArchiveTest}.php` for direct access and grants, draft/publication isolation, boundary races and retries, aggregate coverage and filter ranges, and archive reconciliation. Include Friday/Monday, year crossing, leap year, partial data, rejected zero plan, valid zero actual, exact 100%, 9999 of 10000 displayed below 100%, and changed grants. Adapt existing `tests/Feature/{DataEntryTest,ApprovedDataEntryTest,LegacyDataEntryCleanupTest}.php` to the new write path. Run existing hybrid-login and resource tests. Add `tests/Feature/ExcelImportTest.php` with the first table mapping. Run focused PHPUnit tests per stage, then the full suite against an isolated database. Run Pint on changed PHP and build the production frontend.

For acceptance, record the precise stable browser versions, server/build versions, dataset size and measured filter latency. Use one enterprise year and up to 50 open dashboards; measure from filter application to chart paint, including the 60-second polling workload. Require at least 95% within two seconds. Verify access revocation, empty periods and retained filters in each required browser.

Prepare a Linux-compatible release on a connected build system, including production Composer dependencies, compiled assets and manifest. Verify PHP 8.5/extensions and MySQL 8 on the target, Nginx document root at public, application permissions, local login/enterprise LDAP reachability where applicable, and OS scheduling of Laravel every minute. Rehearse migrations, archive loading, backup restore and reference checks on a copy. On the disconnected server, smoke-test login, local fonts/charts/map, publication and closure with external network access absent. Open to users only after the matched release and database pass those checks.

## Drafting Boundary

All sections, including the Detailed Implementation Plan, are approved. Exact dependency versions, per-section field mappings after the pilot, and the first Excel workbook remain implementation inputs.

Reconciliation with the concepts brief: the brief called for explicit handling of missing annual calendar coverage. The owner's later decision assumes the administrator always fills the calendar ahead of time, including the next working date across a year boundary. This supersedes the earlier requirement. Five seconds was a proposed refresh target in the brief; the approved design checks every 60 seconds. Material design additions include immutable form versions linked to daily publications, reuse of the MoonShine login, section-owned Vue components, a one-time selector archive transfer, atomic Excel rejection on duplicates, and a bundled offline Linux release.

*Drafted with EGM*
