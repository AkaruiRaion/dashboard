# Intermediate architectural review

The design still supports an Attendance pilot within Laravel and MoonShine. The earlier reports identify four implementation risks and two findings that need narrower wording.

| Severity | Design lines | Assessment |
| --- | --- | --- |
| Major | 48, 202, 383, 391–395 | Define the first reporting date and effective assignment history. Both delayed closure and Attendance coverage need the obligations that actually applied on each working day, including reports nobody opened. Rehearse first launch, a same-day assignment change and a restart after cutoff. |
| Major | 219, 393 | The ordering requirement is explicit. Its feasibility still needs evidence that closure can account for accepted requests queued before PHP begins and recover if a worker dies. A delay injected after registration tests only half the path. |
| Major | 378, 423 | Restoring a matched release and backup is viable during maintenance. Define recovery after reopening and rehearse preservation of reports accepted after cutover. |
| Major | 220–222, 395 | An entirely ineligible or overdue report can alter displayed coverage with no new numeric rows. Include status and coverage in refresh checks and verify the cutoff transition with an open dashboard. |
| Nit | 46, 204–210 | Attendance already requires four valid integers and explicitly forbids a no-data bypass. Clarify the user-visible outcome for missing figures. Reopening the eligibility decision is unnecessary. |
| Nit | 196 | Percentage formatting is recoverable from the prototype. Its pct wrapper renders «Расчёт недоступен» for a zero denominator, whereas percentText36 renders a dash. Trace the active Attendance call site per indicator before declaring a single display rule. |

Historical import effects still depend on the first target table and workbook (lines 327, 415). Before that importer ships, identify which values it may change and verify an existing publication against an import for the same date. The missing workbook need not hold up the Attendance pilot.
