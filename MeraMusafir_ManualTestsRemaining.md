# Mera Musafir — Manual Tests Left For You

Everything single-account was driven and passed during the QA session. What's
below is what a machine can't do alone: flows that need **two people acting at
the same time**, live **real-time** delivery, or a second live browser.

**Tip:** use two browsers (or one normal + one incognito window) so you can be
two people at once. If something looks broken, **hard-reload first
(Cmd/Ctrl+Shift+R)** — a stale bundle has been the culprit more than once.

Seeded logins (password `password`): travellers `test1..test6@test.com`
(test1/3/5 female, test2/4/6 male), agencies `agency1@ / agency2@test.com`,
admin `admin@meramusafir.com`.

> **Already armed for you:** `test1`'s privacy is set to *"People I follow"* for
> the §6 "knock first" test.

---

## First — re-check the 3 bug fixes from this session

- [ ] **Women-only gate.** As a **male** (test2), open a women-only trip (e.g.
      "Deosai escape"). You should see **"This is a women-only trip."** instead
      of a Join button. *(Verified once — sanity re-check.)*
- [ ] **Drawer refresh on account switch.** Log in as an **agency**, then log
      out and log in as a **traveller** on the same tab **without reloading**.
      The left drawer should immediately show the traveller nav, not the agency
      console. *(Verified once — sanity re-check.)*
- [ ] **Suspended-login copy.** Suspend an account in the admin console, then
      try to log in as it. The error should now read **"Your account has been
      suspended."** (was "…blocked."). *(Backend one-liner — not re-tested in a
      browser.)*

---

## §4 — Trip lifecycle (the two-account tail)

Host = test1, joiner = a second traveller (test2).

- [ ] **Request-to-join → pending.** On a *requires-approval* public trip, the
      2nd traveller taps **Request to Join** → lands **"Awaiting approval"**,
      seat count unchanged.
- [ ] **Duplicate request.** Same person requests again → *"your request is
      already in, host just needs to approve"*.
- [ ] **Date-conflict notice.** Join a trip that overlaps one you're already on
      → the join popup shows an **amber notice** naming the clash but still lets
      you continue.
- [ ] **Host approves.** As host, a **Join requests** section lists the pending
      person with **Approve / Decline**. Approve → member added, seat +1,
      request clears.
- [ ] **Host declines** (on another request) → request clears; the person is
      told it wasn't approved.
- [ ] **Remove a member.** Host's member card ⋯ → **Remove from trip** (a
      regular member's card has no such option). Seat −1, they're notified.
- [ ] **Rejoin needs approval.** The removed member taps **Request to rejoin** →
      lands **pending** even on an open trip; host must approve again.
- [ ] **Host can't remove self; non-host can't remove anyone.**
- [ ] **Invite via DM (host).** Host DMs someone → trip-invite dropdown → send →
      they accept → they **join directly** (host invite bypasses approval).
- [ ] **Invite via DM (member).** A regular member of a requires-approval trip
      invites someone → they accept → they land **pending** (host still
      approves).

## §5 — Trip tools, live (members only)

Two members in the same trip.

- [ ] **Chat** — message arrives live (no reload).
- [ ] **Itinerary** — add a day/activity; the other member sees it update live.
- [ ] **Expenses** — add an expense; split/settlement recomputes live.
- [ ] **Checklist** — add/tick items; live for the other member.
- [ ] Non-members can't reach any of these tools.

## §6 — Direct messages

- [ ] **Live delivery.** B sends a text → A (chat open) receives it live.
- [ ] **Character cap** — paste past the limit → capped with the limit banner.
- [ ] **Knock-first gate.** From an account test1 does **not** follow, try to DM
      test1 (privacy = "People I follow") → the **"Knock first"** message-request
      composer opens (not an error).
- [ ] Send the request → test1 sees it in the **bell** with Accept / Ignore and
      the note quoted.
- [ ] **Accepting** delivers the held message, opens the chat, and follows the
      sender back.
- [ ] Sending a request **auto-follows** the recipient.
- [ ] A **blocked** person can't DM you and vice-versa (both directions).

