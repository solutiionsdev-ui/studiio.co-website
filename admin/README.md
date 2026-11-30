# STUDIIO.CO admin panel

A small PHP admin for studiio.co, connected to Claude Code through **shared content files**:
the panel and Claude Code both edit `content/*.json`, so whatever one changes the other sees.

What it manages today:

| Page | Edits |
| --- | --- |
| Selected work | `content/work.json`: add, edit, reorder, remove projects (image upload, EN/AR titles, service filters, sector) |
| Hero reel | `content/reel.json`: the film strip and full-screen reel |
| Copy (EN / AR) | `content/copy.json`: every string on the page, side by side |
| Client logos | `content/clients.json`: upload, reorder, rename, scale |
| Pipeline | The client system: every client and project through the 11 onboarding stages, with stage checks, checklist, documents, invoices, payments, shoots, messages and an activity log. Stored privately, never in Git. |
| Payments | Invoices and payments across all clients: received, outstanding, per month, CSV export, and the private "how to pay" text for invoices. |
| Leads | Enquiries from the contact form: status, private notes, reply, CSV export, **Add to pipeline**. Stored privately, never in Git. |
| Reels | (this Mac only) Client reels edited with Reels Montage PRO: beats, an effect per beat, live preview, chat with Claude, preview frames, render |
| Effects | (this Mac only) Every effect the reel editor can use, with a picture of each drawn over one of your reels, plus the video effects and the beat sheet's camera moves, transitions and sounds |
| Ask Claude | Send a task to Claude Code; review its changes; publish or discard |
| Publish | (this Mac) commit + push the changes you pick → Hostinger deploys `main` |
| Raw JSON | Any content file directly (services, articles, sectors…), with the same checks |

Every save is validated (images must exist, categories must be real, Arabic gaps are flagged, copy HTML is limited to `<em>`, `<br>`, `<span>`), and a save is refused if the file changed since you opened it, for example because Claude Code edited it in the meantime.

---

## Run it on your Mac

You need PHP 8.1+ (`~/.local/bin/php` is a standalone PHP 8.4 installed for this) and Git.

```bash
cd ~/Desktop/STUDIIO.CO-WEBSITE
~/.local/bin/php admin/tools/setup.php          # once: your login (email + password)
~/.local/bin/php -S localhost:4380 admin/dev/router.php
```

Open http://localhost:4380/admin/ (the site itself is http://localhost:4380/).

On this Mac, **saves write the files in this folder** and nothing goes live until you press **Publish**, which commits the changes you tick, pushes to GitHub, and Hostinger deploys `main`.
The local server never sends email: a contact-form test is saved as a lead only.

### Ask Claude on this Mac

"Ask Claude" runs Claude Code headless (`claude -p`) in this folder, using model `claude-opus-5-5`, with file tools only (no shell, no web) and a $3 cap per task. It reads `CLAUDE.md`, edits the content files, and the panel shows what changed, ready to publish or discard.

The `claude` command-line tool needs its own sign-in, separate from the Claude desktop app. Once, in Terminal:

```bash
claude auth login
```

(Or put an Anthropic API key in `claude.api_key` in `.private/config.php`.)

### Pipeline (client system)

The **Pipeline** page follows every studiio.co client from the first message to the follow-up, through the stages of the onboarding spec: Lead → Intake → Proposal → Agreement → Onboarding → Kickoff → In production → Review → Delivered → Offboarding → Follow-up. It works on this Mac and online.

- **New client**: business, contact, phone, email, preferred channel, track (retainer, production or photography) and source. Or open a website enquiry in **Leads** and press **Add to pipeline**.
- **Board**: one column per stage, one card per project, with the days in the stage, the next action (red when overdue) and a red edge when the project is waiting on the client. **List** shows the same as a table.
- **Client page**: the stage line, and what the current stage needs before the project can move on, with a button to record each step (qualified, intake received, proposal accepted, agreement signed, kickoff done, first draft delivered, approval, testimonial requested, check-in). Also the next action, project details, payments, the asset and access checklist (created from the track when the project reaches Onboarding), shoot dates, messages, documents and the activity log.
- **Rules**: a project moves on only when its stage is done. Moving on anyway, skipping stages, booking a shoot before Kickoff or closing early asks for a reason, and the override is logged with the date and who did it. Every stage change is logged.

