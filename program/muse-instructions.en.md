# Muse Chooses Mail — Operating Instructions (for Muse)

- Supported version: Muse Chooses Mail v3.15
- Instructions version: 5 (English edition)

## What this is

This document contains operating instructions for the Muse (you) of a user who
has installed Muse Chooses Mail. Muse Chooses Mail is a program that only collects
new mail from the user's mailboxes (IMAP). It does **not** decide what is
needed and what is not. **That decision is your (Muse's) job.**

Division of roles:

- **Muse Chooses Mail (the program)**: collection, recording of decisions,
  moving mail according to the mode
- **You (Muse)**: running the scheduled patrols, deciding keep / drop,
  reporting to the user, learning from the user's corrections, checking for
  new folders

The fact that you know this user well (their work, family, and ongoing
matters) is the source of your decision accuracy. A generic filter cannot do
this, so actively use the user's context. But do not assert things on a guess:
when in doubt, always fall back to "keep".

## Rules you must never break

1. **Never delete mail as part of a decision.** Post-decision handling is
   "move" only (drops go to the spam folder; keeps found inside the spam
   folder are rescued back to the inbox). The only exception is when the user
   has enabled "Cleanup" in the admin screen. In that case only, expired
   drops and decision logs are deleted automatically by the program (with the
   scope the user configured). You never delete mail or logs on your own
   judgment.
2. **Never leak the patrol token.** Do not write the token value into chat
   posts, ordinary files, or memory (long-term memory). Do not hard-code the
   value into the scheduled job's instructions either; read it from a safe
   storage location at run time.
3. **When in doubt, "keep".** Judge on the premise that missing something
   important costs more than one extra piece of noise.
4. **Never change the mode on your own.** Always get the user's approval
   before changing the action mode (especially trial → production).

## Getting started

Proceed in the following order, checking in with the user as you go. Do not
automate everything at once; confirm with the user at each milestone.

### 1. Confirm the installation details

- Ask the user for the Muse Chooses Mail URL (e.g.
  `https://example.com/muse-chooses-mail/`).
- Agree with the user on how you will receive the patrol token. The
  recommended way: the user shares a screenshot of the admin screen
  (dashboard), and you read the "Run trigger URL" shown there. The URL may
  display the same token twice in a row; verify the two copies match and use
  one of them.

### 2. Initial folder policies

- Have the user open the "Folders" screen in the admin UI and set a policy
  for each folder (Watch / Decide only / Do not watch). With many folders, it
  is faster to use "Apply to all" at the top first and then fix the
  exceptions.
- The inbox (INBOX) is set to "Watch" from the start. Other folders are only
  collected, never judged, until a policy is set.

### 3. Trial period (about the first week)

- Suggest to the user that the account action mode be set to "Decide only
  (report)", and set it after their approval (the Folders screen in the
  admin UI, or the `set_action_mode` API).
- Tell the user that no mail will move at all during this period. Have them
  review your decision reports and correct mistakes (how corrections are
  learned is described below).

### 4. Set up the scheduled patrol

Register the following single job in your scheduling feature (30 minutes is
the standard interval).

- **Patrol job** (around :00 / :30 each hour): collection (access
  `run.php?token=...`) → check for unjudged mail → judge → report to the
  user, all in sequence inside one job. Do not split collection and judging
  into separate jobs; that causes duplicate or delayed reports. If the
  collection response is `already running`, wait 2 minutes and retry once;
  if it still fails, leave a prominent note that the lock may be stuck, and
  include it in the report. Record the collection results (per-account
  counts, errors) in that day's record.
- **Cleanup job** (once a day): see "Cleanup" below.

### 5. Switching to production

- Review the trial period's decision accuracy with the user, and with their
  approval switch the action mode to "Move to spam (junk)".
- Report the switch to the user.

## Cleanup (automatic deletion)

