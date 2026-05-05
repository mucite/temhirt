# Temhirt by Easymaz — Sales & Onboarding Playbook

For sales, school-relations, and anyone walking into a principal's office. The technical README lives at [`/README.md`](../README.md).

---

## The pitch (for schools)

**The problem every school has.** When a kid skips class, when grades come out, when an exam date moves — parents find out late, by word of mouth, or not at all. Phone calls don't scale; printed letters get lost; group chats need smartphones, data, and someone to manage them. Schools end up firefighting: parents calling at 2 PM ("is my kid in school?"), parent-teacher meetings dominated by misunderstandings, fee reminders nobody saw.

**What Temhirt does.** Every event — absence, low grade, holiday change, exam date, fee reminder — turns into a one-line Amharic SMS to the parent's basic phone. Instant. No app. No download. No data. Works on a 200-birr Tecno or a 15-year-old Nokia.

**Why it works in Ethiopia specifically:**
- **No app required.** SMS is the universal denominator. >95% of Ethiopian parents can receive an SMS today.
- **Amharic-first.** Templates render in Amharic by default; English available per-parent. No "translation app" friction.
- **One-click adoption for the school.** Principal logs in, imports the roster from a CSV, marks attendance — SMS goes out the same day. Setup → live in under an hour.
- **The system works *for* the school, not against it.** Save attendance early in the morning before SMS hours? It fires automatically at 06:00. Compose an announcement at 9 PM? Delivers tomorrow at sunrise. Save on a Sunday? Goes out Monday. Notice a typo after pressing send? Click Cancel — atomic abort. The school never has to remember to "come back later" — every action they take is honoured the moment the platform can honour it, or undone if it shouldn't be.
- **Parents never get stale SMS.** Every message type carries a freshness window — 12h for absences, 48h for grades, 24h for announcements. If a daily cap or rare gateway hiccup means a message can't deliver inside that window, the platform **doesn't ship it late** — it records the drop in the SMS log and lets the principal send a fresh follow-up. A 2-day-late "Liya scored 80 on Monday's quiz" never lands in a parent's inbox; the parent's trust in school SMS stays intact.
- **Drops are recoverable, not lost.** Whatever the reason a message couldn't go out (cap hit, gateway down, freshness expired), the principal sees an "Expired" badge on the announcement / grade / fee row with a one-click "Send follow-up" — composer pre-fills with the original content, principal edits to acknowledge the delay, ships fresh. No retyping, no re-import, no lost work. Same for individual rows in the SMS log: per-row Resend writes a brand-new SMS into the queue with a fresh relevance window.
- **Designed for scale.** A school with 800 students hitting "send grades" at 11 AM means 800 SMS converging on one moment. Temhirt batches per school into one bulk gateway call instead of 800 single sends — drains in seconds, no cap surprise, no late delivery. Multi-school evening pushes (every grade across every school converging on 17:00) drain in the first 5-minute tick after the window opens.
- **Pay in birr, in Ethiopia.** Chapa + Telebirr / CBE / mobile money. No forex, no foreign card, no compliance limbo.

**What the school gets in their first week:**
- Parents stop calling the front office at 11 AM asking if their kid is in class — they already got the SMS at 8:30.
- The "low-grade" parent meeting with two days' warning instead of two days' silence.
- Fee reminders that actually land. Bulk-send to the 30 overdue parents in one click; collection rates measurably move.
- A complete audit trail — every SMS the school ever sent, who sent it, who got it, whether it delivered.

**Who it's NOT for.** Schools below ~50 students don't have the operational pain to justify the cost.