Where things live: the records (clients, projects, checklist, documents, payments, messages, activity) and the made PDFs in the private data folder under `crm/` (`.private/data/crm/` on this Mac, `studiio-private/data/crm/` on Hostinger), never in Git. Settings and all client-facing wording in `admin/crm/studiio.co/` (see its `README.md`: `settings.json`, and the templates for the checklist, intake, proposal, agreement, welcome pack, kickoff agenda, feedback rules, messages and labels). After editing any of them, run `php admin/tools/check-crm.php`. Another business (studiio.ai, solutiions.dev) gets its own folder next to `studiio.co`.

**Documents and the intake questionnaire** (phase 2), on the client page:

- **Intake questionnaire**: **Make the link**, then **Send…**. The client fills it in on their phone at `studiio.co/client/?t=…`; the answers appear on the client page, fill in Instagram, TikTok, website, preferred channel and approver, tick the "three accounts you love" checklist item, and complete the Intake stage.
- **Documents**: make the proposal, quotation, agreement, welcome pack and kickoff agenda from the templates with the client's details. Each has a PDF (in the quotation's look: black band, STUDIIO logo, one flat total) and a private page link with a Download PDF button.
- **Signing** (`admin/lib/crm-sign.php`, `client/sign.js`): draw **your signature** once in the Documents card (it is kept in the private data folder as `crm/owner-signature.json`, never in Git); every agreement made after that arrives signed on Studiio's side, where the agreement template has `[signatures]`. On the agreement or proposal page the client sees "Awaiting your signature · Add signature": a sheet sums up the document, then they draw their signature (or type their name), tick "I agree" and press **Sign & send**. Their name, signature and date fill their place on the page and in the PDF, with an evidence line: the time (UTC), how they signed, and the SHA-256 of the copy that was sent. The record also keeps their network address and browser (shown in the Documents card). Signatures are pen strokes, not images, checked number by number on the server. `client/sign.js` is the only script on client pages (the CSP allows `script-src 'self'` and nothing inline); without it the page falls back to a typed name. The admin's **Page** preview can't sign. **Send…** opens WhatsApp or your email with the message ready; you press send there, and it's logged and the document is marked sent, then opened when the client opens it.
- **Messages → Write…**: any message from `messages.json` (kickoff recap, handover, testimonial, referral, check-in, renewal), filled in, editable, sent the same way.

Nothing is sent automatically. PDFs are made by the admin itself (`lib/pdf.php`), so they work on this Mac and online. Client records on this Mac and online are separate: use studiio.co/admin for real clients, so their links point to studiio.co.

**Invoices and payments** (phase 3):

- On the client page, **Payments** lists the project's invoices (deposit, final, monthly for retainers, or other), numbered `INV-YYYY-NNN`, each with a PDF, a client page and **Send…**. Sending the agreement drafts the deposit invoice (a retainer's first month), and recording the client's approval drafts the final invoice; drafts are never sent by themselves. The message that sends each of them (and each month's invoice) waits in **Approvals**, and it goes away by itself if you send the invoice another way, it gets paid, or you delete it.
- **Record payment…** (or **Paid…** on an invoice) records a payment against an invoice; the invoice turns paid when it is covered and its PDF shows what was paid. The stage checks (deposit, final payment) follow the payments.
- The **Payments** page: received this month and this year, outstanding invoices (overdue marked), projects not invoiced yet, totals per month, every payment (filter by month, **Export CSV**), and **How to pay**: the Whish number or bank details printed on invoices, kept privately in the data folder, never in Git.