## §7 — Feed bits not covered

- [ ] **Video post** shows a **poster frame** (not a black rectangle) before
      play; plays inline.
- [ ] **GIF / Music** shelves show a friendly *"not set up yet"* note until the
      free Giphy/Jamendo keys are added (not an error).
- [ ] **Double-tap** media → heart-burst + like; double-tapping again never
      un-likes.

## §8 — Sharing a post to a DM

- [ ] A post's **Send** → search a person → send → it lands as a **preview
      card** in their chat (image/music preview if present).
- [ ] Clicking the card opens the **exact** post (single-post view).
- [ ] If the recipient **blocked the author** → card reads **"Post
      unavailable"**.

## §9 — Notifications (trigger as B, watch A's bell)

- [ ] **Follow** → teal person badge.
- [ ] **Comment** on your post → amber chat badge.
- [ ] **Like** your post → pink heart badge.
- [ ] **Message** → violet badge.
- [ ] **Sidebar red dots** on the relevant tab; opening the tab clears it.
- [ ] Bell counts unread; **Mark all read** clears; clicking a notification
      navigates to the right place and marks it read.
- [ ] **Live:** with the bell closed, B acts → the count/dot appears within a few
      seconds (or ≤45s if Reverb is down).

## §10 — Real-time (needs `reverb:start` running)

- [ ] **DM** — B sends, A (chat open) sees it live.
- [ ] **Trip chat** — B posts, A (same chat) sees it live.
- [ ] **Community** — B publishes; A (on Community) sees a **"N new posts"** pill
      → clicking prepends it.
- [ ] **Notifications** — B follows/likes/comments; A's bell updates live.
- [ ] Open a DM, then Community, then a trip chat in one session → all keep
      working (shared Echo connection doesn't clobber channels).

## §11 — Booking bits not covered

*(Full book → approve → pay → receipt → transactions + 5% fee → subscriptions
were all verified this session.)*

- [ ] **Agency "X paid" notification.** After a traveller pays, the agency's
      bell shows *"X paid for <package>"* and their Bookings shows it paid.
- [ ] **Payment window lapses.** Force `payment_due_at` to the past in the DB (or
      wait) → **Pay is refused** and the seat is released.

## §14 — Safety (both directions)

- [ ] **Blocked person can't DM you and vice-versa** (confirm both directions —
      the block hides content and gates DMs each way).

## §15 — UI polish (eyeball pass on a real screen)

Observed passing during the session, but worth a human eye at real resolution:

- [ ] No large plain-black page titles (plum gradient eyebrow/title style).
- [ ] Every dialog blurs the page behind it.
- [ ] Icons render as single glyphs everywhere (no doubled/garbled icons).
- [ ] Friendly empty states (People, Transactions, Reports, no-posts
      destination).
- [ ] Responsive: sidebar closable; nothing scrolls horizontally.
- [ ] Every list showing a person is clickable through to their profile.

---

## Known non-bugs (don't log these)

- Only **"Test payment"** at checkout — real gateways stay hidden until merchant
  credentials exist.
- **GIF/Music** show "not set up yet" until Giphy/Jamendo keys are added.
- **Video isn't transcoded** (no FFmpeg here); 50 MB cap.
- **No auto-renew** on subscriptions; charged per term.
- **"Following N" vs the connections dialog count** — followed *agencies* count
  in the total but aren't listed in the people-only "Your circle" dialog. By
  design.
- A **pending** package booking appears to hold its seat before payment — please
  confirm that's the intended behaviour (it wasn't clearly wrong, so it was left
  alone).

## Leftover QA test data (from the automated session)

Harmless, all clearly labelled — clean up whenever:
- Package **"QA Test Package — Skardu 5-Day"** (Hunza Explorers) with one paid +
  one failed transaction from test1.
- Trip **"QA Public Instant-Join Trip"** (Attabad Lake) that test2 joined.
- A community post + comment authored by test2.
- An extra Premium subscription term on Hunza Explorers (now runs to 23 Sep).
- test1 follows Hunza Explorers; test1's bio + privacy ("People I follow") edited.
