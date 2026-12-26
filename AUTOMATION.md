# Workflow automation

Belbur Aqua serves 600+ customers with two administrators and one meter agent. The aim is that routine
accounts move through reading, billing, payment, collections and reconnection on rules the owner has
agreed, and the administrators only handle exceptions. Owner's decisions: 15 Nov 2026.

## The contract every automation follows

`App\Support\Automation` lists each automation, records every run (`automation_runs`, kept 90 days) and
reports one that failed or stopped running (System health, the Today list, and the staff alert texts).
Each automation must have:

1. **A clear trigger and eligibility rule**: a schedule or an event (a payment), and a rule written in
   one service.
2. **A final check against current records** inside the domain service, just before it acts. For example,
   a reminder is not sent to someone who paid since it was queued, and an approval is not given once the
   money was reversed.
3. **Duplicate protection**: an idempotency key, a unique message subject or a job source, so a rerun or
   two runs at once never act twice.
4. **A visible history**: each action in the activity log as "Automatic (system)" (`Staff::automatic()`),
   and each run in the run log on Settings → Automation.
5. **An exception queue** for anything it cannot finish: the Today list, Needs attention on M-Pesa
   payments, or the customer flags.

Decisions that need judgement stay with staff: a disconnection in the field, a disputed adjustment, an
uncertain payment match, and reopening a closed month. Automation prepares, checks and follows through
around them.

## What runs by itself

| Automation | Trigger | What it does | Left for staff |
|---|---|---|---|
| Reconnections (`reconnections:advance`) | After each payment by a disconnected customer, plus a sweep every 10 min | Disconnected for unpaid bills, then paid all overdue water: requests the reconnection and charges the fee. Fee paid: approves it and raises an urgent job | Recording that the water is back on, from the job. Cancelled requests stand. Disconnections for other reasons are left alone |
| Field results on jobs | Staff press "Record reconnection" or "Record disconnection" on the job | Calls the same services as the specialist pages, then closes the job | – |
| Bill texts | Bill issued | Normal bills text straight away. Held: estimated readings; use at least 1.5 times the usual (and 3 m³ more), under half of it (and 3 m³ less), or none; a meter agent's reading with no photo; a meter's first bill; corrected bills | Approving the held ones on Bill texts |
| Payment-aware collections (`sms:collections`) | Daily 09:00 | Reminders and disconnection warnings, each checked again just before sending (paid, plan, promise, hold) | – |
| Failed texts (`sms:retry-failed`) | Daily 08:45 | Tries again texts that failed for a reason worth retrying (no credit, a gateway fault), by the same rules as the button | Numbers refused for good (No working phone) |
| Stuck texts (`sms:recover`) | Every 15 min | Queues again a text whose sending job was lost; the send claim keeps it to one send | – |
| Field list (`collections:field-list`) | Daily 09:30 | Customers still due 3 days after a warning that was actually sent go on the disconnection list. One the text could not reach goes on it too, and with warning texts switched off (Disconnections page) customers go on it without one; the job says so | The disconnection itself |
| Plans and promises (`collections:review-plans`) | Daily 08:30 | Closes plans and promises once paid and marks missed ones broken. Also reminds instalments, closes field jobs for payers and withdraws approvals that no longer qualify | Calling customers whose plan or promise broke (Today list) |
| M-Pesa matching | Statement upload or Daraja callback | Matches by account number, full phone, or a payer seen before (same phone and name, only ever paying for one customer). Callback payments are recorded automatically | Unmatched or ambiguous payments, with suggestions led by the payer's history |
| Likely matches (`mpesa:find-likely-matches`, optional: fuzzy-match) | Hourly 07:00–19:00, and 01:40 | Ranks the customers each unmatched M-Pesa payment most likely belongs to (at most three, with a confidence word and the reasons), or says how many fit when more than three do; lists customer records that are probably one person for Data health. Assigns and merges nothing | Choosing "Assign to …" (confirmed like any other) or searching; deciding about the pairs |
| Month-end (`billing:month-end`) | Daily 06:00 | Estimates unread meters 3 days after the reading day and raises a "Read this meter" job for any it cannot estimate. Closes the month 7 days after the reading day, once every meter is billed and every bill text is sent | Anything blocking the close |
| Recurring maintenance (`jobs:recurring`) | Daily 06:30 | Raises each repeating job on its due date. After downtime, raises one job rather than a backlog | Doing the work |
| Repeated faults | Today list | Connections with 3 or more fault jobs in 90 days | Finding the cause |
| No working phone | Today list, Customers → No working phone number | Customers whose latest text to their current number failed for good | Correcting the number |
| Morning summary (`admin:digest`) | Daily 07:30, when staff phones are set | Texts the Today list, with a link | – |
| Data health (`data-health:scan`) | Daily 02:00 | Integrity checks | Reports → Data health |

Every switch is on Settings → Automation. In tests the switches are off (`phpunit.xml`), except in
`tests/Feature/WorkflowAutomationTest.php`, which turns each one on.

## Next steps, in order of admin time saved

1. **A live KCB payment feed.** Payments come from uploaded KCB statements, because the paybill is
   KCB's. A KCB notification or API feed would deliver each payment as it happens. With payer history
   and auto-recording, routine payments would then need no admin step at all. Needs KCB onboarding and
   the owner's agreement on cost.
2. **Field staff record results on a phone.** Reconnection and disconnection jobs can now be recorded
   from the job. A narrow field role (record a field result, nothing financial) would let the crew do it
   on site instead of reporting to the office. This needs the owner's decision; today only admins and
   the meter agent exist.
3. **Unusual reading triggers a re-read.** A flagged reading could go back onto the agent's walk list
   automatically, so the admin no longer arranges re-reads.
4. **Customer self-service by SMS.** "READ 01234" for meters the agent cannot reach, which means fewer
   estimates; such readings are always reviewed. "LEAK" or "NOWATER" would raise a job tied to the zone,
   grouped into one incident when many arrive. Inbound SMS (`InboundSmsController`, BAL and STOP)
   already exists.
5. **A dormant accounts queue.** Connections disconnected for 6 months or more, with debt, would be
   offered for closure or write-off review rather than sitting unnoticed.

### Checking estimate accuracy

Run `php artisan billing:backtest-estimates YYYY-MM` for a billing round. This manual report holds each
known actual billing reading out and calls the normal estimate preview with the premises' history on the
reading day. Its zone adjustment uses peers billed for that month by the end of its reading round.
It uses the current estimation settings. The unit is m³ and a positive error means the estimate was high. The report includes skipped cases, median signed and absolute errors, median signed
error and sample count by zone, and the ten largest misses. Later edits that make an affected history
uncertain can exclude a sample. The temporary PostgreSQL views and transaction are rolled back on exit.
