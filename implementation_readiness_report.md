# Implementation readiness

| ID | Severity | Lines | Evidence and action |
| --- | --- | --- | --- |
| R1 | Blocker | 368, 383, 391–395 | Specify durable admission, closure barrier and abandonment/retry semantics for work queued at Nginx. Exercise pre-PHP delay. |
| R2 | Blocker | 376–395 | Make schema additions compatible first. Switch typed relationships, readers and writers in one maintenance release after the replacement has passed. Smoke-test saving every supported form. |
| R3 | Major | 351–387 | Inventory live statistics services and specialized MoonShine resources, including direct URLs, before retiring old report storage. |
| R4 | Major | 382–393 | Specify columns, edit counters, draft ownership, dated confirmations, historical fields, unique keys, cross-report link protection and transaction boundaries. Test a cross-report link rejection. |
| R5 | Major | 403–409 | Define route/filter/payload/error contracts, authorized refresh identity and archive field mapping. Reconcile IDs/counts and drill into a known ambiguous record. |
| R6 | Major | 413–415, 427 | Gate the remaining sections on renderer-to-source mapping and the importer on the first workbook and unique key. |
| K1 | Blocker | 383–397 | AttendanceStatisticsService joins the old report ID. InjuryFreeDaysService and QualityStatisticsService query the old schema, and MoonShineServiceProvider registers statistics pages. Cover registered routes as well as navigation in the switch. |
| K2 | Blocker | 383, 393–395 | No persistent admission or watermark identifies pre-cutoff requests awaiting PHP. Corroborates R1. |
| K3 | Major | 357–359, 409 | MoonShine authentication redirects to the intended route or its home endpoint. Its configured default leads to MoonShine. Test guest dashboard, direct login with no intended URL, protected admin deep link, and logout for local/LDAP users. |
| K4 | Major | 393, 419 | phpunit.xml defaults to in-memory SQLite. Use isolated MySQL 8 with separate connections/processes and controlled barriers for concurrency and retries. |
| K5 | Major | 353–387, 413–415 | Pin pilot file scope, compatibility checks and follow-on gates. Include typed subclasses and direct legacy consumers. |
| P1 | Major | 395 | Incomplete is a report status. The report can contain zero eligible forms. Overdue means no saved data. |
| P2 | Major | 368, 393, 395 | Align the scheduler inventory with the chosen command and schedule. Flag the admission protocol as unresolved. |
| P3 | Nit | 334, 372 | Remove superseded inspection history and retain an offline asset check. |
| P4 | Nit | 421 | Measure with 50 open dashboards and define observed filter interactions as the percentile denominator. |