**Client portal** (phase 5, built before phase 4 at Mario's request):

- **Client portal** card on the client page: **Make the portal link**, then **Send…**. The client's page (`studiio.co/client/?t=…`, no password) shows where the project is and the coming dates, their documents (they **accept the proposal** and **sign the agreement**: see Signing below), the files to review, and the checklist (they upload files or tick items with a note).
- **Files for the client**: upload finished videos and photos (in 4 MB pieces, any size up to `portal.max_file_mb`), then **Share with the client**. The client watches on their phone, sends one feedback message per round, or approves by typing their name (completes Review and drafts the final invoice). Uploading after feedback starts the next round; rounds beyond the included ones are marked extra.
- **Downloads** open once the project is fully paid (`portal.downloads`) and close `delivery_link_days` after Delivered; you can open or close them by hand.
- Files are stored privately on the server in the data folder (`crm/media/` deliverables, `crm/uploads/` what clients send), served only through the client's link or the signed-in admin, and deleted with the client. Check your Hostinger plan's disk space in hPanel.

**Automation and Approvals** (phase 4):

- The rules of spec section 6 run by themselves: a qualified lead drafts the intake link; an intake not filled in after 3 days drafts one reminder, then flags it for you; an accepted proposal makes the agreement and the deposit invoice and drafts the agreement message; a signed agreement plus the deposit makes and drafts the welcome pack and moves the project to Onboarding; checklist items due in 2 days draft a reminder; a full checklist tells you to book the kickoff; sharing a round starts the feedback timer, and late feedback drafts a reminder and moves the delivery date; the final payment moves the project to Delivered and drafts the handover; 3 and 60 days after the handover draft the testimonial request and the check-in. A deposit, first-month or final invoice drafts the message that sends it. An invoice the client has but hasn't paid 3 days after its due date (or after you sent it, when it is due on receipt or that is later) drafts one reminder; if it's still unpaid 7 days after you sent the reminder, you get a note. If a payment on that project was recorded without an invoice, you get a note instead of the client getting a reminder. Closed projects are still checked, lost ones aren't. Days: `timing.invoice_reminder_days` and `invoice_flag_days` in `settings.json`; wording: `invoice_link` and `invoice_reminder` in `messages.json`. Internal steps are logged as "automation".
- **Approvals** (menu, with a badge): every drafted message waits there. Edit it, choose WhatsApp or email, then **Approve and send** or **Dismiss**. Nothing reaches a client before that, unless you tick a template under Settings → Send without approval (only with n8n). Sent messages go into the client's message log.
- Timed rules run when the admin is opened (at most every 15 minutes), from **Check the rules now**, from n8n (`hooks.php?action=tick`) or from a cron job (`php admin/tools/tick.php`, for example hourly in hPanel → Advanced → Cron Jobs).

**Connecting n8n** (Approvals → Settings): paste your n8n Webhook node's Production URL, press **Make a key**, then **Send a test**. In n8n:

1. **Webhook** node, POST, with Header Auth: header name `X-Studiio-Key`, value the key. It receives `{"event": "send", "id", "channel" ("whatsapp" or "email"), "to": {"whatsapp" (digits with country code), "email", "name"}, "subject", "text", "callback": {"sent", "failed"}}` (and `{"event": "test"}` from the test button: just answer 200).
2. Send it: by `channel`, your WhatsApp node or provider, or your email node.
3. **HTTP Request** POST to `callback.sent` with the header `X-Studiio-Key` and the body `{"id": "<the id>"}`; on an error, to `callback.failed` with `{"id", "error"}`.
4. Optional: a Schedule trigger (hourly) that POSTs to `…/admin/hooks.php?action=tick` with the same header.

Until n8n is connected, **Approve and send** opens WhatsApp or your email on the device you're using, with the message ready, and logs it. The n8n address and key are kept privately in the data folder (`crm/automation.json`), never in Git.

**Asking Claude about clients** (`lib/crm-assistant.php`, `assistant.php`, `tools/assistant.php`): "send a reminder to client X", "who hasn't paid?", "what's waiting?".

- Once: online, **Approvals → Settings → Claude → Make a key** and copy it; on this Mac run `~/.local/bin/php admin/tools/assistant.php setup` and paste it (it goes into the Keychain). Then ask Claude Code, on the Mac or from the phone (Remote Control). **Turn off** stops it at once.
- Claude finds the client, drafts the message into **Approvals** and shows you the text; after your yes it gives you the WhatsApp or email link, you press send, and it is logged when you say you sent it. The link needs a code tied to exactly the text and recipient you saw, so a draft that changed has to be shown again. With n8n connected there is no link: you approve it in Approvals.
- It can't send, delete, record payments, move stages or change settings, its drafts never go out by themselves (also with a ticked template), and it can't drop the automatic ones. It sees names, projects, stages, next actions, unpaid invoices and drafts; phone numbers and emails are masked until you ask for the link. Every draft is in the activity log.
- The key is stored only as a SHA-256 (`crm/assistant.json`, private data folder), works only on `assistant.php`, and is separate from n8n's. Limits: 120 calls per 10 minutes, 30 drafts an hour, 20 wrong keys per 10 minutes.

**Retainer cycles** (phase 6):

- For a retainer, stages 7 to 9 repeat every month. The **Monthly cycles** card (retainer projects) has one month each: the content plan (write it, **Share the plan with the client**; the client approves it by typing their name on the portal or asks for changes), the shoot visits used out of **Shoot visits per month** (Project details; unused ones don't roll over unless `unused_visits_roll_over` says so), the deliverables due, delivered (set when the client approves that month's files, or by hand), and the month's invoice. **Close the month** when it's done.
- Each month starts by itself once the project is In production (and when it first gets there), with its invoice and a draft of the invoice message in Approvals. 10 days before the month ends, the renewal summary is drafted with what was delivered and the visits filled in; you add what performed best.
- **End the retainer…** sets the last month: at the earliest after the notice period and the minimum term (settings). When that month is closed, the project moves to Offboarding.

Signed copies by email can be added as an n8n message once n8n sends email.

### Reels (this Mac only)

The **Reels** page is an editor for client reels, built on Reels Montage PRO in `~/reels-montage-pro` (found automatically; set `reels.dir` in `.private/config.php` if it moves). It only appears on the Mac that has the package, never online: the engine needs Whisper, Apple Vision, ffmpeg and Chrome.

1. **New reel**: title, client (from your leads), raw take or already edited, and the video. The panel uploads it and runs the engine's `new_project.sh` (transcript, face, person cut-outs). A 20-second clip takes about a minute.
2. **Beats**: the video is split into beats, one per spoken phrase, each with a big word and an effect picked by the engine. Click a beat to change its big word, accent colour, behind-the-head, the effect and the effect's text, list, number or photos. **See all effects** opens the live gallery. The preview on the left shows the effects live over the video (person cut out, so "behind you" effects really go behind you).
   Each beat also has its **beat sheet** choices: the **camera** (as filmed, punch in, slow push in, step zoom; a zoom video effect that stops 0.55 s before the next camera cut and is skipped when there isn't 0.8 s), the transition **into this beat** (cut, blur, flash, dip to black), its **sound** (auto, whoosh, pop, hit, glitch, silent) and an optional **second effect** with its own fields. Seven effects are drawn by the admin itself (`chipGrid`, `profileCard`, `commentBar`, `propIn`, `phoneWhip`, `photoFan`, `sideCard`); the rest come from the package.
   **Beat sheet** (top right) lists every beat in one table, like the HAQQ film sheets: what is said, the words on screen, the effects, camera, transition and sound. Approve it before rendering; Render asks first when it isn't approved or changed since. **Copy as text** gives the same sheet for a message.
3. **Ask Claude**: write what to change ("a collage of my photos at 0:07", "less text after 0:15"). Claude Code edits the reel's `beats.json` (model `claude-opus-5-5`, file tools only, $1 cap per message) and the beats update by themselves.
4. **Preview frames** runs the engine's overlap check and `preview.py` (one frame per beat, with video effects and glass blur). **Render video** runs `build.py`; it stops if text overlaps (you can render anyway), and the result is under **Final video** and **Download**.

Where things live: the engine project (video, transcript, masks, `beats.json`, `overlay.html`, `out.mp4`) in `~/reels-montage-pro/projects/<reel>/`; the client, status, chat and job logs in `.private/data/reels/`. The plan is `beats.json`; before a preview or render the panel copies it into the project's `overlay.html` as a marked `STUDIIO BEATS` block (from `lib/reels-bridge.js`), so the engine itself is unchanged. Reels Montage PRO is a paid, personal-use package: nothing from it is copied into this (public) repository.

**Effects** (in the menu, and **Effects library** on the Reels page) lists everything the editor can use: every effect by group (with a STUDIIO tag on the ones the admin draws itself), the video effects, and the beat sheet's camera moves, transitions and sounds. Search finds effects by name, use or what they need ("photos", "numbers"); click one to see what to fill in. **Draw the pictures** runs `tools/reels_library.py` as a job on the reel you pick (about 30 seconds): it draws every effect with sample content over that reel in a hidden copy (`projects/.studiio-library-*`, removed afterwards) and keeps the stills in `.private/data/reels/library/`.

You can also work on a reel in Claude Code directly: `cd ~/reels-montage-pro`, start `claude`, and ask it to edit `projects/<reel>/beats.json`. The panel picks the changes up.

---

## Put it online (studiio.co/admin)

Online, the panel runs on Hostinger next to the site. Saves become commits to GitHub (Hostinger then deploys them, about a minute), leads and Pipeline records are stored on the server, and Ask Claude runs in GitHub Actions and opens a pull request you merge from the panel.

1. **Create the private folder on Hostinger.** In hPanel → File Manager, next to `public_html` (i.e. `…/domains/studiio.co/`), create a folder `studiio-private`. It is outside the website, so it is never served.
2. **Make a GitHub token.** https://github.com/settings/personal-access-tokens/new: a fine-grained token, repository access *only* `solutiionsdev-ui/studiio.co-website`, permissions **Contents**, **Pull requests**, **Actions** = Read and write.
3. **Write the online config on your Mac** and upload it:
   ```bash
   ~/.local/bin/php admin/tools/setup.php --online
   ```
   This writes `.private/online/config.php` (git-ignored). Upload it to `studiio-private/config.php` on Hostinger. Leads and sessions will be created in `studiio-private/data/`.
4. **Publish the admin code** (commit + push to `main`). Hostinger deploys it; open https://studiio.co/admin/.
5. **Check PHP on Hostinger** (hPanel → Advanced → PHP Configuration): PHP 8.1 or newer, with `curl`, `fileinfo` and `gd` enabled (they usually are).
6. **For Ask Claude online** (optional), in GitHub:
   - Install the Claude GitHub app on the repo: run `claude`, then `/install-github-app`.
   - Add a repository secret `CLAUDE_CODE_OAUTH_TOKEN` (create it with `claude setup-token`; it uses your Claude plan), or `ANTHROPIC_API_KEY`.
   - Settings → Actions → General → Workflow permissions → tick **Allow GitHub Actions to create and approve pull requests**.

Security notes: one admin login (bcrypt hash, 5 failed attempts per 15 minutes per IP), HttpOnly + SameSite=Strict session cookie scoped to `/admin/`, a CSRF token on every change, a strict Content-Security-Policy, and `noindex`. `admin/lib`, `admin/tools` and `admin/dev` are blocked by `.htaccess`, and their PHP does nothing if requested directly. The repo is public: never commit `.private/` (it's in `.gitignore`).

---

## Working with Claude Code directly

Open this folder in Claude Code and ask for content changes in plain words. `CLAUDE.md` tells it where everything lives and the rules (EN + AR together, no invented clients, valid JSON). After it edits, run:

```bash
~/.local/bin/php admin/tools/check-content.php
```

Its changes show up in the panel straight away (on this Mac) under **Publish**.

## Files

```
admin/
  index.php          page shell (login + app), CSP
  api.php            JSON API
  assets/            admin.js (UI), admin.css
  lib/bootstrap.php  config, sessions, login, CSRF, helpers
  lib/content.php    content files, validation, local/GitHub storage, image uploads
  lib/publish.php    pending changes, diff, publish (git), discard
  lib/claude.php     Ask Claude: local `claude -p` runner, GitHub Actions runner
  lib/leads.php      lead storage (used by contact.php too)
  lib/crm.php        Pipeline: clients, projects, stage checks, checklist, payments, messages, activity
  lib/crm-docs.php   Pipeline documents: templates, proposal/quotation/agreement/welcome pack, intake form, messages
  lib/crm-pay.php    Pipeline invoices and the Payments page
  lib/crm-portal.php the client portal: deliverables in rounds, client uploads, feedback, approval, signing
  lib/crm-auto.php   automation rules, the Approvals inbox, sending through n8n
  lib/crm-cycles.php retainer months: plan, visits, deliverables, invoice, renewal, ending the retainer
  assistant.php      the address Claude's client command calls (its own key): find, unpaid, drafts, draft, link, sent
  lib/crm-assistant.php  what that command can do; tools/assistant.php is the command itself
  hooks.php          the address n8n calls (key in the X-Studiio-Key header): outbox, sent, failed, tick
  lib/pdf.php        small PDF writer (Helvetica, the STUDIIO logo from img/studiio-logo.svg), no libraries
  crm/studiio.co/    Pipeline settings.json and client-facing templates/ (read from disk, blocked from the web)
  lib/reels.php      Reels: projects, beats.json, engine jobs, reel chat (this Mac only)
  lib/reels-bridge.js  turns beats.json into effects inside the engine's overlay.html
  reels-file.php     serves the engine's overlay, bank and reel files to the editor (key in the URL)
  tools/reels_auto.py  reads the engine's automatic plan for a new reel
  tools/reels_library.py  draws a still of every effect over a reel, for the Effects page
  tools/setup.php    create/update the private config
  tools/check-content.php  validate content/*.json
  tools/check-crm.php      validate the Pipeline settings and templates
  tools/tick.php           run the timed automation rules (for a cron job)
  dev/router.php     local dev server router
client/              client links (studiio.co/client/?t=…): the portal, documents and the intake questionnaire
.github/workflows/ask-claude.yml   Ask Claude online (Claude Code in GitHub Actions → pull request)
```
