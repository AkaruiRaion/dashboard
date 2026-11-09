# Feature design critique

| ID | Severity | Lines | Finding and action |
| --- | --- | --- | --- |
| D1 | Major | 219–222 | An overdue or entirely ineligible report can change coverage with identical totals. Include report status and coverage in the refresh identity. Test an open dashboard at cutoff without eligible values. |
| D2 | Major | 202, 216, 246, 298 | Build the denominator from historical active attendance assignments and working dates. A department assigned only other forms owes no attendance for that date. |
| D3 | Nit | 196 | Prototype lines 12591 and 13267 resolve percentage display: dash for zero denominator, exact 100% for equality, extra precision for a near miss. Add examples and test the active renderer. |
| S1 | Nit | 32, 139–153, 323 | Distinguish the settled shared login from outstanding return/logout checks. |
| S2 | Nit | 192–211, 324 | Narrow the open Attendance question to remaining cases. |
| T1 | Major | 32, 52, 71, 139–166 | Remove obsolete future-tense decision language for login, component ownership, storage and refresh. |
| T2 | Nit | 81, 304 | Shorten superseded inspection history and generic performance caveats. |
| T3 | Nit | 324, 328 | Limit open archive and Attendance questions to missing field mappings and extraction details. |
