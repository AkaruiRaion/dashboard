# Initial review of the production dashboard

Range reviewed: the full design. Sources: the concepts brief and the HTML prototype.

| ID | Severity | Design lines | Finding and required evidence |
| --- | --- | --- | --- |
| Z1 | Major | 342, 391–395 | Define the first reporting day for each obligation. Starting catch-up with empty history and a full annual calendar could create overdue reports before launch. Test the first run and restart after downtime. |
| Z2 | Major | 48, 216–220, 391–395 | Capture assignments effective at the deadline even for unopened reports. A form assigned after Monday's deadline must not become mandatory for Friday when closure runs late. |
| Z3 | Major | 219, 393 | Define where server receipt occurs. A request waiting at Nginx for PHP may be invisible to application-side closure. Test with saturated workers before registration. |
| I1 | Major | 275, 378, 423 | A matched backup restore works before reopening. After the first live writes, plan a write fence and forward repair or verified replay to protect new reports. Rehearse both cases. |
| I2 | Major | 220, 393 | Corroborates Z3. Test worker death as well as queued requests. An application timestamp cannot by itself establish edge receipt or guarantee subsequent processing. |
