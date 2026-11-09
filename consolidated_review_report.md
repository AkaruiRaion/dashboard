# Manufacturing dashboard design review

## Pilot decision

Proceed with a bounded Attendance implementation and a cutoff feasibility test. Resolve the following issues before switching the live input workflow. The reviews found no reason to reopen Vue/Inertia, the shared login, or the choice of Attendance as the first section. These are document and source inspections. Runtime behavior, load and recovery have not been tested.

| ID | Priority | Action and acceptance evidence |
| --- | --- | --- |
| A1 | Major | Set the first applicable reporting date and retain effective department, date and form obligations. Test a full annual calendar at launch, a department with no Attendance assignment, a new assignment during an open draft, and delayed Monday closure after an administrator changes assignments. Readiness, overdue status and the coverage denominator must agree. |
| A2 | Blocker for enabling automatic closure | Prove the agreed server-receipt cutoff at the actual receiving boundary. Saturate PHP workers before 09:00, submit a valid request before the deadline, start closure, then release the workers. Also test requests at 09:00, worker death and retry. A database lock taken after dispatch cannot tell closure about work still queued at the web server. If the deployment cannot preserve this rule, take the precise alternative back to the owner. |
| A3 | Major | The system has no live submissions. Verify recovery of the preserved reference data during development. Forward recovery of accepted production reports belongs to future operational changes. |
| A4 | Major | Include status, coverage and authorization changes in the refresh check. With no new numeric rows, an open dashboard must still show overdue/incomplete status and a revoked grant must cease to expose data. |
| A5 | Nit | Clarify missing Attendance in the UI. All four values are required for eligibility. An unfinished form may be saved and excluded; an explicit zero is a valid value. |
| A6 | Nit | Owner resolved the operational rule: reject a supplied plan of zero; show 100% only for equal actual and planned totals with eligible data. Test exact equality, a near miss and an empty selection. Verify in implementation. |
| A7 | Major before first import | Use the first workbook to identify the unique key, metric source and effect of historical imports. Test duplicate rollback, immediate visibility and preservation of confirmed manual history. This has no dependency on the Attendance pilot until it uses imported data. |
| A8 | Nit | Distinguish settled decisions from work awaiting verification. Define SSZ and how department, division and workshop map to the reporting unit. Shorten historical alternatives where they obscure the selected design. |
| A9 | Required before first use | Stages 1 and 2 can be implemented incrementally during development. Several statistics services and direct MoonShine resource URLs still depend on data_entry_reports and report_id. Enumerate each consumer, port or explicitly retire it, and smoke-test every supported form and direct URL before removing the old storage. |
| A10 | Major | Specify the pilot schema and transaction boundaries. Include immutable ownership, edit counters, unique keys, report and assignment alignment, confirmation and rollback of partial writes. Prove these constraints on an isolated MySQL 8 instance with independent connections. |
| A11 | Major | Specify authorized route, filter, response and error contracts and the direct-login fallback. Test protected dashboard/admin links, direct login and logout using both local and LDAP sign-in. |
| A12 | Major | Pin archive field mappings and sample evidence links. Gate each subsequent section on a renderer-to-source map; keep its migration outside the pilot cutover until mapped. |
| A13 | Major | Describe the incomplete daily report explicitly, including zero eligible forms. Align the scheduled command description with the later plan and check status after restart. |
| A14 | Nit | Run the performance acceptance check with 50 dashboards open; use observed filter interactions for the 95% threshold. |

## Traceability

**A12 archive follow-up.** The owner requires parity with the HTML prototype. Source counts, an uncertain Attendance evidence ID and side-by-side interaction checks are now in the design. Verification against the transferred archive awaits implementation.

**A11 follow-up.** The owner selected the general overview after every successful sign-in for the first release, including sign-in prompted by a form link. Verify that case and direct access with a valid session for local and LDAP users. Runtime tests and route contracts remain open.

**A13 follow-up.** The owner confirmed the overview label for the zero-eligible-form case. The design specifies its denominator and separates the form count from production metrics. Runtime verification remains pending.

**A4 follow-up.** The owner confirmed status and coverage changes appear on the next 60-second check even with unchanged totals. The design includes a status-only acceptance case. Runtime verification, including access revocation, remains open.

The owner also confirmed the revocation flow: clear the open section, remove its menu item and return to the authorized overview at the next check or data request. The runtime test must cover a late response from before revocation.

**A9 follow-up.** The plan now checks schema and caller compatibility before first use and names input resources and analytics consumers to trace. Release acceptance still requires direct-route and per-form rehearsal on an isolated MySQL copy.

**A1 follow-up.** The owner confirmed that manual reporting obligations start with the first enterprise working day on or after launch. Pre-launch dates create no overdue reports and are excluded from expected coverage. Historical assignment applicability and delayed closure still need implementation and tests.

For first-time Attendance assignments after launch, the owner confirmed the first enterprise working day on or after assignment as the effective date. Test weekend assignment and a Monday assignment while Friday closure is delayed. Earlier dates must retain their original obligations and coverage.
The operating workflow assumes form assignments continue once made. Assignment removal and its effective date are outside the current scope.

**A2 follow-up.** The owner confirmed the timing policy. Intake closes at 09:00 Moscow time. From 09:01 each report may close once all its pre-cutoff requests have committed or failed. Other reports proceed independently. The production ingress and worker-failure tests remain open.

Raw IDs below retain the stage report ordering. The comprehension and intermediate reviews number their observations by position. Intermediate item 7 is its closing import paragraph.

| Stage report | Findings → consolidated actions |
| --- | --- |
| [Initial](./zoom_out_report.md) | Z1,Z2 → A1; Z3,I2 → A2; I1 → A3 |
| [Comprehension](./comprehension_report.md) | 1 → A1; 2 → A5; 3 → A7; 4 → A6; 5 → A8 |
| [Design critique](./critic_report.md) | D1 → A4; D2 → A1; D3 → A6; S1,S2,T1,T2,T3 → A8 |
| [Intermediate](./intermediate_zoom_out_report.md) | 1 → A1; 2 → A2; 3 → A3; 4 → A4; 5 → A5; 6 → A6; 7 → A7 |
| [Readiness](./implementation_readiness_report.md) | R1,K2 → A2; R2,R3,K1 → A9; R4,K4 → A10; R5 → A4,A11,A12; R6,K5 → A7,A9,A12; K3 → A11; P1,P2 → A13; P3 → A8; P4 → A14 |

Final severity reflects the affected milestone. A2 and A9 were escalated when checked against the actual deployment boundary and active code paths. The prototype narrows the percentage question; the reviewed design already settles Attendance eligibility. Neither requires a new owner choice without contrary implementation evidence.