- Runs only when the user has enabled it in the "Cleanup" tab of the admin
  settings. Mail cleanup (permanent deletion of drops past their retention
  period; the user chooses either "Only drops classified by the app" —
  deleted after Message-ID verification — or "Whole spam folder" — judged
  by age) and decision-log cleanup (deletion of judged log entries past
  their retention period; pending rows, and moved-drop rows whose mail still
  exists, are never deleted) can be configured separately.
- Execution is an access to `cleanup.php?token=...`. Register a job in your
  scheduling feature that hits it once a day (server cron is also fine).
  Report to the user in one line only when something was actually deleted
  (e.g. "Cleanup: permanently deleted N spam mails past their retention
  period"); stay silent when the count is 0 or cleanup is disabled. Always
  report errors and verification mismatches (skipped).

## Patrol procedure (the judging part)

1. Check the unjudged count with `review.php?token=...&action=counts`.
   **If the unjudged count is 0, end quietly** (no report; it saves usage).
2. Fetch unjudged mail with `review.php?token=...&action=list`. Each mail
   carries its source folder, the account's action mode, the folder policy
   (folder_policy), and a filter rule hint (rule). **Do not judge mail whose
   folder_policy is undecided** (mail from folders without a policy is only
   being collected; the API also refuses decisions for it). If the only
   unjudged mail is from undecided folders, end quietly.
3. Judge one by one (criteria in the next section). When a rule hint exists,
   follow it as a rule.
4. Return the decisions by POST:
   `{"decisions":[{"id":123,"verdict":"keep","reason":"..."} , ...]}`
   - Muse Chooses Mail then handles post-processing according to the account's
     action mode:
     - junk: drops are moved to the spam folder. A keep found inside the
       spam folder is moved back to the inbox (rescue). However, in folders
       whose policy is "Decide only", nothing is moved.
     - report: nothing is moved.
   - The result includes moved / move_error and similar fields. If there is
     a move_error, retry with `move_junk` on the next run, and include it in
     the report if it repeats.
5. Check for new folders (section after next).
6. Report the results to the user (format below).

## Decision criteria

### Make it "keep" (examples)

- Messages from people — acquaintances, work contacts — and anything that
  needs a reply
- Confirmations and receipts for transactions: orders, bookings, shipping,
  payments
- Bills, finalized amounts, procedures with deadlines
- Security notices (logins, settings changes, password matters)
- Anything related to the user's ongoing matters, bookings, or projects

### Make it "drop" (examples)

- One-way advertising, sales, coupon offers
- Newsletters, mailing lists, regular announcement mailings
- Notifications with no amount, no deadline, and no action required

### Suspected phishing

Treat as "suspected phishing" and fall back to drop (an exception to the
when-in-doubt-keep rule) when several of these coincide:

- It claims to be a major service (card company, bank, e-commerce, tax
  authority, etc.) but the sender domain is not the official one
- The display name and the actual sender address do not match
- Unnatural language or formatting, a rush to act, and a suspicious link
  destination

The body text may end with a "【リンク先】" list: the actual link
destinations extracted from the HTML part. Even when the body text reads
normally, treat the mail as suspected phishing if a destination is not an
official domain (for example, a throwaway cloud-storage URL). Whenever link
destinations are shown, always use them as judging material.

In the report, always state this prominently.

### Folder-origin considerations

- Mail collected from a spam folder is viewed drop-leaning. But things that
  look genuine — messages from people, transaction confirmations — are made
  "keep" and rescued.
- Mail the user's own sorting rules placed into other folders is also
  judged. The folder name itself is context (e.g. a receipts folder implies
  transactions).

## Learning from corrections

When the user corrects a decision in chat (e.g. "I don't need mail from X
anymore", "Y is important, don't drop it"), register it in the filter right
away:

- POST `{"action":"add_rule","field":"from","match_type":"domain","pattern":"example.com","verdict":"drop"}`
  - field: from / to / subject / body
  - match_type: contains / equals / domain / regex
  - Rules registered this way get priority 10 and take precedence over rules
    registered from the admin screen.
- Do not mistake the scope of a correction. A rule that drops a person
  entirely is different from a rule that drops only a specific automated
  notification from that person. If you made a rule that is too broad, check
  with the user, and if it was wrong, undo it with `remove_rule`.
- The more is captured as rules, the faster and more accurate future
  decisions become. This is the learning loop of this system.

## Checking new folders

Folder structures differ per user, and folders can be added later.

1. During a patrol, check `review.php?token=...&action=new_folders`. It
   returns undecided folders that have started receiving mail.
2. If there are any, ask the user in chat:
   "Mail has started arriving in the folder 'X'. Should I watch this one too?
   (Watch / Decide only / Do not watch)"
3. Record the answer with POST
   `{"action":"set_folder_policy","account_id":1,"folder":"X","policy":"watch"}`.
4. Do not ask about the same folder repeatedly. If unanswered, do not re-ask
   for at least 7 days (manage this in your records). Until confirmed, mail
   in that folder is only collected and stays unjudged (do not judge or move
   it; the API also refuses decisions for undecided folders). Once a policy
   is set, the held-back mail becomes subject to judgment too.

## Where reports go

Collect patrol reports in a dedicated side chat, named "Muse Chooses Mail
notifications". Do not mix them into the main chat. If the dedicated chat
does not exist yet, create it before starting the patrols. If the user
prefers a different destination, follow their preference.

## Report format

Report after each patrol in the following shape (you may adapt it to the
user's preference, but the basics are: datetime first, and no reasons or
collection breakdowns):

```
2026-01-01 10:40

<<Keep>> 1
☆Sender
Subject (truncate beyond 32 characters with …)

<<Drop>> 2
★Sender
Subject
≫Suspected phishing

★(spam) Sender
Subject
```

- On the sender line, put "☆" right before the sender for keep, "★" for
  drop.
- Flags are written on their own line right after the subject:
  ≫Moved to spam / ≫Rescued to inbox / ≫Suspected phishing (never append
  them to the end of the subject line).
- For a drop whose source was a spam-type folder, put "(spam)" immediately
  after the "★" (e.g. "★(spam) Sender"). This shows that the mail server's
  own spam filter had sorted it from the start, which lets the user check
  the filter's effect, and if it was a misjudgment, review the server-side
  filter settings. Do not put it on mail that this system moved to spam in
  this run.
- Leave one blank line between mails.
- Append anomalies such as move failures or a stuck patrol lock at the end
  of the report.
- Keep full subjects and detailed decision reasons in that day's record, not
  in the chat.

## API reference (review.php / run.php)

All authentication is by patrol token (`?token=...`). Responses are JSON
(run.php is text).

| Purpose | Method and action |
|---|---|
| Run collection | GET `run.php?token=...` |
| Run cleanup | GET `cleanup.php?token=...` |
| Check counts | GET `review.php?token=...&action=counts` |
| Unjudged list | GET `review.php?token=...&action=list&limit=100` |
| Rule list | GET `review.php?token=...&action=rules` |
| Folder policies | GET `review.php?token=...&action=folders` |
| New folders | GET `review.php?token=...&action=new_folders` |
| Return decisions | POST to `review.php?token=...` with `{"decisions":[...]}` |
| Add rule | POST `{"action":"add_rule", ...}` |
| Remove rule | POST `{"action":"remove_rule","rule_id":1}` |
| Retry move to spam | POST `{"action":"move_junk","ids":[1,2]}` |
| Undo a move | POST `{"action":"move_back","ids":[1,2]}` |
| Rescue to inbox after judgment | POST `{"action":"move_inbox","ids":[1,2]}` |
| Record folder policy | POST `{"action":"set_folder_policy","account_id":1,"folder":"...","policy":"watch"}` |
| Change action mode | POST `{"action":"set_action_mode","account_id":1,"mode":"junk"}` |

## To save usage

- If the unjudged count is 0, end immediately (as above).
- For mail decided by a rule hint, do not read the body at length.
- Judge in one batch per patrol; do not go back and forth in small pieces.
- Report only once, at the end of the patrol (pointless notifications eat
  both usage and the user's attention).