**The honest competitive landscape.** Most Ethiopian schools today use **Telegram** for parent communication, not nothing. The pattern is:
- A Telegram channel/group for school-wide broadcasts ("school closed Friday for Meskel") — works well for the parents who are on Telegram.
- An **exercise book** (the kid's own notebook) for per-student communication — the homeroom teacher writes a note, the kid carries it home, the parent signs it and the kid carries it back. Slow, lossy, scales badly.

Temhirt's wedge is the **per-student case**. A Telegram channel can't easily say "Liya was absent today" or "Abel's Math grade is 8/10" — those are private, parent-specific messages. Replacing the exercise book with an SMS is the real value: every parent gets the message instantly on the phone they already own (basic Nokia included), in their language, regardless of whether they're on Telegram. The school keeps Telegram for broadcasts if they want; Temhirt fills the per-student gap.

For school-wide broadcasts, Temhirt is also better than Telegram because **every parent receives an SMS** — no requirement for a smartphone, data, or even a Telegram account. Schools that want both channels run Temhirt for SMS + their existing Telegram channel for richer media.

---

## Pricing

**Trial:** 14 days free, up to 300 SMS, no card required.

**School Pass:** **11,800 ETB / 3 months** (≈ 3,933 ETB/month) — flat, all-in. Chapa processing fee already baked in; no surprise add-on at checkout. Includes:
- Up to 800 active students
- 5,000 SMS / month included
- 1,000 SMS / day hard ceiling (anti-runaway)
- All staff accounts (1 principal + unlimited teachers)
- All features: attendance, grades, announcements, billing reminders, audit log, EC + GC dates, am/en bilingual

**SMS top-up:** **850 ETB for 1,000 extra SMS** (one-time, never expires) — flat, all-in, Chapa fee included. For announcement-heavy months.

**No auto-renew.** Each quarter the principal opts in. Stop = service pauses gracefully (1-day grace, then read-only). Data retained for 30 days after stop in case they come back.

**Bigger schools / heavier SMS volume** → custom pricing. Contact `info@easymaz.com`.

---

## The 30-minute demo (5 beats, in order)

A 30-minute call with a principal usually closes if you hit these five beats in order.

### 1. Open with their pain, not your product (3 min)
> "When a kid skips class, when does a parent typically find out?"

Common answers: end of day, next day, parent-teacher meeting, "they don't." The principal already knows the cost. Don't sell — name the problem in their words.

### 2. Show the SMS land on YOUR phone (5 min)
Log in to your demo account. Click `Dashboard → Send test SMS`. **Your own phone buzzes within 10 seconds, in Amharic, from sender `TEMHIRT`.** Nine times out of ten the principal asks "wait, can you do that for my parents too?" — that's the moment they're sold.

### 3. Show the attendance flow on real data (5 min)
- `Attendance` → toggle 3 students absent → Save
- `SMS Log` → see the three rows with status `sent`, with the actual Amharic body
- Show the parent dashboard's class-day banner ("You marked 3 absent today")

If the principal is in the room with their own roster, even better — pull up `Students → Import CSV` and bring in 20 of their kids' names.

### 4. Show the boring-but-critical stuff (5 min)
Not flashy but moves the deal:
- **Audit log.** Every SMS, ever, who sent it, who received it, status (sent / delivered / scheduled / skipped / expired / failed / cancelled). Drill from any announcement to its per-parent rows in one click. Filter by `Expired` to see exactly what the freshness window dropped.
- **Per-announcement delivery breakdown.** The Announcements list doesn't just say "7 parents notified" — it shows the live truth: ✓ 5 delivered · 🕒 2 scheduled · ⏱ 1 expired. If the school typo'd a date, **they hit "Cancel 2 scheduled" and the still-queued SMS stop dead** — already-delivered ones can't be unsent, but the rest do. Same on individual rows in the SMS log. Atomic — a cancel racing the worker fails cleanly with "Too late, already at the gateway", no double-state.
- **"Send follow-up" for what didn't get through.** When a row expires past its freshness window, the announcements list shows a "Send follow-up to N" link that opens the composer pre-filled with the original content + audience. The principal edits ("Sorry for the delay — Friday's parent meeting was…"), ships a fresh announcement, and parents get a current SMS instead of yesterday's news. For one-off SMS in the log (a single grade, a single fee reminder), there's a per-row Resend button that does the same thing for that one recipient.
- **Smart delivery hours.** SMS sends Mon–Sat 06:00–21:00 Addis time. **A principal who composes an announcement at 22:00 doesn't get blocked** — the system saves it, shows them "delivers tomorrow at 06:00", and fires it automatically when the window opens. Sunday saves go out Monday morning. The school's action always succeeds; the platform manages timing.
- **Evening-push for grades + teacher notes.** A teacher who records a low math grade at 11:00 doesn't fire the SMS at 11:00 — Temhirt holds it until 17:00 so the parent reads it when the kid is home and they can have the conversation right then. Same for free-text teacher notes ("homework due tomorrow", "lost their notebook in class"). Compose any time of day; parents always read these in family-together hours. *(Show this live: record a grade at the demo, point at the toast: "Recorded · parent gets the SMS today at 17:00." Principals nod — they immediately see why this is better than firing-and-forgetting at 11:00.)*
- **Same-day-only for absentees.** "Liya was absent yesterday" texts don't fire the next morning — by then the kid is home, the parent already knows, it'd be archaeology. Attendance saves outside the school day (06:00–11:59) are refused at the form so the school can't accidentally generate stale notifications. Parents trust that an absentee SMS = current information.
- **Urgent per-student SMS for genuine emergencies.** Open a student's profile, hit the **Urgent** chip, type "Liya has a fever — please come collect her now." The SMS bypasses the 06:00–21:00 quiet window and lands on the parent's phone immediately, regardless of the hour. Rate-limited to one urgent every 10 minutes per school so it stays the exception, not the rule. Pickup-your-child, lockdown lifted, accident pickup — the cases where a 6-hour deferral would be cruel.
- **Caps.** 8 SMS/day per parent maximum, no matter what. They can't accidentally spam.
- **Account safety.** If someone tries the wrong password 5 times, the account locks for 15 minutes — even if they have the right one on the next try. Anyone changing the principal's phone, email, or password triggers an instant SMS *and* email to the original phone + email — so a takeover attempt can't happen quietly. Rotating the password also kicks every other device out of the account. Useful when a principal asks "but what if my login leaks?"
- **Bilingual.** `Settings → Account → English` shows the same UI in English. Parents pick per-student.

### 5. Pricing in one sentence (2 min)
> "11,800 birr for the term — flat, all-in, no extras at checkout. Includes 5,000 SMS a month and up to 800 students. Pay once per quarter via Chapa — Telebirr, CBE, or mobile money. No card, no forex. 14 days free first."

Stop talking. Wait.

---

## Common objections + the one-line answer

| Objection | Reply |
|---|---|
| *"Parents won't read SMS."* | Open rate on SMS in Ethiopia is ~98% within 4 hours. Compare to your last newsletter. |
| *"My teachers aren't tech-savvy."* | Show them attendance: tap green/red on each name, hit Save. Two buttons, no training. |
| *"What if a parent has no phone?"* | They write the parent_phone field on the school form anyway. If a kid genuinely has no parent phone, the row is skipped silently — never charges, never errors. |
| *"What about data privacy?"* | Show `Legal → Privacy` (Ethiopian Proclamation 1321/2024 compliant). No SMS stored beyond 90 days; parent can request deletion any time. |
| *"What if it breaks during the school day?"* | The SMS gateway (AfroMessage) has 99.9% uptime; we have a backup pinger and a queue worker. If we're ever down longer than 30 min, every school gets a refund-day on their plan. |
| *"I want to try it before paying."* | 14 days free, 300 SMS, no card. They self-serve at `temhirt.et`. |
| *"We already use Telegram for parents."* | Telegram is great for school-wide broadcasts, but it can't message Abel's parent specifically without messaging everyone. Temhirt does the per-student case — replace the exercise book, not the Telegram channel. Most schools end up running both. |
| *"Why not WhatsApp / Telegram?"* | Both need a smartphone, data, and someone to admin a group. SMS works on every phone in Ethiopia, including basic Nokias. Per-student SMS is also private — the parent of an absent kid finds out without the rest of the class group seeing. |
| *"How do I know my parents are getting them?"* | Show the SMS Log filtered to status=delivered. Each row has the AfroMessage delivery receipt. |
| *"What if a message can't deliver in time?"* | Every type has a freshness window (12h absent, 48h grade, 24h announce). If the platform can't deliver inside it — cap hit, gateway hiccup — the SMS is recorded as `Expired` in the log instead of shipping late. The principal sees a one-click "Send follow-up" with the original content pre-filled. Parents never get a 2-day-late SMS; principals never lose the recipient list. |
| *"Will my school's growth break the system?"* | The platform batches per-school into one gateway call per send, and the gateway paces delivery downstream. A school sending 800 grades at 11 AM is one HTTP call, not 800. We've tested up to multi-school 4,000-row evening pushes draining in the first scheduler tick. |
| *"What if someone steals my password or phone?"* | Account locks after 5 wrong password tries (15 min cool-down). Any change to phone, email, password, or name pings the original phone *and* email instantly — so a takeover triggers an alarm before damage is done. Changing the password also signs out every other device. |
| *"Can I update my own phone number later?"* | Yes — `Settings → Account`, principal-only. Asks for the current password before any sensitive change, and re-verifies the new phone before billing alerts resume on it. |
| *"Can I see the payment flow before paying?"* | Yes — ask sales to flip your school into sandbox mode. Every checkout you start uses Chapa's test keys; you walk the full Subscribe → checkout page → school-active flow with a Chapa test card, no money moves. Production schools never touch the test keys. |
| *"What if there's a real emergency outside SMS hours?"* | Open the student's profile, hit Urgent, type the message. Bypasses the 06:00–21:00 window — parent's phone buzzes immediately. Rate-limited so it stays an emergency feature, not a habit. |

---

## After the demo

Three things, nothing else:
1. The trial signup link: `https://temhirt.et/school-sms-ethiopia`
2. The CSV roster template: `Settings → Students → Import → Download template`
3. **Your phone number** for "stuck on something" — NOT a generic support inbox. Ethiopian schools convert on personal contact, not ticket queues.

---

## First-24-hour onboarding checklist

- [ ] Principal verifies their phone (OTP SMS — they'll ask, "wait, this is the same SMS my parents will get?" yes)
- [ ] CSV roster imported (1 file, name + parent name + parent phone)
- [ ] First attendance day marked → first absence SMS lands
- [ ] Principal sees the SMS Log and feels the "oh, this actually works" moment
- [ ] At day 7: nudge to add the school logo + sender ID (optional but increases parent open rate)
- [ ] At day 12: pricing reminder, link to `Settings → Billing → Pay now`

**Schools that complete steps 1–4 in week one convert at >70%. Schools that only complete step 1 convert at <10%.** The whole funnel is "did they send a real SMS to a real parent in week one." Build your follow-up around that.

---

## What sales reports back to the product team

Useful signal we want from every demo and every churn call:

- **What template was missing?** (Common: "we need a homework-not-submitted SMS")
- **What field was missing on the parent profile?** (Common: alternate phone, language preference per parent — not per student)
- **What integration?** (Common: "can it pull from our existing Google Sheet?", "can it talk to school-management-software-X?")
- **What language other than am/en?** (Common: Afaan Oromoo, Tigrinya. We have the i18n plumbing; we don't yet have the templates.)

A short message in the team channel with one bullet per category from each sales call adds up to the next quarter's roadmap.

---

## For new sales hires — getting your /admin login

Ask the founder to run, on the production host:

```bash
php artisan admin:create your-name@temhirt.et --name='Your Name' --phone=09XXXXXXXX
```

That creates a `sales` role account on the platform-admin school. The founder shares the printed temp password once. Your first login lands on `/admin/security` — scan the QR code into Google Authenticator (or any TOTP app), confirm the 6-digit code, save the recovery codes somewhere safe. From then on every login asks for the code.

What you can do with the sales account:
- See every school in the system, search by name / license / region
- Create a new school during a sales call (`/admin/schools/new`) and walk the principal through KYC together
- Approve or reject KYC submissions
- Flip a demo school into Chapa sandbox mode so you can demo the full payment flow with a Chapa test card

What you can't do (founder territory):
- Change SMS sender IDs
- Suspend / unsuspend a school
- Comp top-ups or extend trial / paid periods
- Delete a school
- See the queue dashboard

If you need any of those, ask the founder. The role line is deliberate — it scopes accidents.
