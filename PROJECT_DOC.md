# Store Management System — Project Documentation

**Status:** design complete, no open questions. Ready to build — nothing has been coded yet.

> **How to use this file:** upload or paste it at the start of every new chat about this project. It contains every decision made, so no context is lost between sessions. Update the Task Log (Section 12) at the end of each session.

> **Soran Panel has its own file.** `PANEL_DOC.md` governs the tool Soran runs to manage the shops he has sold this system to — customers, licences, storage limits, health. It is a separate application with its own database, built in its own sessions. This file stays the authority on the shop system itself; where the two touch, this one wins.

---

## 1. Instructions for Claude — read first, every session

- This is a **PHP/Laravel inventory and store management system** for a real electronics shop in Iraq.
- Follow the tech stack, schema, and rules below exactly. Do not change framework, folder structure, or naming mid-project.
- Check the **Task Log (Section 12)** before writing code — see what exists, what's next.
- Give **complete, copy-paste-ready code** with file paths labelled (`// File: app/Models/Product.php`).
- **Three rules that govern everything — never write logic that violates them:**
  1. **FIFO costing (Section 5).** Every stock-in creates a batch; every stock-out consumes the oldest batch first and records which batch it came from.
  2. **Batch cost = the unit price typed by the user (Section 6).** Discounts never change it.
  3. **Locks are computed live, never stored (Section 8).**
- **Branches: one per chat.** This chat pushes only to the branch named at the
  start of the session, and **Soran Panel work goes on its own branch**. Two
  sessions sharing a branch has already cost a day: both edited
  `app/Models/Setting.php` on the same afternoon, git merged them without
  raising a conflict, and the result was a `catch` with no `try` — artisan
  would not start and `composer install` could not finish. It was then merged
  to main and reverted, and the revert deleted four files on the next merge
  **with no conflict raised at all**. Separate branches turn that into two
  clean pull requests instead.
- **After merging anything, run the whole suite before pushing.** A clean merge
  is not a working merge; git reported success on a file that no longer
  parsed.
- **CI now runs the whole suite against MariaDB 10.11** as well as SQLite, so
  the blind spot below is covered automatically on every pull request. Run it
  by hand here too when touching raw SQL — CI does not fire on a direct push to
  a branch, and a ten-minute check beats a red shop. This has cost two
  outages, both with a fully green SQLite suite: `as lines` (LINES is reserved in
  MariaDB, ordinary in SQLite) and `quantity * unit_cost` (`unit_cost` is an
  UNSIGNED BIGINT, and MySQL promotes a signed-by-unsigned product to unsigned,
  so a negative quantity wraps and raises **1690 BIGINT UNSIGNED value is out of
  range** — SQLite has no unsigned types and cannot notice). Installing MariaDB,
  migrating, trading against it and driving the real pages takes about ten
  minutes; both faults reproduce in the first one. **Remove MariaDB afterwards**
  — it puts `mysqldump` on PATH, and two `BackupTest` cases exist to test the
  absence of it.
- **Never write `quantity * unit_cost` by hand.** Use `StockMovement::VALUE`,
  `StockBatch::VALUE` or `StockBatch::PAID`, which carry the signed cast.
  `UnsignedCostTest` tokenises `app/` and fails on any raw string that
  multiplies `unit_cost` without it. A rule that covers only the multiplications
  somebody remembered is a rule nobody can check.
- **`npm run build` is never run on the server, and never asked of Soran.**
  His hosting is shared cPanel: no terminal, no Node. The compiled assets are
  committed (`public/build` is deliberately not gitignored), so `git pull`
  carries them and a deploy is `pull` + `php artisan migrate` per shop, or one
  `shop:update` per shop from the panel. **The obligation is the other way
  round:** whoever changes anything under `resources/` runs `npm run build`
  here and commits the result *in the same commit*, and `AssetBuildTest` fails
  if they forget. Task-log rows written before 2026-09-08 say "needs
  `npm run build` on deploy" — that was true then and is not true now; several
  of them survived long enough for Soran to try to follow one.
- **A server that had `public/build` before 7eb22d0 must clear it once.** That
  commit stopped ignoring the folder, so git now owns 36 files at paths the
  server already had as *untracked*. Git refuses to merge over untracked files
  — `error: The following untracked working tree files would be overwritten by
  merge` — and the panel reports it as "changes here that are not committed",
  which is true but does not name the folder. One-time cure, on the shared
  codebase only: move `public/build` aside, pull, and the pull brings a fresh
  one. Soran hit this and the pull silently did nothing for a day.
- **A pull does not bring `vendor/`.** It is gitignored, so a release that adds
  a PHP package leaves the server running source that references a class it has
  not got — and the symptom is a 500 on exactly the screens that use it, with
  everything else healthy and nothing in Laravel's log. **`composer install` is
  part of every deploy that changes `composer.lock`.** `shop:doctor` reports
  whether it is overdue; it took days to find because every other signal was
  green.
- **A test must not depend on what happens to be installed.** Two `BackupTest`
  cases asked for `mysqldump` and `mysql` by name, so they passed only on
  machines without the MySQL client — green in this container, red on every
  GitHub runner, where it ships with the image. CI had been red for weeks and
  looked like the code was broken. Tool-lookup tests now use a name that cannot
  exist (`no-such-tool-<random>`), and the suite is proved both ways: with the
  client on PATH and without.
- If a decision changes, **update this file** — don't just say it in chat.
- **A new session starts ready — Soran, 2026-10-19: *"Can add to project to work
  easily"*.** `CLAUDE.md` loads by itself in every Claude Code session and points
  here; it holds only what is about *working* on the code — the commands, the
  push rule, the traps — so this file stays the one place for decisions. A
  `SessionStart` hook (`.claude/hooks/session-start.sh`) readies a cloud
  container: `composer install`, `.env` with a key, a migrated SQLite database,
  `npm install`. Without the key every test that encrypts fails with *"No
  application encryption key has been specified"* — `phpunit.xml` sets none.
  ⚠️ **It never runs `npm run build`** (that would rewrite committed
  `public/build` on every start) **and never installs MariaDB** (see the
  `BackupTest` note above). First run in a bare container ~9 minutes, almost all
  of it Composer; every later start, from the cached container, ~3 seconds.
- ⚠️ **`package.json` has a `name` for a reason.** Without one npm names the
  package after the *folder*, and folders differ by machine — so every fresh
  container rewrote `package-lock.json` and left a diff waiting to be committed
  by accident. With the name, a plain `npm install` leaves the lock alone in any
  folder; that was checked in a folder named differently, not assumed.

---

## 2. Overview

**Roles:** two only.
- **Admin** — full access, always. Cannot be restricted.
- **User** — gets a default permission set on creation (login, sale, purchase, view products). The admin then adds or removes individual permissions per user.

**Currency:** Iraqi Dinar (IQD). Every money column is an **integer BIGINT**, never decimal — see Section 2b for what that integer counts and what happens the day the dinar loses three zeros. Displayed through `money()` as `250,000 IQD`.

**Languages:** English (default), Kurdish Sorani, Arabic, Persian. The last three are **RTL** — use Laravel localization (`lang/` files) plus Bootstrap 5's RTL build, switching text and direction together.

**Scope:** single shop, no branches. No expiry-date tracking.

---

## 2b. What the stored integer counts

Every money value in this system is one integer, and that is not negotiable: Section 5's FIFO engine needs a batch cost that is an exact whole number multiplying cleanly by a quantity, because Section 7 promises a return reverses COGS **to the dinar**. Decimal columns, a currency column, per-document rates and revaluation are all out of scope, and Section 6b says so again for the USD helper.

What *is* configurable is one question the system used to answer by assumption: **what does the integer count?** The answer is the base currency's `decimals`, on its row in `currencies`.

| IQD `decimals` | the integer counts | `250000` reads | `15500` reads |
|---|---|---|---|
| `0` *(today)* | whole dinars | `250,000` | `15,500` |
| `3` | fils | `250` | `15.5` |

### The redenomination — and why there is no migration

Iraq's central bank has discussed cutting three zeros off the dinar. Soran described what that means for a shop (2026-09-12), in his own numbers:

```
250,000 IQD  →  250 IQD
    250 IQD  →  250 fils
 15,500 IQD  →  15.5 IQD
```

Read those together and they say something useful: the new dinar is worth 1,000 old ones **and** is divided into 1,000 fils — so **one fils is worth exactly one old dinar**. An amount stored today as `250,000` is already the correct count of new fils. Not one row is migrated. The integer stops counting dinars and starts counting fils; only the reading of it changes.

> ⚠️ **This holds only while the two ratios match.** A redenomination of 1,000:1 into a dinar of 100 fils needs every stored amount divided by ten, and that is lossy for any figure not a multiple of ten — which Section 6b's fractional supplier prices can produce. That migration is not written until there is a published ratio to write it against.

### How a figure is written

- **Trailing zeros are trimmed.** `250,000` reads `250`, not `250.000`. `15,500` reads `15.5`. A price list where every figure carries three decimals it does not need is one nobody can scan down.
- **One number, never two.** `15.5`, never "15 dinars 500 fils".
- ⚠️ **The written line under an invoice total is the sole exception.** It exists so a digit cannot be altered with a pen, and *"fifteen point five dinars"* is not how a payable amount is ever set down — so `AmountInWords` spells both halves: *fifteen dinars and five hundred fils*, beside a figure reading 15.5.
- **Quantities are not money.** `373 pcs` stays `373 pcs`. Only amounts divide.
- **A chart axis counts what the tile beside it counts.** 90,920,109 fils is 90,920 dinars, so the axis reads `90.9 k` — reading the stored count would put `90.9 M` beside a tile saying 90,920.

### The currency list — Soran, 2026-09-13

> *"can type usd or another currency and system automatically convert to base system currency… should show all prices as selected currency"*

A `currencies` table — `code`, `name`, `symbol`, `decimals`, `rate`, `is_active` — and a `currency_base` setting naming which row the books are kept in. **A currency is a lens, not a second set of books.** A screen set to USD draws its figures in dollars and expects dollars in its boxes; what it saves is base-currency integers, the same ones it would have saved had they been typed in dinars.

Nothing foreign is ever stored, which is exactly why there is **no exchange gain or loss to account for**: you never owe dollars, you owe what the dinars came to. ⚠️ **Reversed for purchases, 2026-11-02** — a purchase written in dollars is owed in dollars; see *A dollar purchase is owed in dollars* at the end of Section 6b. Sales are unchanged. Section 6b's rule survives intact — no currency column on money fields, no dual-currency balances, no historical rate lookup. This widens its calculator; it does not break its rule.

`rate` is how many base **minor** units one **major** unit of that currency is worth, × `Money::RATE_SCALE` (1,000). `1 USD = 1,320 IQD` is `1_320_000`. An integer, because Section 6 allows no decimal columns; scaled by a thousand so 1,320.125 survives and small enough that the largest amount this system can hold still converts inside a 64-bit integer. The base currency's own rate is `10^decimals × 1000`, which is what lets one formula serve every currency including the base.

Decided with Soran, 2026-09-13:

- **A printed document shows both** — the amount owed in the base currency, and beneath it the foreign figure with the rate that produced it. The rate is frozen onto the document so a reprint is identical forever; without that, the same sale prints $500 in March and $488.89 in April.
- **The lens is picked per screen and remembered per person** — the same shape as language and theme, which are already per user.
- **Every money screen except the till.** You buy in dollars; you sell across a counter for cash in dinars, and that counter is the one place a wrong number costs money in the same minute.

> ⚠️ **The untouched-field rule.** Rounding does not survive a round trip: 10,000 dinars shown at 1,320 is $7.5757…, written `$7.58`, which converts back to **10,006**. A screen that converts a field nobody edited rewrites it — and editing one line of a ten-line purchase would silently move the other nine, each still looking plausible. So every money field carries its original stored value, and **only a field somebody actually typed into is converted back**. The first test written for the lens is: open a record in USD mode, change nothing, save, assert every stored figure is identical.

### Reading a list — Soran, 2026-09-14

Three things he pointed at on the Expenses list, each of which was on every screen like it:

- ⚠️ **A bare figure in a list that can be read in three currencies says nothing.** `946.97` is a dollar figure or a dinar one depending on a switch at the top of the page, and the reader scanning rows is not looking at the switch. Single-amount lists now carry the mark on the figure — `946.97 $`. The wide analytical tables in Reports do not: five money columns each repeating the same suffix is noise, and that page's banner already names the currency.
- ⚠️ **`dir="ltr"` on a `<td>` sets its ALIGNMENT as well as its direction**, so in Kurdish, Arabic or Persian a date column hugged the left edge while its own heading sat on the right. The answer is `<span class="app-code">` inside the cell — LTR within, one ordinary inline box without. Soran has pointed at this twice now, on two different screens, so `RtlAlignmentTest` checks all of `resources/views` rather than the screen in front of us. Printed sheets are exempt: they are laid out left-to-right as a whole.
- **The lens switcher stands in the actions bar** beside "New expense", so it is full height. A 31px switch next to a 38px button reads as a mistake.

### The row's buttons, second pass

**2026-09-12** they were 32 wide by 38 tall and being missed by a thumb; they became square and touch-sized. **2026-09-14** Soran asked for them to look better, and the size was not the problem — the weight was. Two boxed outlines per row, one of them red, on twenty rows is forty boxes and twenty red warnings on a list nobody opened to delete anything from.

So they go quiet until they are reached for: no border, no fill, the icon in secondary ink. Hover, focus and touch bring the box back, and the delete brings its red back with it — on the one row being pointed at rather than on all of them. ⚠️ The hit area does not change, and `:focus-visible` is styled explicitly, because a keyboard reader who cannot see a border has no idea where they are.

### Where it lives

`App\Support\Money` is the only place that knows the answer, on the server; `window.appMoney` in the layout head mirrors it for the four cart screens that add up a total between keystrokes.

> ⚠️ `window.appMoney` is inline in the head, **not** in `app.js`. `@vite` emits a deferred module, which runs after every inline script on the page — including a cart's, which draws its first total while parsing. A formatter in the bundle is undefined at the moment it is first needed.

> ⚠️ Both directions are integer arithmetic on strings. `(int) (15.5 * 1000)` is **15499** in PHP. A system that loses one unit per line loses it silently — every total still adds up, each is just a little wrong.

> ⚠️ Currencies are cached like settings are, but as **rows, never models**. A cache store that serialises hands an Eloquent object back as `__PHP_Incomplete_Class`, and every page that draws a figure dies with a TypeError — `LicenceTest` caught exactly that. The cached value's shape is also checked on read, because on the day this ships every shop's file cache still holds whatever the previous release wrote under that key.

### How a screen gets a lens

⚠️ **It asks. Nothing is global, and that is what enforces the till rule.** `money()`, `money_if()`, `cost_money()` and `money_short()` convert only when a screen hands them a currency, and the charts take it as a prop. A switcher in the topbar, or a `money()` that consulted the reader's preference by itself, would put the lens on the sale screen by accident — so the lens reaching a screen is always visible in that screen's own code, and greppable.

- `users.display_currency` — per person, like language and theme. Null means the shop's own.
- `User::lens()` returns null in three cases that must all read the same: nobody chose one, they chose the base, or **they chose a currency the shop has since switched off**. A rate nobody maintains any more is a rate that quietly goes wrong.
- `<x-currency-lens>` is the switcher — buttons, so it works with no JavaScript, and hidden entirely when the shop keeps only one currency.
- `<x-lens-note>` says what a converted figure is: today's rate applied to the books, an **estimate**, and not what was recorded. A dollar total without that sentence is a figure somebody quotes to a supplier.

**Screens with the lens:** every screen that says an amount — the dashboard, reports, both carts' surroundings, every list and every document page, and every entry form. **Screens that must never have it:** the sale screen and anything printed.

> ⚠️ **2026-09-19: the sale screen now has a currency of its own, and that is not this.** It carries a document currency and a frozen rate, like the purchase cart — see "What is not done yet" above. The READER'S lens still never reaches it, and `CurrencyReachTest` still enforces that.

⚠️ **`CurrencyReachTest` checks both halves of that sentence, because neither can be remembered.** The lens is opt-in per screen, which is what keeps it off the till and is also what lets a screen be silently left out — a figure in the wrong currency looks exactly like a figure. The test walks every Blade template, parses out every `money()` call, and fails with the filename when one is drawn without a currency on a screen that converts, or with one on a screen that must not. A new screen that prints money cannot quietly skip it.

Two screens print an amount and stay in the base currency on purpose, listed in that test: the held-carts list, shared with the till and holding carts put down before any currency was chosen; and the purchase cart, whose figures follow the **invoice** currency chosen on the document rather than the reader's own preference.

### The purchase cart — one currency for the whole document

> *"in same purchase have one type currency for all lines, not one usd and one dinar…. just have invoice currency combo to select and input rate change directly in purchase"* — Soran, 2026-09-13

⚠️ **This was built wrong once, and the wrong version is instructive.** §6b's helper was generalised as it stood: a rate box, plus a *per-line* IQD/USD toggle widened to the currency list. Two things were wrong with it, and both were already answered above — *"should show all prices as selected currency"*.

1. **A line is not where a currency is chosen.** A supplier invoices in one currency. A row that could differ from the row above it is a way to get an invoice wrong, not a feature.
2. **Choosing a currency did not change the screen.** Prices, totals and the discount stayed in dinars while one box took dollars, so picking USD told the shopkeeper nothing about what he was buying.

**How it works now.** One `Invoice currency` combo and one rate box, both on the purchase itself. The currency governs the whole screen — every price box, the line totals, the subtotal, the invoice discount, what was paid, the grand total. Change it and every figure is redrawn in it; nothing about what the invoice is worth moves.

- ⚠️ **Only base-currency integers are stored, exactly as before.** Every visible box is unnamed and has a **hidden field beside it holding the base figure the form actually posts** — `unit_price` per line, `discount_amount`, `amount_paid`. The visible box is the screen's business; the hidden one is the books'.
- **Under each price sits what it will cost the books** (`= 15,500 IQD`), and under the grand total the same. A dollar figure with no dinars beside it is a figure nobody can reconcile against the paperwork.
- ⚠️ **The untouched-field rule, on the cart.** A line carries `typed` — the figure somebody actually put in the box, or **null**. A line with `typed` follows the rate: correct 1,550 to 1,600 and $10 becomes 16,000. A line without it keeps its base price and is merely redrawn: 5,000 dinars shown as $3.23 at 1,550 stays **5,000**, not the 5,168 that reading $3.23 back would give. The discount and the paid box work the same way, through `moneyBox()`.
- **Paying in full pays the exact base figure** the screen worked out, never a converted one — otherwise "Full" leaves six dinars outstanding.
- **`exchange_rate` stays a WHOLE number of base units per one foreign unit.** The `currencies` table carries 1,320.125 for reading; this box cannot, because widening the column would change the meaning of every rate already recorded. It opens at the shop's saved rate and warns at ±10%, as it always did.
- **An invoice in the base currency records no rate at all.** The box is not merely hidden — the input is disabled, so it posts nothing.
- **The screen opens on whatever the shop invoiced in last**, so a shop that only ever buys in dollars sees the screen it always saw.
- ⚠️ **`entered_amount` is scaled by that currency's own minor units, not by a hundred.** A yen has no decimals: ¥500 stored as 500 and divided by a hundred comes back into the box as ¥5, and a shopkeeper correcting it to 500 pays a hundred times over. `Currency::asTyped()` is the one place that division happens; `PurchaseItem::typedIn()` / `typedAmount()` are what the document and the edit screen read.
- **`entered_currency` is a `string(8)` with no foreign key.** A currency the shop later deletes must not take an old purchase's record of what it was invoiced in with it. Switching one off in Settings stops *new* documents naming it and never makes an old one unsaveable.

### Every entry screen, and the one bug the sweep found

> *"any screen read or write need this currency system add to it"* — Soran, 2026-09-13

Done: expenses, the purchase cart, **payments**, **product prices** (purchase, sale and opening cost), **stock adjustments**, **both return screens**, **second-hand**, **services**. Each is the same three changes — `<x-money-input>` in the form, `App\Rules\Amount` in the validation, `MoneyInput::fromRequest` in the controller — plus the untouched-field rule wired to the record being edited.

⚠️ **`EntryLensTest` is mostly one test written five times, and that is deliberate.** Every screen wires `MoneyInput::fromRequest` itself and every one can forget to pass the record it is editing. Forgetting costs a few units per save, silently, on a figure nobody typed: a batch cost FIFO will draw from for months, a payment that reverses and re-posts a ledger row, a product price on every future sale. Each screen's version of that test is sabotage-verified against its own controller.

⚠️ **A reader whose cost is masked needs the companion field too.** They are shown `*****` instead of a price box, so nothing is posted and `ProductRequest::prepareForValidation` puts the stored figure back. Under a dollar lens that is a dinar count arriving in a request the screen reads as dollars — without `purchase_price_shown` merged beside it, saving would multiply the cost by the rate.

#### ⚠️ The separator bug — every money box was empty above 999

`Money::format()` writes `1,250,000`, and setting a value with a thousands separator on `<input type="number">` leaves the box **empty**. No error, nothing in the console, nothing in the log. Every money box on every screen holding an amount of a thousand or more opened blank, and the companion field the untouched-field rule compares against was blank with it.

So there are now two writings and they are not interchangeable: **`format()` reads, `plain()` is typed.** `MoneyInput::unchanged()` strips separators before comparing, so a box drawn by one and checked against the other still counts as untouched. `MoneyEntryTest` asserts no `<input type="number">` on a page ever carries a separator, and neither does any `data-` attribute a modal fills its boxes from.

### Printing both figures — decision 1c

A purchase written in a foreign currency prints the base figure, the foreign figure, and the rate that produced it: *"At the rate on this document, 1 TRY = 40"*. Per line it also prints what the supplier's own paperwork said, as it was typed.

⚠️ **The rate comes off the DOCUMENT, never from the currencies table.** `Purchase::asWritten()` divides by `purchases.exchange_rate`. The table moves every week; a piece of paper does not. Reading the live rate would print one figure in March and a different one in April for the same invoice, and the second would be handed to a supplier as if it were the first. The test sets up a purchase, moves the currency's rate afterwards, and asserts the printout is unchanged.

Printed documents take no lens, ever. The reader of a printed invoice never chose a preference and cannot see one.

### The three controls that can change what a stored figure MEANS

The Currencies screen offers them; each is guarded differently, and the guards are the design.

**`decimals` — what the integer counts.** Editable, including on the base, where changing 0 to 3 *is* the redenomination above. No row moves and nothing is written: the stored integer stops counting dinars and starts counting fils, and only the reading of it changes. Which is exactly why it is safe to offer — set it back and every screen reads as it did. The base's `rate` follows the decimals it was just given, never the ones the row is still holding.

⚠️ **Which currency is the base.** Every stored integer counts base-currency minor units, so pointing `currency_base` at the dollar does not convert 250,000 recorded dinars — it **reinterprets** them as $250,000, on every document at once. Nothing is written, so it is reversible; but a shopkeeper acts on the reading, so once documents exist **the code has to be typed**.

> **This was a flat refusal until 2026-09-14, and that was the wrong guard.** See "How the books moved by themselves" below. The block did not stop the base moving; it only stopped Soran putting it back. A guard that blocks the cure but not the disease is worse than none.

**Moving to a genuinely different currency switches every other currency off.** Each rate was quoted against the *old* base — 1,550 of a dinar per dollar is not 1,550 of a pound per dollar — so they mean nothing the moment the books move. Switched off rather than converted, because a rate worked out from another rate carries its rounding and nobody would know to check it.

⚠️ **Unless it is the same money under another name.** A currency whose rate says *one of me is one base unit* **is** the base, spelled differently — which is exactly the shop whose setting names a row nobody ever created. Nothing about what a base unit is worth has moved, so every other rate stays true and stays on.

> **Converting an existing shop's books is still not built.** It would mean rewriting 23 money columns across 15 tables, rounding every row, and it is not undoable. If a shop ever genuinely needs it, it is a command with a backup step, not a button.

### ⚠️ How the books moved by themselves — 2026-09-14

Soran's shop woke up keeping its books in **pounds**. Nobody chose that.

`Money::base()` read `settings.currency_base` and, when that code had no row behind it, fell back to **`reset($all)` — whichever currency sorted first**. He had deleted the seeded `IQD` row and made his own `IRQ`, so the setting pointed at nothing. First-by-code was `IRQ`: right, by luck, for as long as it lasted. Then he added **GBP**, which sorts before IRQ, and every figure in the shop began reading at two decimal places as pounds.

The dashboard read **`139,528.64 IQD`** — a pound figure wearing a dinar label, because `money()` also wrote the literal `IQD` after every unlensed figure instead of asking the base what it is called.

Two one-line causes, both fixed:

- **`currency_base` is now the only thing that decides the base.** A code with no row is a broken setting, answered with what the books were actually written at (`currency_minor_per_major`), never with a currency the shop merely happens to keep. Adding a currency can no longer take the books.
- **A figure is labelled with the base's own `mark()`**, so a shop keeping pounds reads `£` and one keeping dinars reads what it set.

And the screen now **says** when the setting names a currency that is not on the list, with the decimal places it is falling back to — because a shop cannot fix a problem nothing tells it about.

**Deleting one.** Only when nothing points at it: not the base, no purchase line naming it, nobody reading in it. A purchase records the code it was invoiced in, and a code with no row behind it prints as a blank on the invoice that needs it most. Anything still in use is switched off instead, which is what `is_active` has always been for. The button is disabled with the reason on the row — *"2 purchase lines were typed in USD, and their documents still name it"* — rather than hidden.

### What is not done yet

~~Sales carry no `exchange_rate` column, so a sale cannot be written in a foreign currency and its printout has one figure. That follows from decision 3b — you sell across a counter in dinars — and is not an omission.~~

⚠️ **Reversed — Soran, 2026-09-19:** *"if currency on usd change sale page to usd, but in sale page have combo to change again and input to rate"*. He sells phones priced in dollars, so it was an omission after all. `sales.exchange_rate` and `sale_items.entered_currency` / `entered_amount` now exist and mean exactly what their purchase-side namesakes mean.

- The sale screen opens in whatever **Settings → "Purchases are written in"** says — one answer for the shop rather than two that can disagree — with its own combo and rate box to overrule it for the receipt in hand.
- **Only base-currency integers are stored, unchanged.** `unit_price`, `total_amount` and `grand_total` are dinars exactly as before, so FIFO, the ledger, every balance and every report are untouched. The two `entered_*` columns are a record of what somebody typed.
- The **untouched-field rule** applies here as on the purchase cart: a line typed in dollars follows the rate; a line still holding its base price is merely redrawn in dollars and keeps its figure. Measured in a browser: 9,000 IQD redrawn at 1,550 shows $5.81 and still posts 9,000; typing $120 posts 186,000; moving the rate to 1,500 takes that line to 180,000.
- ⚠️ **A receipt prints in ONE currency** — Soran: *"if system on dinar all receipts show on dinar and same for other currencies"*. This is where it parts company with the purchase document, which prints both figures and the rate (decision 1c): a supplier invoice is reconciled against paperwork in two currencies, a customer receipt is handed across a counter and has to say one number. The rate still comes off the document, never today's table.

**The till rule is unchanged, and the distinction is the whole of it.** The READER'S lens still never reaches the sale screen — `CurrencyReachTest` still lists `sales/create` under NEVER. A lens converts a stored figure at today's rate for reading; a document currency writes the sale at a rate frozen onto that receipt. Two different things, and only the second one is new.

---

## 3. Tech Stack

| Layer | Choice |
|---|---|
| Framework | **Laravel** (latest stable) |
| Database | **MySQL** / MariaDB |
| Frontend | **Blade + Bootstrap 5** (RTL build for Sorani/Arabic/Persian) |
| Auth | **Laravel Breeze** |
| Invoices | **Browser print page** — a Blade view styled for printing. No PDF library. |
| Local env | XAMPP / Laragon / Laravel Sail |

Structure is Laravel default: `app/Models`, `app/Http/Controllers`, `app/Http/Requests`, `database/migrations`, `resources/views/<module>/`, `routes/web.php`.

**Conventions:** PascalCase models · camelCase methods · snake_case tables/columns · one controller per module (`ProductController`) · Eloquent over raw SQL · Form Requests for validation.

---

## 4. Database Schema

### Master data

**users** — id, name, email, password, role (**admin** / **user**), is_active, **language**, **theme** (light/dark/auto), **items_per_page**, timestamps
> `admin` always has everything — permission checks short-circuit to true and the UI hides the permission editor.
> `user` starts from a default set and is then customised per user via `user_permissions`.

**permissions** — id, key (e.g. `sales.create`, `purchases.edit`, `reports.view`), group (module name), label, timestamps
> Seeded once, not user-editable.

**user_permissions** — id, user_id, permission_id, timestamps · **unique (user_id, permission_id)**
> The real permission list for `user`-role accounts. Creating a user seeds the defaults below; the admin then **adds or removes individual permissions** freely.
> **Default set for a new user:** `auth.login`, `sales.create`, `sales.view`, `purchases.create`, `purchases.view`, `products.view`, `customers.view`, `suppliers.view`.
> Never consulted for `admin` accounts.

**categories** — id, name, parent_id (nullable — allows sub-categories), timestamps
> **One category per product.** A category has many products; a product has one `category_id`. No pivot table.
> This still supports both features you wanted: filtering by *several* categories at once is `WHERE category_id IN (...)`, and bulk-assigning selected products to a category is a bulk `UPDATE` of `category_id`.

**products** — id, name, **sku** (unique), **barcode** (unique, nullable), **category_id** (FK), unit, purchase_price, sale_price, quantity, reorder_level, is_active, timestamps
> `purchase_price` / `sale_price` are only **default suggestions for the cart**.

**About `products.quantity` — it is a cache, not the truth.**
The real stock is `SUM(stock_batches.quantity_remaining)`. The column exists only so product lists and the dashboard load fast without summing batches every time.
- **Recalculate it inside the same transaction** as every stock movement — purchase, sale, either return, adjustment. Never in a separate query afterwards, or a crash between the two leaves it wrong.
- Always write it as `SUM(quantity_remaining)`, never as `quantity + n` / `quantity − n`. Incremental maths compounds any error permanently; a recomputed sum is self-correcting.
- Provide an admin **"Recheck stock"** action that compares every product's cached value against its batch sum and lists mismatches. If they ever differ, the batches win.

**SKU rules:**
- If the product has a manufacturer code, Soran types it — e.g. Flash Teamgroup 32GB 3.2 → **`C175`**.
- If it has none, the system **auto-generates** `SS` + next number → **`SS65`** ("Soran Store 65").
- Auto-generated numbers come from a counter, never from `MAX(id)` — deleting a product must not let a code be reused.
- Both kinds live in the same `sku` column, unique across all products.

**Barcode rules:**
- If the product has a printed barcode, scan or type it.
- If not, auto-generate one so every product is scannable at the till.
- Use **EAN-13** with a valid check digit, in an internal-use prefix (e.g. `200`–`299`), so it never collides with a real manufacturer barcode.
- Scanning in the sale/purchase cart searches `barcode` first, then `sku`, then name.

**suppliers** — id, name, phone, address, balance, timestamps
> `balance` positive = the shop owes the supplier. ~~Negative is NOT allowed~~ — **reversed 2026-12-18**: negative means the supplier is holding the shop's money, and it is never floored. See "Money the supplier keeps" in Section 7.
> If a return exceeds what you still owe (e.g. the purchase was already paid), the balance clears to zero and the remainder is **cash received back from the supplier** — a `payments` row with `direction = in` against the purchase return. This answers old open question 2. *(Since 2026-12-18 the return screen asks instead: cash back, or the supplier keeps it as credit — Section 7.)*

**customers** — id, name, phone, address, balance, **is_system**, **type** (`normal` / `government` — Soran, 2026-10-20, Section 9), timestamps
> `balance` positive = the customer owes the shop. **Negative is NOT allowed** — it floors at zero. See "Refunds" in Section 7.
> **Cash Customer:** seed one row with `is_system = true`, named "Cash Customer". It is the default on the sale form for walk-in buyers, cannot be deleted or renamed, and must always be paid in full (no loan). `sales.customer_id` stays a required FK — walk-ins point here.

### Purchases

**purchases** — id, **document_no** (`PUR-…`), supplier_id, user_id, supplier_invoice_no, total_amount, **discount_amount** (SIGNED), grand_total, **status** (`active` / `partly_returned` / `returned`), purchase_date, timestamps
> `grand_total = total_amount − discount_amount`. Signed because a supplier may round **up** (one real invoice rounds 366,902.50 to 367,000 — that's a negative discount of 97.50).
> The discount **never** touches item prices or batch costs.

**purchase_items** — id, purchase_id, product_id, quantity, unit_price, **quantity_returned**, timestamps
> The same product may appear on two lines at two different prices — supported, **never merged**. Each line becomes its own `stock_batches` row, which is exactly how FIFO keeps two costs for one product straight.

### Sales

**sales** — id, **document_no** (`INV-…`), customer_id, user_id, total_amount, **status**, sale_date, timestamps
> **Sales have no discount field.** Price is controlled per line instead — default or manual.
> **`status`** is derived, never typed: `active` · `partly_returned` · `returned` (everything came back).

**How status is set:** after any sale return, recompute from the lines —
```
all lines fully returned   → returned
some quantity returned     → partly_returned
none                       → active
```
Recalculate inside the same transaction as the return, and again if a return is deleted (a sale can go back from `returned` to `partly_returned`). The sale row itself is **never voided or deleted** — the sale happened, the return happened, and both stay visible. `status` only makes the history list readable at a glance.

`purchases` carries the same `status` column, driven by purchase returns.

**sale_items** — id, sale_id, product_id, quantity, unit_price, **quantity_returned**, timestamps
> The same product may appear on two lines at two different prices — supported, **never merged**. Same rule as `purchase_items`.

### FIFO engine — the core of the system

**stock_batches** — one layer of stock at one cost
- id, product_id, **source_type** (`purchase` / `adjustment`), **source_id**, purchase_item_id (**nullable**), **unit_cost**, quantity_in, **quantity_remaining**, received_at, **sequence**, timestamps
- `source_type` / `source_id` — every batch is traceable to where it came from. A purchase line, or an `in` stock adjustment. Never both, never neither.
- `purchase_item_id` is null for adjustment batches; it exists as a direct link because purchase returns look up the batch by purchase line.
- `unit_cost` = exactly the price typed on that purchase line.
- `sequence` = line order within the purchase. Needed because the same product can appear twice in one purchase at two costs, sharing a timestamp — without it FIFO order is undefined.

**stock_movements** — the complete audit of every unit in and out
- id, product_id, stock_batch_id, reference_type (**purchase** / sale / sale_return / purchase_return / adjustment), reference_id, **reference_item_id** (nullable), **reverses_movement_id** (nullable, FK to `stock_movements`), quantity (+in / −out), **unit_cost** (copied from the batch), **occurred_at**, **sequence**, user_id, timestamps

- ⚠️ Order FIFO by `received_at, sequence` — **never by `id`**.
- ⚠️ **`reference_item_id` is required for sales and both return types.** It points at the `sale_item` / `purchase_item` row, not just the parent document.
  **Why it matters:** one sale can list the same product on two lines at two prices, and both may draw from the same batch. Returning 2 units of line 2 must restore exactly what line 2 consumed. Without this column the system cannot tell the two lines apart, and per-line returns (Section 7) are impossible.
- **A purchase also writes movements** (`reference_type = 'purchase'`, quantity positive). Creating the batch is not enough — with purchase rows present, `stock_movements` alone reconstructs the full history of a product, and `SUM(quantity)` per product must equal current stock. That is the check that proves the books are intact.
- ⚠️ **`reverses_movement_id`** — every return movement points at the exact sale movement it undoes. See "Returning across batches" below; without it, repeated partial returns silently corrupt the cost layers.

### Returns

**sale_returns** — id, **document_no** (`SRT-…`), sale_id, customer_id, user_id, total_amount, return_date, reason, timestamps
> `customer_id` is copied from the sale for fast reporting. **The sale is the source of truth** — never let them diverge; set it once on creation and never edit it independently.
**sale_return_items** — id, sale_return_id, **sale_item_id (REQUIRED)**, product_id, quantity, unit_price, timestamps

**purchase_returns** — id, **document_no** (`PRT-…`), purchase_id, supplier_id, user_id, total_amount, return_date, reason, timestamps
> `supplier_id` copied from the purchase — same rule as above.
**purchase_return_items** — id, purchase_return_id, **purchase_item_id (REQUIRED)**, product_id, quantity, unit_price, **discount_share** (defaults to **0** — optional, see Section 7), timestamps

> Returns reference the **line**, not the product — the same product on two lines at two prices refunds differently.

### Money

**payments** — id, document_no, payable_type (sale/purchase/sale_return/purchase_return), payable_id, amount (always positive), **direction** (in/out), payment_method (cash / bank / transfer), paid_at, user_id, notes, timestamps
> Polymorphic. Many payments per document. Amount due = `grand_total − SUM(amount WHERE direction = 'in')`.
> `direction = out` is money leaving the till — a cash refund to a customer, or paying a supplier.

**account_transactions** — the customer/supplier ledger
- id, accountable_type (customer/supplier), accountable_id, type (sale / purchase / payment / refund / return / opening_balance), reference_type, reference_id, amount, **balance_after**, user_id, notes, timestamps
> This is the truth; `customers.balance` / `suppliers.balance` are caches of the latest `balance_after`. Provide an admin "recalculate balances" action.

**expense_categories** — id, name, is_active, timestamps
> A managed list, not free text, so the expense report groups cleanly. Seed with: Rent · Utilities · Salaries · Transport · Maintenance · Supplies · Government fees · Other.
> Admin can add or deactivate categories. **Deactivating hides it from new entries but keeps old expenses intact** — never delete a category that has expenses against it.

**expenses** — id, **document_no** (`EXP-…`), title, **expense_category_id** (FK), amount, expense_date, user_id, notes, timestamps

### Stock adjustments

**stock_adjustments** — id, **document_no** (`ADJ-…`), product_id, user_id, direction (**in** / **out**), quantity, unit_cost (required for `in`, null for `out`), reason (damage / theft / miscount / correction / other), notes, adjusted_at, timestamps

- **`out`** — consumes batches FIFO, writing `stock_movements` rows with `reference_type = 'adjustment'`, so the value written off is the true FIFO cost. Blocked if stock is insufficient.
- **`in`** — creates a new `stock_batches` row at the entered `unit_cost`, with `source_type = 'adjustment'` and `purchase_item_id` null. FIFO needs a cost for every unit, so `unit_cost` cannot be blank.
- This is the **only** way to correct a locked document, so it must exist before go-live.
- Adjustments never touch supplier or customer balances — stock moves, money does not.

### Records

**activity_logs** — id, user_id, action (login/create/update/delete), module, record_id, description, **old_values** (JSON), ip_address, timestamps

**settings** — key/value, cached. Holds shop info, appearance/branding, `timezone`, `usd_rate`, `books_closed_before`, `low_stock_threshold`, `sku_prefix`, `date_format`. Full list in **Section 8c**.

---

## 5. FIFO Costing — the core rule

**When stock is sold, the units purchased first are consumed first, at that batch's cost.**

A single `quantity` column can't do this. Buy 10 @ 5,000 then 10 @ 6,000, sell 12 — the cost is 10×5,000 + 2×6,000 = **62,000**, not an average. The system must know which purchase each unit came from.

| Action | Effect |
|---|---|
| **Purchase** | Each line creates a `stock_batches` row: `quantity_in = quantity_remaining = qty`, `unit_cost` = typed price |
| **Sale** | Consume batches ordered by `received_at, sequence` ascending. Write one `stock_movements` row **per batch touched** — one sale line can span several batches. |
| **Sale return** | Units go back to the **batches they came from**, in **reverse order of consumption** (last taken, first returned) |
| **Purchase return** | Deduct from **that purchase's own batch**, not the oldest — you're returning those specific goods to that supplier |
| **Profit** | Revenue − FIFO cost from `stock_movements.unit_cost` − expenses |

### Returning across batches — the exact algorithm ⚠️

One sale line can draw from several batches. Returning part of that line must put each unit back in **the batch it actually came from**, and must never restore the same unit twice.

**Worked case.** Sale line consumed 3 from Batch 1 @ 200,000 and 2 from Batch 2 @ 210,000.

| Return | Goes back to | Because |
|---|---|---|
| 1st unit | Batch 2 | last consumed, first returned |
| 2nd unit | Batch 2 | Batch 2 gave 2, one still owed |
| 3rd unit | **Batch 1** | Batch 2 fully restored, move to the next |

Restoring the 3rd unit to Batch 2 instead would leave Batch 2 above its `quantity_in` and Batch 1 permanently short. Stock totals would still look correct, so nothing appears broken — but every later sale draws the wrong cost.

**Never recompute this by re-deriving "reverse order" from scratch**, because a second return has no way to know what the first one already gave back. Track it at the movement level instead.

```
// inside the transaction, batches already locked
movements = stock_movements
    .where(reference_type = 'sale')
    .where(reference_item_id = <the sale_item being returned>)
    .where(quantity < 0)
    .orderBy(sequence, DESC)        // last consumed first
    .lockForUpdate()

remaining = quantity_to_return

foreach (m in movements) {
    alreadyGivenBack = SUM(quantity) of movements where reverses_movement_id = m.id
    available        = abs(m.quantity) - alreadyGivenBack
    if (available == 0) continue

    take = min(available, remaining)

    batch(m.stock_batch_id).quantity_remaining += take

    create stock_movement(
        quantity             = +take,
        stock_batch_id       = m.stock_batch_id,
        unit_cost            = m.unit_cost,      // copied from the original movement
        reference_type       = 'sale_return',
        reference_item_id    = <sale_return_item id>,
        reverses_movement_id = m.id              // ← the link that makes it exact
    )

    remaining -= take
    if (remaining == 0) break
}

if (remaining > 0) → error: more returned than this line ever consumed
```

**Why this is exact:**
- `available` per movement is computed from what was actually given back, not re-derived — so the second, third, and fourth partial returns each pick up precisely where the last left off.
- `unit_cost` is copied from the **original movement**, guaranteeing the COGS reversal equals the COGS that was recorded, to the dinar.
- **Deleting a return** becomes trivial and safe: take its movements, subtract each from its batch, delete them. The `reverses_movement_id` links restore the earlier state exactly, with no recomputation.
- `sale_return_items` needs **no batch columns** — the movements carry all of it, and one source of truth cannot disagree with itself.

**Purchase returns are simpler:** one `purchase_item` maps to exactly one batch, so there is no ordering question. Deduct from that batch and write one movement.

**A batch that reaches 0 is not finished** — a return can refill it. Never treat empty batches as closed.

**Block overselling.** If stock is 8 and the sale asks for 12, refuse: *"Not enough stock: 8 available."* Negative stock has no batch to draw cost from and breaks FIFO permanently.

**Opening stock.** Products already in the shop need a starting batch — quantity plus its cost — entered when the product is created, or FIFO has no first layer.

### Complete foreign-key reference

Every relationship in one place. **`restrict`** means the parent cannot be deleted while children exist — the default for anything financial.

| Child table | Column | Parent | On delete |
|---|---|---|---|
| user_permissions | user_id | users | cascade |
| user_permissions | permission_id | permissions | cascade |
| categories | parent_id | categories *(self)* | restrict |
| products | category_id | categories | **restrict** |
| purchases | supplier_id | suppliers | **restrict** |
| purchases | user_id | users | restrict |
| purchase_items | purchase_id | purchases | cascade |
| purchase_items | product_id | products | **restrict** |
| sales | customer_id | customers | **restrict** |
| sales | user_id | users | restrict |
| sale_items | sale_id | sales | cascade |
| sale_items | product_id | products | **restrict** |
| stock_batches | product_id | products | **restrict** |
| stock_batches | purchase_item_id | purchase_items | cascade *(nullable)* |
| stock_movements | product_id | products | **restrict** |
| stock_movements | stock_batch_id | stock_batches | **restrict** |
| stock_movements | reverses_movement_id | stock_movements *(self)* | restrict *(nullable)* |
| sale_returns | sale_id | sales | **restrict** |
| sale_returns | customer_id | customers | restrict |
| sale_return_items | sale_return_id | sale_returns | cascade |
| sale_return_items | **sale_item_id** | sale_items | **restrict** |
| purchase_returns | purchase_id | purchases | **restrict** |
| purchase_returns | supplier_id | suppliers | restrict |
| purchase_return_items | purchase_return_id | purchase_returns | cascade |
| purchase_return_items | **purchase_item_id** | purchase_items | **restrict** |
| payments | user_id | users | restrict |
| expenses | expense_category_id | expense_categories | **restrict** |
| expenses | user_id | users | restrict |
| stock_adjustments | product_id | products | **restrict** |
| stock_adjustments | user_id | users | restrict |
| activity_logs | user_id | users | restrict |

**Polymorphic — no database FK, enforce in code:**
`payments.payable_type/payable_id` · `account_transactions.accountable_type/accountable_id` · `account_transactions.reference_type/reference_id` · `stock_movements.reference_type/reference_id/reference_item_id` · `stock_batches.source_type/source_id`

**Notes:**
- `cascade` is used only where the child has no meaning without the parent — deleting a purchase removes its lines. Everything else is `restrict`, because a product with stock history must never vanish.
- Products, customers, and suppliers with history are **deactivated** (`is_active = false`), never deleted. `restrict` enforces that.
- `users` is always `restrict` — a deleted employee would erase who made every document.
- With soft deletes, a "deleted" row still exists, so FKs stay valid. Only a **force delete** hits these rules.
- A force delete is reachable from one place: **Products → deleted list → "Delete permanently"**, admin only. It exists because a soft-deleted product keeps holding its SKU and its barcode, so a row typed in by mistake blocks those codes forever. It asks all seven `restrict` keys first and refuses in a sentence naming what it found — *"This product is on 2 sales and 1 purchase, so it cannot be destroyed"* — rather than letting the database answer with an integrity-constraint error. Counted with the query builder, not through relations: a foreign key does not know about soft deletes or the archived-period scope, and a check that asks a different question from the one MySQL is about to ask is worse than no check. A backup is taken first, outside the transaction. The product's own `activity_logs` rows go with it — `record_id` has no FK, so they would point at nothing — and one `purge` entry replaces them, naming who destroyed what.

---

### Concurrency — locking batches during consumption ⚠️

**The problem.** Two staff sell the same product at the same moment. Both read `quantity_remaining = 5`, both decide there is enough, both consume 4. Stock ends at −3, two sales claim the same units, and FIFO is corrupted with no way to tell which sale was wrong. Database transactions alone do **not** prevent this — the reads happen before either write.

**The second problem, found 2026-09-11 and worse because it is silent.** Locking is not enough on its own — every path has to take the same locks **in the same order**, or two of them hold one another's rows and the engine kills one to break the cycle. The batch rows were being locked three different ways in one file: a sale took them oldest-first, a return newest-first, and one path in whatever order the engine felt like. A sale and a return on the same product then deadlocked, and **no test could ever have found it**, because two *sales* cannot produce it: they serialise on the document counter long before they reach a batch. A sale and a return take different counter rows.

Racing six of them on MariaDB 10.11, three were killed. Ordering only the batch rows moved the cycle rather than closing it — the `products` row is a lock target too, written by `syncProductQuantity` and locked by every line insert's foreign key — so the claim covers both tables and happens at the **top** of the transaction, before anything is written.

**A deadlock corrupts nothing.** InnoDB rolls its victim back whole, which is exactly why this survived: stock, invoice numbers and balances all stayed correct and the suite stayed green. What a shopkeeper gets is a sale that fails with a 500, at random, only when the shop is busy.

So every service that touches stock calls `FifoService::claim()` first, which locks the products and then their batches, both ascending by id. See that method — it carries the measurements.

**The fix.** Lock the batch rows for the duration of the transaction:

```php
DB::transaction(function () use ($productId, $qtyNeeded) {
    $batches = StockBatch::where('product_id', $productId)
        ->where('quantity_remaining', '>', 0)
        ->orderBy('received_at')->orderBy('sequence')
        ->lockForUpdate()          // ← SELECT ... FOR UPDATE
        ->get();
    // re-check availability AFTER the lock, then consume
});
```

Rules:
- **Every FIFO read that leads to a write must use `lockForUpdate()`** — sales, returns, purchase returns, adjustments, and edits.
- **Re-check availability after acquiring the lock**, never before. A check outside the lock is worthless.
- Lock batches in a **consistent order** (`product_id`, then `received_at, sequence`). A sale touching two products must lock them in the same order every time, or two concurrent sales can deadlock.
- Keep transactions **short** — no HTTP calls, no file writes, no waiting on user input while holding locks.
- The same applies to the `document_counters` row (Section 7b) and to any balance update on `customers` / `suppliers`.

Two people using the till at once is normal in a shop, so this is not a rare edge case — it is the ordinary situation.

---

## 6. Pricing & Discounts

> **Batch cost = the unit price typed. Always. Nothing ever changes it.**

| | Purchase | Sale |
|---|---|---|
| Line price | typed manually | **default or manual** |
| Batch cost | = typed price | — |
| Whole-invoice discount | **one signed column** | **none** |

```
Purchase:  grand_total  = Σ(qty × unit_price) − discount_amount
Sale:      total_amount = Σ(qty × unit_price)
```

**Why the discount doesn't touch cost:** Soran should see the number he typed. A batch reading 200,000 when he typed 200,000 is trustworthy; one reading 199,270 is not. The trade-off is slightly conservative costs — understating margin, which is the safe direction to be wrong in.

**The discount isn't lost** — it appears on the profit report:
```
Discounts received = Σ purchase discounts − Σ purchase-return discount shares
```

**Fractional supplier prices:** one real invoice has 27,645 for 6 units = 4,607.50 each. Soran types the **line total** (27,645); the system derives a whole-dinar unit price and puts the remainder in the signed `discount_amount`. No decimal columns anywhere.

---

## 6b. USD Entry Helper (purchases)

> ⚠️ **Widened, 2026-09-13 — see §2b, "The purchase cart".** The choice is no longer IQD or USD but whichever currencies the shop keeps in Settings; it is made **once per invoice, never per line**; the whole screen is then drawn in it; and the amount typed is scaled by that currency's own decimals rather than by a hundred. Everything below still holds: the rate is per invoice, only base-currency integers are stored, and the rounding rule is unchanged. Read `USD` here as *the invoice currency*, and step 2 as one choice for the document rather than one per line.

Some suppliers quote in dollars. Soran types `$` and the system converts — but **only IQD is ever stored**. There is no dual-currency system, no currency column on money fields, no historical rate lookup. It is a calculator on the entry form.

### How it works

1. The purchase form has an **exchange rate** field, pre-filled from `settings.usd_rate`, editable per purchase (market rates move, and the rate you actually paid at is the one that matters).
2. On each cart line, Soran picks the input currency — **IQD** (default) or **USD**.
3. If USD, he types either the unit price or the line total in dollars. The system converts and shows the IQD result immediately, before adding to the cart.
4. What gets saved is **IQD only**.

```
unit_price (IQD) = round(usd_amount × exchange_rate)
```

### Rounding — do it once, on the unit price

Round the **unit price** to whole dinars first, then multiply by quantity. Never convert the line total and divide.

$8.50 × 1,320 = 11,220 → clean.
$8.33 × 1,320 = 10,995.6 → unit price **10,996**.

Because `unit_price` becomes the batch cost, it must be a whole dinar that multiplies cleanly by quantity. If Soran types a **line total** in USD instead, convert it, divide by quantity, round to a whole unit price, and put the small remainder in the purchase's signed `discount_amount` — the same mechanism already used for fractional supplier prices.

### Schema

- `settings.usd_rate` — the default rate
- `purchases.exchange_rate` — nullable; the rate used on this purchase, stored for reference
- `purchase_items.entered_currency` (IQD/USD) and `entered_amount` — nullable, **reference only**

> Keep `entered_amount` even though it isn't used in any calculation. When a supplier says *"you bought this at $8.50"*, that's the number you need to check against — the IQD figure alone won't answer it.

### Rules

- **The stored IQD value is final.** If the rate changes tomorrow, nothing recalculates. Batch cost, profit, and balances are all fixed in dinars at the moment of entry.
- **Balances are always IQD.** A supplier quoting in dollars is still owed a dinar amount.
- Show the conversion on screen before saving, so a wrong rate is caught at entry rather than discovered in a profit report weeks later.
- Optional but useful: warn if the entered rate differs from `settings.usd_rate` by more than ~10%, which usually means a typo.

**Not included:** the sale side. Customers are billed in dinars. The same helper could be added to the sale cart later if needed, with no schema change beyond mirroring the two reference columns.

---

### A dollar purchase is owed in dollars — Soran, 2026-11-02

*"INV currency rate need optimize, when i do purchase and USD save price at usd but rate save at payment, ex i have PUR-00059 Product A 4qty at 4$ total 16$ but i pay for this after 20days and curency are changed at this days"* — and, shown how it would work: *"نەخێر، من کڕینم کردوە هەمووی بە دۆلارە وە بەدۆلاریش لە سیستەم هەبێت، بەڵام کاتێک پارەدەدەم ئەوکات سیستەم دینار بەرامبەر دۆلار هەڵبگرێت"* (I bought it all in dollars, so it should be in dollars in the system too; but when I pay, then the system should keep the dinars against the dollars). Asked what becomes of the difference, and shown the answer below: *"بەڵێ، دروستی بکە"*. **Purchases only, for now.**

**What was wrong.** PUR-00059 at $16 and 1,460 was owed as 23,360 dinars. Paid twenty days later at 1,500, the $16 came to 24,000: the purchase read *640 overpaid*, the supplier's balance stopped at zero, and the 640 vanished from the books.

- **A purchase written in a foreign currency is owed in it.** `purchases.foreign_total` is its total in that currency, in its minor units, set whenever the purchase is saved: each line's typed price times its quantity — a line nobody typed counts at its base price over the document's rate, as the screen showed it — less the discount at the document's rate. Exact, because it is what the supplier's paper says, not dinars divided back.
- **Until it is paid** the purchase shows its dollars, and beside them the dinars at **today's** rate, marked an estimate. Nothing is saved as the rate moves.
- **A payment on it is typed in its currency, with the rate of the day it is paid** — filled in from the currencies page and changed if the money changer said otherwise. The payment keeps both: `foreign_amount`, `exchange_rate`, and `amount`, the dinars that left, as always.
- ⚠️ **The difference.** At the purchase's own rate a payment settles `foreign × purchase rate` dinars of it; whatever else it cost is `payments.rate_difference` — positive when the dollar rose and it cost more (a loss), negative when it fell (a gain). The supplier's account moves by the dinars settled, so it closes at exactly zero when the dollars are paid; the cash is what really left. **When the last dollar is paid, the purchase closes exactly in dinars too**: that payment settles whatever dinars remain, and its difference carries the rounding of the lines along with the rate.
- **The difference is one line on the profit report**, *Dollar rate difference*, in the period of the payment, beside expenses. Products keep the cost they were bought at (Section 1, rule 2): units already sold cannot have their profit changed afterwards, so the rate's cost is not added to theirs.
- **Paying in parts** works the same way: each payment, its own rate and its own difference; what is still owed stays in dollars.
- **More than is owed is refused**, in dollars: *$4.00 is left on PUR-00059*.
- **What is owed in dollars** is the dollar total, less what has been paid in dollars, less the dollars of anything sent back on a purchase return.
- **A purchase already saved** gets its `foreign_total` from its lines the same way, and the payments already made on it keep their dinars and settle at the purchase's own rate, with no difference — nothing written before this changes.
- A purchase in the base currency is untouched: no foreign total, no rate, no difference.

**Decided while building it (2026-11-02), each following from the above:**

- `purchases.foreign_currency` names the currency beside `foreign_total` — both or neither — so a list of purchases can say *$16.00* without reading every line.
- **The closing payment is the one whose dollars reach what is still owed.** A payment for less settles `dollars × the purchase's rate`, and never so much that the dinars run out while dollars are still owed.
- **A payment saved with the purchase itself** is at the purchase's own rate: no difference beyond the rounding of the lines. If it covers the whole dollar total, it is the closing payment.
- **On a dollar purchase a payment is money out.** Money back from the supplier goes through a purchase return; the payment screen offers only *Out* for one.
- **A returned line's dollars** come off in proportion: the dinars the return took off × `foreign_total` ÷ `grand_total`. A return of everything takes off every dollar, and nothing is left owing by a rounding.
- **Editing the purchase** keeps the rule edit already has in dinars: the new dollar total must still cover the dollars already paid.
- **Editing or deleting a payment** puts back the dinars it settled — not the dinars that left — and an edit settles again by the same rule.
- ⚠️ **The overpaid check** in *Check the data* counts what each payment settled. It also read a purchase's payments with the sale's direction — money in — so it could never flag a purchase at all; a purchase is settled by money out.

**Built 2026-11-02**: migration `000064` (the columns, and the backfill from each purchase's own lines); `Purchase::settle()` holds the rule, `Payment::SETTLED` the sum; the payment screen takes dollars and a rate and shows, as they are typed, the dinars that leave, what they settle and the difference; the purchase page and list say what is owed in dollars, with today's dinars beside it as an estimate; *Dollar rate difference* on the profit report, on screen and printed. `DollarPurchaseTest`, 33 tests, sixteen guards sabotaged and each caught; run on MariaDB as well. Driven in Chromium on a copy of PUR-00059: $16 at 1,500 → 24,000 out, 23,360 settled, 640 a loss, due $0, supplier at 0, and the profit report's net 640 lower on the day it was paid.

- ⚠️ **What hid it: the supplier's balance stops at zero.** Posting 24,000 against 23,360 left the supplier at 0 either way, so the 640 left no trace there. The tests that catch the ledger taking the cash rather than what was settled are the ones paid in parts, where the balance is not yet at zero.
- ⚠️ **Found on the way:** the payment edit page asked the party for `displayName()`, which only a customer has. Editing any payment to a supplier failed with an error page; it now shows the supplier's name.
- ⚠️ **A dollar payment moves the supplier's account to what the purchase still owes** — the purchase less what its payments settled — rather than by its own figure, the way an edited purchase is re-posted. Found while writing the line above: the balance stops at zero, so PUR-00059's old 24,000 only ever applied 23,360 against a supplier owed nothing else. Put back by its own figure, a correction would have left him owed 640 that nobody owes; owed on other purchases too, the 640 had come off one of them.
- **PUR-00059 itself, and every dollar purchase paid before this**, keeps its dinars and settles at the purchase's own rate: PUR-00059 reads *−0.44 $* (paid too much), one paid when the dollar was cheaper reads a few cents still owed, and *Check the data* lists the overpaid ones. Which dollars and which rate they really were is known only to Soran — 22,400 dinars is $16 at 1,400 or $15.34 at 1,460 — so each is put right by hand: open the payment, **Edit**, type the dollars and the rate it was paid at (*$16 at 1,500*). The supplier's account comes out right whichever way the old payment went in.

## 7. Returns

**Every return case is the same operation at a different scale.** Partial line, whole line, or whole sale — one form, one mechanism.

### The return screen

Lists every line with what's still returnable. Soran types quantities:

| Line | Sold | Already returned | Returnable | Return now | Refund |
|---|---|---|---|---|---|
| A | 3 | 0 | 3 | `[ 1 ]` | 260,000 |
| B | 2 | 0 | 2 | `[ 0 ]` | 0 |
| C | 1 | 0 | 1 | `[ 1 ]` | 45,000 |
| | | | | **Total** | **305,000** |

A **"return all"** button fills every box with the returnable quantity.

- *"I only want 2, not 3"* → type 1 on that line
- *"I don't want product C"* → type its full quantity
- *"Return everything"* → one click

### Rules

```
returnable = quantity − quantity_returned
```
Tracked **per line**, cumulatively. Multiple returns over time work naturally.

- **Never validate a sale return against stock on hand.** A returning customer is *adding* stock; the only limit is what they bought and haven't already returned.
- **Purchase returns are limited by the batch** — you can't send back goods you no longer hold.
- **Refund uses that line's unit price** — the same product on two lines refunds differently.
- **Returns are never blocked by the edit lock.** A return creates a new forward document; it doesn't rewrite history. Allowed any time the stock is there.

### ⚠️ What the document still owes, after part of it comes back

**Soran found this on INV-00027, 2026-09-14.** A 180,000 sale with 45,000 returned on one line. The customer's balance was right — the ledger had done its job — but the sale's own **Due still read 180,000**, and nothing on the page said otherwise. He was being shown a debt that no longer existed, on the screen a shopkeeper opens to find out what somebody owes.

The cause is that **a return is not a payment.** `amountDue()` was `total − amountPaid()`, and a refund settles against the party's *balance*, so the document it came off never heard about it. Both sale and purchase had the hole; both are fixed in `App\Models\Concerns\CreditedByReturns`.

```
still owed on this document = total − paid − credited by returns
```

⚠️ **`credited` is what was APPLIED, never the return's total**, and that distinction is the whole of it. A refund clears the debt first and hands the rest back in cash — and cash handed back never reduced a debt, because there was none left to reduce. Subtract the whole return and a fully-paid invoice reads as owing 45,000 back after the shop has already passed the notes across the counter.

`LedgerService::post` already records what it actually applied, precisely so "the ledger and the cached balance can never disagree", so this reads that rather than re-deriving it. Reading the ledger also makes a **deleted** return right for nothing: its reversal is another row there, and the two net to zero.

| this sale | paid | return | applied | cash back | Due |
|---|---|---|---|---|---|
| 180,000 | 0 | 45,000 | 45,000 | 0 | **135,000** |
| 180,000 | 100,000 | 45,000 | 45,000 | 0 | **35,000** |
| 180,000 | 160,000 | 45,000 | 20,000 | 25,000 | **0** |
| 180,000 | 180,000 | 45,000 | 0 | 45,000 | **0** |

And both screens now **say where the money went** — *"Taken off by returns −45,000"* on the document, *"Returned"* on the payment form. Without that line a reader sees a 180,000 total, nothing paid and 135,000 due: three true numbers that look like a mistake, which is exactly how this was found.

### Status after a return

A fully returned sale is **marked `returned`**, not voided or deleted. Both documents stay in the history, the money nets to zero, and the stock is fully restored. Sales and purchase history lists show a badge so a fully-returned document is obvious without opening it.

### Refunds — because customer balance cannot go negative

A refund first **clears what the customer owes**; anything left over is **paid back in cash**.

Customer owes 100,000 and returns goods worth 300,000:

| | |
|---|---|
| Applied to their balance | 100,000 → balance **0** |
| Paid back in cash | **200,000** |

The cash portion is recorded as money **leaving the till** — never as a negative number. Add a **`direction`** column to `payments` (`in` / `out`); the amount is always positive and the direction says which way it moved.

| Field | Value |
|---|---|
| amount | 200,000 |
| direction | **out** |
| payment_method | cash |
| payable | the sale return |

Reports read the direction, so cash in and cash out stay separate and legible. The balance never goes below zero.

If the customer owed nothing at all, the whole refund is cash.

> The alternative — letting the balance go negative as store credit — is rejected. Real cash goes back to the customer, and the books should say so.

### Money the supplier keeps — Soran, 2026-12-18

**The problem, found on his own data.** One supplier was billed 2,384,930, sent 697,000 back and was paid 1,985,030 — 297,100 more than was owed. The ledger floored that payment at zero, so the 297,100 left the till and then left the books: no payment back, no credit, nothing on any screen. `PUR-00059` showed −297,100 still owed and the supplier showed 0.

Asked what should happen, Soran:

> *"بۆ ئەم حاڵەتە پارەکەی گەڕاندەوە، بۆ ئەو حاڵەتانی وەک ئەمن سیستەمەکە بڵێت ئایا پارەگەی دەگەڕێتەوە یان لای خۆی هەڵیگرتوە واتە لە حسابی دابینکەر بە سالب دەبێت بۆ کڕینەکان دوای ئەوە"*
>
> — this time the supplier gave the money back. For cases like this, the system should ask whether the money comes back or the supplier keeps it, which means the supplier's account goes negative, for the purchases after that.

A return to the supplier asks the same question (*"بەڵێ، هەمان پرسیار"*), and the credit is used **by hand** (*"بە دەست"*), never automatically.

**So Section 4's "negative is NOT allowed" is reversed for suppliers.** Customers are unchanged: Refunds, above, stands.

1. **A supplier's balance is never floored.** Below zero means the supplier is holding the shop's money. `LedgerService::post` floors customers only; every supplier posting applies in full, so nothing can be dropped on the way.
2. **Credit held = what the supplier's purchases still owe − the balance.** "What they owe" is each live purchase's own `amountDue()`, negatives included (Section 8b's bulk figure). The credit is worked out, never stored, so it cannot drift from the records it comes from.
   - It is **0** in a shop that never used this — measured on his copy: 35 of 36 suppliers and all 21 customers agree to the dinar.
   - It is **positive** when the supplier holds money.
   - It is **negative** when money was paid that nothing accounts for. That is supplier #27, and the health check names it.
3. **Paying a purchase more than it owes asks.** The payment screen shows the question as soon as the amount passes what is owed:
   - **"They give the rest back now"** → only what was owed is recorded.
   - **"They keep it"** → what was owed goes on the purchase, and the rest becomes a **payment on account**: a `payments` row whose payable is the **supplier**, direction `out`, in the method chosen. The ledger takes `−rest`, referencing that payment.
   - A save above what is owed, with neither answer, is refused. A purchase that owes nothing makes all of it "the rest".
   - A purchase owed in dollars cannot be overpaid at all (Section 6 already refuses), so it never asks.
4. **A return to the supplier that goes past what is owed asks the same.**
   - **What it can come off** is what the supplier's purchases still owe, no longer the balance. With credit held, the balance is lower than what the purchases owe, and a return on a purchase that still owes must come off that purchase, not come back as cash.
   - **"Cash back"** is today's rule, and the default for the two flows with no screen to ask on (goods back and swaps).
   - **"They keep it"** writes the part beyond as a ledger row of type **`credit`**, referencing the return. It is not a credit to the purchase: `creditedByReturns()` reads the return's `return` rows only.
5. **Using the credit, by hand.** A purchase's payment screen offers the method **"Credit with the supplier"**, only while the supplier holds some. It takes up to what the purchase owes or the credit, whichever is less.
   - It is a `payments` row with `payment_method = credit`, direction `out`, and **no ledger posting**: the balance already counted that money when it left the till.
   - It is **never cash**. The till, the day's totals and the cash reports leave it out.
6. **Money back, later.** The supplier's page offers "Money back from the supplier" while credit is held: a payment on account, direction `in`, at most the credit, ledger `+amount`.
7. **Undoing.** Anything that would take the credit below zero is refused, because the credit has been used: deleting or lowering a payment on account, or deleting a return that kept credit. A supplier already below zero (history) may still do anything that does not take them further below.
8. **Customers get no credit (Section 7).** Their side of the same hole is closed by refusing what would fall through:
   - a payment on an invoice above what that invoice owes (hand back change instead);
   - a payment, or a receipt, above what the customer owes in all, when a return on another invoice has already taken part of it.
9. **Edits.** Raising a payment past what its document owes is refused on both sides. A credit payment stays a credit payment, and a cash one cannot become one: they move the ledger differently, and an edit is not the place to change which.
10. **Health check:** *every account matches its documents*. For a customer, documents = balance. For a supplier, documents − balance ≥ 0.

**Schema** (one migration, enums widened, MariaDB refuses any other word):
- `payments.payable_type` gains `supplier`;
- `payments.payment_method` gains `credit`;
- `account_transactions.type` gains `credit`.

**His 297,100** is recorded the way it happened: money **in** on `PUR-00059`.
- **What the numbers say happened.** `PRT-00006` sent back 697,000 against `PUR-00059`, which still owed 399,900. The return came off the account (the supplier was owed on other purchases), and `PUR-00059` was left 297,100 overpaid. Then `PUR-00070` (697,000) was paid in full, the account ran past zero, and the floor dropped the 297,100 from that payment.
- `PUR-00059` is owed in dollars, and a dollar purchase's payment screen takes money **out** only (Section 6: money back goes through a return). So **a dollar purchase that is overpaid also takes money back**: in dinars, at most what it is overpaid by. The row carries its dollars at the purchase's own rate, or the purchase would stay overpaid in dollars.
- Money in on a purchase moves the till and not the ledger (`PaymentService::settlingAccount`), and the ledger already lost those 297,100. So the purchase lands on 0 owed, the supplier on 0, and the check goes green — verified on his copy.

**Built 2026-12-18**:
- **Schema** (migration `000067`): the three enums, and `suppliers.balance` and `account_transactions.balance_after` made signed. MariaDB found that last one: both were UNSIGNED, the floor written into the schema, and the first payment a supplier kept answered *1264 Out of range*. SQLite has no unsigned types and passed it.
- `LedgerService::post` floors customers only. `App\Support\SupplierCredit` works out what a supplier holds and refuses any undoing that would take it below zero.
- **Payments**:
  - `PaymentController::take()` asks about a purchase paid past what it owes, and records the rest on account with `PaymentService::recordOnAccount()`.
  - It refuses a customer's money past the invoice or the account.
  - It pays a purchase from credit with method `credit`, which posts nothing.
  - Money back on account is capped at what is held. An overpaid dollar purchase takes money back in dinars, with its dollars.
  - Corrections refuse what the screen would refuse, and a receipt refuses past what the customer owes in all.
- **Returns**: what a return can come off is what the purchases owe (`SupplierCredit::owedOnPurchases`). Past it, the form asks. The kept part is a `credit` ledger row, and both credited-by-returns readers leave it out.
- **Screens**:
  - the question on the payment form and the return form, shown when it applies and required when shown;
  - the credit option and "money back" form;
  - the supplier page saying "The supplier owes the shop" and what they hold, with a held line in the still-owed table;
  - money back marked as such on the purchase.
- **Never cash**: payment method names are translated wherever a payment is listed. A credit payment is left out of the day's totals, the cash report and the payments list's totals.
- **Health check**: the eighteenth check, *every account agrees with its documents* (the panel's `data:check --json` now reports 18).
- **Tests**: the teardown assertion "no supplier below zero" became "no supplier below zero by more than recorded as kept". Two dollar tests write their old rows floored, as they were then.
- `SupplierCreditTest`, 28 tests. 30 guards were sabotaged and all were caught. At first the orphan-link guard was not, until a test removed the supplier under a payment on account.
- **His copy, on MariaDB**:
  - before: 17 of 18 checks agree, and the eighteenth names one supplier, 297,100;
  - money back recorded on `PUR-00059` in the browser: due 0 in dinars and in dollars, supplier 0, all 18 agree.
- Driven in Chromium in Kurdish: the question appears past the due, a save without an answer is stopped, kept → the supplier page shows 246,000 held, paid from credit by hand → held 0, and the return form asks once the credit passes what is owed. No console errors.
- Related tests on MariaDB: 265, green. Suite: 1,791 tests, 3 skipped as before.

### Purchase return when the purchase had a discount

**Default: credit the full typed unit price. The discount share is optional.**

Purchase subtotal 1,000,000, discount 50,000, grand total 950,000. Returning 1 unit typed at 200,000:

| Option | Credit | When to use |
|---|---|---|
| **Default** | **200,000** | Supplier credits the full listed price |
| Apply discount share | 190,000 | Supplier credits proportionally, as they invoiced |
| Type any amount | whatever they gave | Negotiated, or an odd number |

The return screen shows the credit pre-filled at **200,000**, with the calculated share (10,000) displayed beside it as a hint and a one-click way to apply it. Soran decides per return.

**Schema:** `purchase_return_items.discount_share` defaults to **0**, not to the calculated value.

> **Worth knowing:** if the supplier only credits 190,000 and you record 200,000, your balance sits 10,000 higher than theirs. That's fine when you know they'll credit in full — just be aware the two figures can drift if the choice is made carelessly. The `supplier_invoice_no` on each purchase is what lets you reconcile when it matters.

The discounts-received figure follows whatever was chosen:
```
Discounts received = Σ purchase discounts − Σ discount shares actually applied
```

### Return vs edit — different meanings

| | **Return** | **Edit** |
|---|---|---|
| What happened | Goods came back | You typed it wrong |
| Audit trail | Both documents visible | Sale silently changed |
| Time limit | None | 24h, untouched only |

Make **return** the obvious action on the sale page; keep edit tucked away. Using edit when goods came back erases information you'd want later — like which customers return often.

---

## 7b. Document Numbers

Every document has a human-readable number in one shared format: **`PREFIX-NNNNN`**.

| Document | Prefix | Example |
|---|---|---|
| Sale (invoice) | `INV` | `INV-12521` |
| Purchase | `PUR` | `PUR-54513` |
| Payment | `PAY` | `PAY-32323` |
| Receipt — several payments taken at once (Section 9, 2026-12-02) | `RCP` | `RCP-00012` |
| Sale return | `SRT` | `SRT-00184` |
| Purchase return | `PRT` | `PRT-00092` |
| Expense | `EXP` | `EXP-00451` |
| Stock adjustment | `ADJ` | `ADJ-00037` |
| Repair job | `REP` | `REP-00012` |

**Schema:** add `document_no` (unique, indexed) to each of those tables.

**document_counters** — id, prefix (**unique**), next_number, timestamps

**Generation rules:**
- One row per prefix; each sequence is independent.
- Increment inside the same transaction as the insert, using `SELECT ... FOR UPDATE` on the counter row so two users saving at once can't get the same number.
- **Never derive the number from `id`** — a deleted document would let its number be reused, and two documents with the same number is exactly the confusion the number exists to prevent.
- Numbers are **never reused, even after deletion**. A gap in the sequence is normal and is itself useful information.
- Zero-pad to 5 digits; let it overflow naturally past 99,999.

This is separate from `purchases.supplier_invoice_no`, which is the **supplier's** number on their paperwork — both are worth having when reconciling with a supplier.

---

## 8. Editing & Deleting — the lock rules

A document is editable **only within 24 hours** and **only if nothing downstream depends on it**. Otherwise it's locked, permanently.

This is what keeps the system safe: if nothing has touched the stock, reversing and re-applying a document affects nothing else, so no historical cost can silently change.

### Purchase — editable only if ALL are true
1. Within **24 hours** of creation
2. **Every batch untouched** — `quantity_remaining == quantity_in`
3. No purchase returns against it
4. New grand total ≥ amount already paid
5. Not in a closed period
6. User is **admin**, or has the `purchases.edit` permission

**Delete additionally requires** that no `stock_movements` row has *ever* referenced its batches — even ones since cancelled by a return. Otherwise those rows are orphaned. So: *"This purchase has been used in a sale. You can edit it, but not delete it."*

### Sale — editable only if ALL are true
1. Within **24 hours**
2. No sale returns against it
3. **No later stock movement for any product in this sale**
4. New grand total ≥ amount already paid
5. Not in a closed period
6. User is **admin**, or has the `sales.edit` permission

> **Why rule 3:** if this sale took 5 units from Batch 1 and a later sale took the rest, editing this one up to 8 would spill into Batch 2 at a different cost — while the *later* sale holds the cheaper units. FIFO order inverts and both are wrong.

### How an edit runs

One `DB::transaction()`: **reverse** (return units to their exact batches, delete movements, reverse ledger rows) → **re-apply** (recalculate, re-run FIFO, write new movements and ledger rows).

No chronological replay is needed — the lock conditions make it impossible for an edit to affect any other document.

### Locks are computed, never stored

> **Never add an `is_locked` column.** Compute it every time from batch state. A full customer return restores a batch to `remaining == in`, and the Edit button reappears by itself with no extra code. A stored flag would go stale immediately.

Put the logic in one place:
```
Purchase::canBeModified(): array   // ['allowed' => bool, 'reason' => string|null]
Sale::canBeModified(): array
```
Controllers call it **and re-check inside the transaction**. Views call it to show buttons and reasons. Never duplicate the conditions.

### Show the specific reason
- *"Locked: 5 units from this purchase have already been sold."*
- *"Locked: this sale has a return against it. Delete the return first."*
- *"Locked: more than 24 hours old."*

### Unwinding
Delete the dependent record first (if it's within its own 24h), and the parent unlocks. If the chain is all locked, it stays locked — the fix is a **stock adjustment**, not an edit.

### Closed periods
`settings.books_closed_before` (date). Nothing dated before it can be created, edited, or deleted. Once a month's profit has been reviewed, freeze it.

> **A payment on its own was the exception — found in the pre-sale review, 2026-12-18.** Editing and deleting a payment checked the date, and so did a receipt over several invoices, but *recording* one from a document's payment screen did not: a payment typed with last month's date went into a closed month. Every way that screen records money now refuses a closed date first — in dinars, in dollars, and money back.
>
> **Built 2026-12-18**, together with the screen opened without a document (Section 9, Payments):
> - `PaymentController::refuseAClosedDate()` is called first by every way the payment screen records money: in dinars, in dollars, and money back on an overpaid dollar purchase.
> - `create()` sends a screen with no document, or a kind it cannot pay, back to the payments list with a sentence. A document that is named and missing is still a 404.
> - `PaymentScreenGuardsTest`, 7 tests, written first and seen failing on the old code (a 500 twice, and three closed-month payments taken). Five guards were sabotaged and all were caught.
> - The third small fault in the review — the notification bell writing "Updated User" into the activity log — went with the activity-log fix (Section 8, Audit, `User::QUIET`).
> - Related tests also run on MariaDB. Suite: 1,798 tests, 3 skipped as before.

### Audit
Every edit writes an `activity_logs` row with before/after in the description and the full previous version in `old_values` JSON.

**Except a secret, and except nothing at all — found 2026-12-15, fixed 2026-12-18** (Soran: *"Start problem 3"*). The review read Soran's own log. "The full previous version" of a user was taken literally, and for a user that includes:
- the old **password hash**;
- the **authenticator secret**;
- the **authenticator recovery codes**, in plain text, because the model decrypts them before the observer copies them;
- the **remember-me token**.

The log page shows `old_values` under *Previous values*. In his shop only he can open it. In a shop he sells to, a manager given the log could read the owner's recovery codes and walk past the authenticator, and every backup carries them.

The rule now:

- **A field the model hides is a secret** (`User`'s `#[Hidden]`: password, remember token, authenticator secret and recovery codes). The log records *that* it changed and never what it was: its value is stored as `[withheld]`. The history card already says "••• → changed".
- **A save that changes nothing anybody did is not logged.** Of his 613 "Updated User" entries, 567 were:
  - his own preference switches: dollars or dinars 211, language 143, theme 66;
  - opening the notification bell: 87;
  - the remember-me token turning over: 60.

  A user's own preferences (`display_currency`, `language`, `theme`, `items_per_page`, `date_language`, `clock_24_hour`, `adhkar_*`, `notify_tiers`), the bell's place (`notifications_seen_id`) and the token are now noise on a user, like `balance` on a customer. A save that also changes something real is still logged.
- **What is already there is cleaned** by migration `000066`:
  - a secret in an old entry becomes `[withheld]`;
  - an entry that held nothing but noise is removed, because it never said anything.
- ⚠️ **Backups taken before this still hold the old values.** The codes in them stay readable until each owner regenerates their recovery codes, so the update notes say to.

**Built 2026-12-18**:
- `ActivityLogger::withhold()` replaces every hidden field's value with `ActivityLogger::WITHHELD`. The observer runs it on every edit, and `User::QUIET` joins its per-model noise list.
- The log page reads `ActivityLog::shownOldValues()`, which withholds a user's secrets even in an entry written before this, such as one in a restored backup. The history card treats every hidden field as a secret, not just the password and the token.
- Migration `000066`, run on a copy of Soran's real backup:
  - "Updated User" went from 614 entries to 41;
  - 0 password hashes, 0 recovery codes and 0 remember tokens are left;
  - the 7 real security changes are kept, reading `[withheld]`.
- `ActivityLogSecretsTest`, 6 tests. Seven guards were sabotaged and all were caught. At first the bell's guard was not: in an empty test shop, opening the bell moved nothing, so the test now puts an entry in the log first and checks that the bell's place really moved.
- Related tests also run on MariaDB. Suite: 1,763 tests, 3 skipped as before.

### A deleted document's lines outlived it — Soran, 2026-09-29

*"delete purchase and delete that items are creates ASM and now i deleted ASM but not delete permanetly"*, with the shop showing this on PUR-00040:

> SQLSTATE[23000]: Integrity constraint violation: 1451 Cannot delete or update a parent row … `purchase_return_items_purchase_item_id_foreign` … delete from `purchase_items` where `purchase_id` = 48

**What actually happened.** A purchase return had been made against PUR-00040 and then deleted. Deleting it reversed everything that mattered — the stock movements were removed, `quantity_returned` was put back, the ledger was reversed, the refund was un-paid — and soft-deleted the return itself. **But its lines were left behind.** `purchase_return_items` still held rows pointing at `purchase_items` with `restrictOnDelete`, so when the purchase's own delete came to remove its lines, the database refused.

⚠️ **THE GUARD COULD NOT SEE WHAT THE DATABASE COULD.** Rule 3 asks `returns()->exists()`, and `PurchaseReturn` soft-deletes — so a deleted return is invisible to the guard and perfectly visible to the foreign key. Every lock rule that walks a soft-deleting relation has this shape, and this is the first time it cost anything.

⚠️ **A DOCUMENT'S DELETE KEEPS ITS HEADER AND DROPS ITS LINES.** That is already the rule the parents follow: `PurchaseService::delete` soft-deletes the `purchases` row and *hard*-deletes `purchase_items`. Nothing reads a deleted document's lines — the audit that reads deleted documents takes only `document_no` from the header, and no document but a product can ever be restored. **The returns simply were not following their own parents' rule.** Now they do: deleting a purchase return or a sale return takes its lines with it, and the header stays as the tombstone.

⚠️ **A swap IS the line reference**, with no lines of its own — `swaps.sale_item_id` is `restrictOnDelete` and `Swap` soft-deletes, so a deleted swap blocks its sale's delete in exactly the same way. A swap tombstone against a sale that is being deleted is not history anybody can use, so it goes with the sale.

**Why `restrictOnDelete` stays.** The tempting fix is to make these columns nullable and `nullOnDelete`, which would let the parent delete succeed and keep every tombstone whole. It is rejected: that constraint is the backstop that caught this bug at all, and trading it away for "the guard will notice" is the reasoning that produced the bug. The rows that should not exist are removed instead.

⚠️ **THE SHOP WAS SHOWN THE DATABASE'S OWN WORDS, AND THAT IS ITS OWN FAULT.** `QueryException` extends `PDOException`, which extends `RuntimeException` — so `catch (RuntimeException)` in the controller caught it and put the raw SQL, the table names, the connection and the database name on a shopkeeper's screen. A delete now catches `QueryException` **first** and says one plain sentence; the detail goes to the log, where it belongs.

**Already-stranded rows are cleared by a migration.** This fault has been shipping, so a shop already running has orphaned lines under its deleted returns. The migration removes the lines of returns that are already soft-deleted — the exact rows that were blocking PUR-00040 — and touches nothing belonging to a live document.

### A product an assembly made could never be destroyed — Soran, 2026-09-29

*"now delete products are come added from ASM and now ASM is deleted"*.

**This is a different fault from the one above, and the resemblance is a trap.** Taking a bundle apart *creates* the piece products — Board and CPU come into existence as products, each with a stock batch the assembly opened. Deleting the assembly reverses the movements and drops its lines correctly. **But the batch rows stay, emptied**, and `stock_batches.product_id` is `restrictOnDelete`.

So the shop was told *"This product is on 1 stock batch"* — true, and impossible to act on. The batch belonged to a document that had already been deleted, and no screen can reach it.

⚠️ **`PurchaseService::reverseStock` and `TransferService::delete` both already remove the layers they opened.** The assembly was the one that did not. It does now, and it is safe for the same reason they are: `assertStillReversible` has already proved nothing has drawn on those layers, which is what makes the delete allowed at all.

⚠️ **A STOCK TRANSFER DOES LEAVE ITS LINES**, and that one really is the fault above: `TransferService::delete` removes the batches it opened and the movements, but never its `stock_transfer_items`. Fixed with it.

⚠️ **THE ASSEMBLY WAS NOT LEAVING ITS LINES, AND THE FIRST VERSION OF THIS FIX SAID IT WAS.** `unwind()` had been deleting them all along; the duplicate call added to `delete()` did nothing, and the write-up claimed a bug that was not there. The test is what showed it — the piece was still held, but by a *stock batch*, not by an assembly line. **Pattern-matching a new report onto the last fix is how a wrong diagnosis gets written down as fact.**

### A document you have already deleted still held its product — Soran, 2026-09-29

*"if i delete an product and already have ADJ are this products delete ADJ with product, because i still have ADJ product not delete permanetly"*.

**Reproduced, and it is a dead end.** A product with a stock adjustment against it says:

> This product is on 1 stock adjustment, 1 stock batch and 1 stock movement, so it cannot be destroyed.

Right, and actionable: delete the adjustment. Doing so unwinds it properly — the batch and the movement go — and then the message says:

> This product is on **1 stock adjustment**, so it cannot be destroyed.

**The same sentence, after doing the only thing it asked for.** The adjustment is soft-deleted, its row still holds `product_id`, and there is no screen anywhere that can reach a deleted adjustment to remove it. Section 8's promise — *"delete the dependent record first and the parent unlocks"* — is broken here, because the dependent has been deleted and the parent has not unlocked.

⚠️ **THIS IS THE SHAPE WHERE THE DOCUMENT'S OWN ROW IS THE REFERENCE.** It has no lines to drop, so the rule that fixed the returns cannot apply. Three documents are built this way, and all three dead-end the same:

| document | what holds the product |
|---|---|
| Stock adjustment | the `stock_adjustments` row itself |
| Swap | the `swaps` row itself |
| Repair | its `repair_items`, which a deleted repair leaves behind |

**The repair is the odd one and gets the ordinary rule**: it *has* lines, and its delete simply never dropped them. It does now, like every other document. A repair that has been collected and paid for cannot be deleted at all, so the lines being dropped are always those of a job that never completed.

**For the other two, the answer is the one the purge already implies.** Destroying a product outright is admin-only, takes a backup first, and is refused while anything *live* holds it. A document that the shop has already deleted, about a product being destroyed outright, is not history anybody can reach — its subject is going. **So those tombstones go with it.**

⚠️ **THE FRIENDLY CHECK AND THE DATABASE MUST STILL AGREE.** `purgeBlockers` counts with the query builder precisely because *"a foreign key sees every row in the table — it does not know about soft deletes"*. That reasoning stands: the count now excludes an adjustment or a swap that is already deleted **only because the purge removes those rows before it removes the product**. The check counts exactly what will still be there when MySQL is asked, which is the whole point of counting that way.

⚠️ **A LIVE adjustment, swap or repair still refuses, in a sentence naming it.** Nothing about that changes, and that refusal is correct: the document is on a screen, and deleting it is a thing the shop can actually do.

⚠️ **AND THE FRIENDLY CHECK HAD FALLEN BEHIND THE SCHEMA.** `Product::HELD_BY` exists so that destroying a product is refused *in a sentence*, before the button, "rather than discovered afterwards as an integrity-constraint error page" — its own words. It listed seven tables. **Eleven hold a `product_id`.** Swaps, assemblies, stock transfers and repair parts were all added after that list was written, and none was added to it, so each of them turned the sentence it promises into the error page it exists to prevent.

⚠️ **A LIST THAT HAS TO BE KEPT IN STEP WITH THE SCHEMA WILL FALL OUT OF STEP.** So a test now reads the foreign keys out of the database and fails if any table pointing at `products` is missing from `HELD_BY`. The next feature that adds one is told at the moment it adds it, rather than by a shopkeeper a year later.

---

## 8d. Sold on a plan — storage and connection

Added when the system was first sold to a shop other than Soran's. Neither
feature exists on an install that was not sold this way: with `STORAGE_LIMIT_MB`
unset there is no meter, no banner and nothing is ever refused.

### Storage

`STORAGE_LIMIT_MB` in `.env` on the server, and nowhere else — the Settings
screen shows the meter but cannot raise it, because a limit the buyer can edit
is not a limit. What counts is what the shop's use actually puts on the seller's
disk: the database (`information_schema` on MySQL/MariaDB, the file on SQLite),
the backup directory, and uploads. Measured together, held for 60 seconds, and
re-measured immediately after a backup — the one thing that moves the figure
sharply.

Amber at 80%, red at 95%, with a banner on every page an admin opens. Staff are
not shown it: a counter assistant who sees a storage warning on every sale
learns to stop reading banners.

At 100% the shop can no longer save anything new. This is the most dangerous
thing in the system — a till that will not record a sale is worse for the
shopkeeper than a full disk — so what stays possible is the design:

- **Reading never stops.** Every screen, report and invoice already written.
- **Deleting never stops.** Space is freed by removing things; a block on both
  sides is a door locked from the inside.
- **Settings never stops**, so backup retention can be shortened, which is the
  one lever inside the system that actually frees space.
- **Signing in and out never stop.** A guest request is signing in, resetting a
  password or confirming an email — never the shop's data growing. This was
  nearly the worst bug in the system: Breeze's login route carries no name, so
  a name-based allowlist refused it and a shop that filled its plan was locked
  out of its own records, owner included. `actingAs()` hid it from the whole
  suite; a browser found it in one click. There is now a test that posts the
  login form.

### Connection

`navigator.onLine` says whether the machine has a network, not whether this
server is on the end of it — a shop on the router's wifi with the fibre cut
reads as perfectly online. So the browser's signal is the instant hint and
`/up` is asked directly to confirm, every 20 seconds while connected and every
5 while not.

Quiet when connected: a dot, because a green "Connected" on every page is a
green "Connected" nobody reads. When it drops, the dot turns red and gains the
word, and a bar crosses the top of the page — *"Nothing typed now will be saved
— wait for this to clear before ringing up a sale."* At a till, the difference
between a page that is working and a page that has lost the network is a sale,
and the browser hides it by default.

## 8e. Getting back in — the authenticator

`MAIL_MAILER` is `log` on every install of this system, and on the shared
hosting these shops run on it will stay that way. So Laravel's own forgotten-
password link has never left the building and never will. That was survivable
while the only user was the person who built the system. It stopped being
survivable the moment it was sold: an owner who forgets their password has
nobody to ask, and the whole shop's records are behind it.

The second factor is a phone that already holds the answer, so nothing has to
be delivered anywhere.

**TOTP, written out rather than pulled in.** RFC 6238, about forty lines of
`hash_hmac`, in `App\Support\Totp` — because this has to install on shared
hosting where every dependency is a thing that can be missing. The RFC publishes
its answers, so `TotpTest` checks against all six of its SHA-1 vectors rather
than against another copy of the same code. Eastern digits and a space in the
middle are accepted, for the same reason every number box in this system does
it. One step either side of now, no wider.

**Enrolment is three steps and the middle one is the point.** A secret is
generated, held in the session, and written to the account only once a code has
come back correct — a secret that was never proved reads as a way in, on a
screen, and is not one. `two_factor_secret` is encrypted at rest: a database
dump handing over both the password hashes and the thing that resets them has
handed over the shop.

**Eight recovery codes**, shown once, single-use, spent inside the same call
that accepts them. Without these an authenticator is a second way to be locked
out rather than a way back in.

**Recovery** is one screen: email, the six digits, the new password. Every way
of being wrong gives the same message, so it cannot be used to ask which
addresses have an account. Five tries per account *and* per machine together —
per account alone lets anybody lock the owner out on purpose, per machine alone
lets a patient attacker work through every account from one place. A success
clears `remember_token`, because a reset that leaves the old sessions signed in
has not locked anybody out.

**Three ways back, in order of who has them:**

1. The person's own phone, or one of their eight written codes.
2. An admin, from the Users screen — a new password typed in, or the lost
   phone's authenticator cleared. Hands over nothing an admin did not already
   have.
3. `php artisan user:password <email>` on the server, for the morning when
   nobody can sign in at all. Needs shell access, which the shop does not have
   and the person who sold them the system does. That is the right shape for a
   last resort.

Deliberately **not** required at sign-in. It is a way back in, not a daily
step — a till that asks for a phone on every shift is a till the staff will
find a way around.

## 8f. Sold on a plan — the licence

The system is sold monthly, so something has to notice when it stops being paid
for. The seller cannot be that something, or every lapsed month is a phone call
he has to remember to make.

**A signed licence, checked offline.** The seller holds an RSA private key;
every copy ships with the public half in `config/licence.php`. A licence is a
small JSON payload — id, shop, host, issued, expires — with a signature over it,
base64url-encoded as `body.signature` and pasted into `LICENCE_KEY` in .env. The
shop can read every word of it and cannot change one.

Offline on purpose: a licence that phoned home would stop the shop trading every
time the fibre was cut, in the same week we put a light in the topbar *because*
the fibre gets cut. RSA via OpenSSL rather than Ed25519 via sodium, because
Laravel's own encrypter requires `ext-openssl` — so it is guaranteed on any host
that runs this app at all, and `ext-sodium` is not.

**Empty public key means no licensing.** No check, no banner, nothing refused —
which is what a copy that was never sold should look like, and what every
existing install stays as until a key is put there on purpose.

**Eight states**, and only four of them stop the shop writing: `expired`,
`missing`, `invalid`, `wrong_host`. `unlicensed`, `valid`, `expiring` and
`grace` all trade normally.

**The calendar.** A banner from 14 days before. Grace days after the date where
everything still works and the warning grows louder. Only then read-only. Days
are counted from the start of today to the expiry date — whole days, the way a
person counts them; measuring to the end of the last day and rounding up made
"13 days left" read as 14 and fired the warning a day late.

**The host binding** is what stops a folder being copied to a second shop. `www.`
is ignored, and a licence with no host named is one the seller deliberately left
portable. Off the web there is no request, and Laravel invents one saying
`localhost` — so console commands read `APP_URL` instead, or `licence:show`
declares every good licence to be for the wrong domain.

**What stops when it runs out** is exactly what the storage limit taught, for the
same reason: reading, printing, deleting, Settings, the authenticator and signing
in never stop. A shop locked out of its own records never pays another invoice.

**The seller's commands**, none of which ever run on a shop's server:
`licence:keys` once, `licence:issue` per customer, `licence:show` for the phone
call that starts "it says my licence is wrong".

**A month is a calendar month** (Soran, 2026-11-02: *"fix both"*). `--months=1`
issued on 31 January ends on **28 February** — the last day of the shorter
month — not on 3 March, where counting thirty-one days past the end of February
put it. The usual billing rule, and the same on the six other days a year it
happened (29–30 January, 31 March, May, August, October). `--until` is still an
exact date.

**Handing the keys over.** `licence:keys --write=FOLDER` saves both PEMs and
prints the public one as a single `.env`-ready line with its newlines escaped —
because a PEM is nine lines, and copying it out of a Windows console into a
one-line .env is where this goes wrong, silently: the key reads as rubbish and
every licence then looks forged. Setting `LICENCE_PUBLIC_KEY` in .env and
committing the key into `config/licence.php` are equally valid; the .env route
suits a seller who hosts each shop himself.

**openssl.cnf on Windows.** Generating a pair is the one operation here that
needs OpenSSL's own configuration file, and PHP for Windows ships without a path
to it — so `licence:keys` fails on a stock XAMPP box with
`error:80000003:system library::No such process`, which is a very long way of
saying "no such file". `App\Support\OpenSslConfig` looks in the usual places
(XAMPP keeps a copy in *two*, and mentions neither), honours `OPENSSL_CONF` when
it points at something real, and takes `--config` when it does not. The failure
now prints OpenSSL's whole error queue rather than its last line, names both
XAMPP paths, and says the reassuring part: only making the pair needs this file.
Signing and verifying do not, so no shop's server ever needs it.

**What this is honestly worth.** It makes not paying a deliberate act, and makes
copying the folder to another domain fail. Somebody with the source and the
server can delete the check — no licence written in PHP can stop that, and one
that claimed otherwise would only be lying about it.

## 8g. Setting a new shop up — the .sql template

Every new customer needs the same empty database: the tables, the 56
permissions, the settings, the nine document counters, the Cash Customer, the
expense categories and one administrator. On the seller's own machine that is
`migrate --seed`. On a shop's hosting it is phpMyAdmin and an Import button,
because shared hosting has no terminal — so the useful shape is one .sql file.

`php artisan install:sql` makes it. `--shop`, `--email` and `--password` say
whose it is; omit the password and one is generated and printed once, because it
is stored as a hash and cannot be read back out of the file.

**Generated, never kept.** A template committed to the repository is a template
that quietly stops matching the migrations, and the day it is noticed is the day
a customer's install is missing a column. Run the command after any update
instead, and the file is right by construction.

**A scratch schema, dropped in a `finally`.** The command creates
`sm_template_<random>`, migrates and seeds *that*, dumps it and drops it —
including after a failure, because a scratch database left behind is a puzzle
for whoever finds it next. The shop's own data is never read, never written and
never at risk; the command refuses outright if the invented name somehow matches
the live one.

**Nothing of the seller's shop travels with it.** Two things had to be taken out
by hand. `SettingSeeder`'s default `shop_name` is the seller's own shop, so an
unnamed template is written as "My Shop" rather than his. And mysqldump's header
names the schema it read, which is that random scratch name — so its comments
are turned off (`--skip-comments`) and the command writes its own header saying
what the file is, who the administrator is, and how to import it. `--no-create-db`
means the file names no database at all: it goes into whichever empty one it is
imported into, whatever the hosting called it.

**Sharing the awkward parts.** The dump runs through
`BackupService::dumpDatabaseTo()`, so it reuses the tool-finding — including the
two places XAMPP hides `mysqldump` — and the temporary credentials file that the
nightly backup already got right, rather than growing a second copy of both.

**Verify by importing it.** The suite runs on SQLite and cannot make this file,
so what the tests hold is that the command refuses cleanly rather than producing
something that is not MySQL, and that the options the notes tell people to type
all exist. The real check is the one that matters and has to be done by hand:
import the file into an empty database, point .env at it, and sign in.

## 8h. Sections a shop can do without — Soran, 2026-10-19

*"one of stores not need all or fully system sections, like repair or secomd
hand, real case i have halabja phone and say don't need stok rooms and second
hand and repair service, i want manage from panel, and some time i want add new
page to system and just want have for some store to test"*

**Decided with Soran, 2026-10-19:**

- **Six sections can be switched off**, and nothing else: stock rooms,
  second-hand, repairs, take apart & build, swaps and currencies. **A seventh,
  the stock check, since 2026-11-02** — Soran: *"add this new check stock to
  Sections in panel"*; on for every shop, switched off per shop. Everything
  else is the shop itself — selling, buying, returns, payments, products,
  people, reports, settings — and is always there.
- **Repairs means the workshop only.** Services — a price line such as *Screen
  replacement* added to a sale — stays on when repairs are off.
- **Sections are not priced.** They are about what a shop needs, not what it
  pays for, so the switch is in `.env` and changes at once. If a section is ever
  sold as an extra, the switch moves into the signed licence (Section 8f),
  because a priced feature in a file is a feature anybody with the file can turn
  on.
- **Managed from the panel.** The panel side is Section 6b of the panel's own
  `PANEL_DOC.md`, in `ittz-soran/Soran-Panel`.

⚠️ **Corrected 2026-10-20: the panel was already built.** The 2026-10-19 entry
said to wait for the panel and build both halves with it. That was read off the
copy of `PANEL_DOC.md` in this repository, which stopped being updated on
2026-08-31 and still says *"the panel itself is not written yet"*. The real one
lives in the panel's repository and says it has been running since September.
Soran, told so: *"start"* — **the shop side is built first**, because the
panel's card asks the shop what it has and needs this half to answer.

And the real case has a new name. **Halabja-phone came back on 2026-09-11 as
Hamza** (the panel's Section 11, step 10), so the line below is Hamza's.

### Where the switch lives

```
SHOP_SECTIONS_OFF=stock_rooms,second_hand,repairs     # Hamza, once Halabja-phone
SHOP_SECTIONS_ON=                                     # sections still in testing that this shop has
```

**`.env` and nowhere else**, the same rule as `STORAGE_LIMIT_MB` (Section 8d):
the shop's Settings cannot change it, because the buyer does not decide what the
seller ships. The panel owns `.env` outright and never writes to a shop's own
tables (`PANEL_DOC.md` Section 7), so a switch kept in `settings` would be one
the panel is not allowed to touch. With both lines unset every released section
is on — Soran's own shop, a developer's machine and the test suite see no change
at all.

The keys are the permission groups the sections already have (`stock_rooms`,
`second_hand`, `repairs`, `assemblies`, `swaps`), plus `currencies`, which has
none because its page sits under Settings.

### What "off" means

⚠️ **An off section is a permission nobody holds — the admin included.**
`User::hasPermission()` returns true for an admin before it looks at anything;
the section check has to come before that, or the owner of a shop without
repairs still has a Repairs menu. Every screen is already opened by a permission
key: the sidebar and *Find anything* read them through `Navigation`, and the
route middleware asks `hasPermission()` directly — so one check there hides the
section from all three.

- **Its address answers 404**, as a page that does not exist would. The shop
  does not advertise what it has not got.
- **Its guide topics, screen help, dashboard pieces and notifications go too**,
  and the permissions editor does not list its group.
- **The users' keys stay saved.** Turning a section back on brings back exactly
  who could do what, with nobody re-ticking boxes.

⚠️ **NOTHING IS DELETED AND NOTHING IN THE BOOKS MOVES.** Switching a section off
hides screens; it never touches a row. Reports go on counting every dinar the
section ever made or cost — a line that belongs to an off section shows only
when it has figures in the period being read — so the books agree with
themselves whichever sections are on (`AccountingAgreesTest` must pass with all
six off). The data check, the FIFO audit, shop health, backups, archive and
start fresh always cover the whole shop. A rule that protects the books keeps
running whether its screen is showing or not.

| Section | Key | Off hides | Still works | Cannot be switched off while |
|---|---|---|---|---|
| Stock rooms | `stock_rooms` | rooms, stock moves, the room box on a purchase | all stock is on the shop floor, exactly as a shop with one room works today | **stock sits in any room but the main one** — the till sells only from the main room, and with the section off nobody could carry it forward |
| Second-hand | `second_hand` | buying from people, the second-hand list, sellers | used items already on the shelf still sell at the till | — |
| Repairs | `repairs` | repair jobs, technicians, buying a part from a job, the per-technician figures | services; parts bought for jobs stay ordinary purchases | **a job is open** (received, quoted, working or ready) — a customer's device is in the shop |
| Take apart & build | `assemblies` | the take-apart and build screens | what they made is ordinary stock; the cart's bundle-or-pieces rule still holds | — |
| Swaps | `swaps` | the swap answer at *Goods coming back*, the swap list | the counter offers the other two answers: a different product, or money back | — |
| Currencies | `currencies` | the currency page, the reader's currency lens, the currency box on entry screens | everything is typed and read in the base currency; a document already written in another currency keeps its frozen rate and prints as it did | — |
| Stock check | `stock_checks` | the rounds, the check screen, To fix, *Sent to you* on the dashboard, *last checked* on a product and the *not checked for 30 days* filter | adjustments already made from a round are ordinary ADJs; the stock is exactly what it was | **a round is open** — somebody is counting, or was sent a round to count |

The panel needs nothing for the seventh: its Sections card shows whatever `shop:sections --json` lists, so a shop updated to this code shows the stock check there.

**The refusals are the shop's to report and the panel's to enforce.** A section
holding something live is shown with the reason on a disabled switch, never
switched off and discovered afterwards (Section 9b).

### A new page, for one shop first

Every section has a default in the code: **released** — on, unless
`SHOP_SECTIONS_OFF` names it — or **testing** — off, unless `SHOP_SECTIONS_ON`
names it. A new page ships as testing and is turned on from the panel for the
shops that try it. Releasing it is a one-word change in a later update, and from
then every shop has it except one that has it in `SHOP_SECTIONS_OFF`.

⚠️ **A testing section's TABLES reach every shop.** One codebase, one schema
(`PANEL_DOC.md` Section 3): `shop:update` runs its migrations on every customer,
not only the ones trying it. Only the screens are switched. A testing section's
migration must therefore be as safe for a shop that never sees it as for one
that does.

### How a shop says what it has

`php artisan shop:sections --json` — the shop's own answer, read-only, the same
shape of command as `licence:show`. Every section with its key and name, on or
off, why (its default, or `.env`), testing or released, and what holds it
(*"2 repair jobs are open"*). `shop:doctor` prints the same lines.

⚠️ **A NAME IT DOES NOT KNOW IS REPORTED, NEVER IGNORED.** `SHOP_SECTIONS_OFF=repair`
switches nothing off, and a shop that was meant to lose a section and did not is
a fault nobody notices. The command lists every unknown name, and the panel only
ever writes names it has read from this command.

⚠️ **A cached config does not see a new `.env`.** The panel clears the shop's
config cache after writing, exactly as it does when delivering a licence.

### Five places one check does not reach — found 2026-10-20

Mapped before building, by reading every route, link and list each section
touches. Most of a section disappears through the permission check alone. These
five do not, and each would have been a hole:

1. **Buying second-hand opens with `purchases.create`**, not a second-hand key —
   buying from a person is a purchase. A permission check alone leaves those
   screens answering. So **the 404 is decided by ADDRESS**: each section lists
   its paths, and one middleware turns them away while the section is off.
   `SectionsTest` reads every route guarded by a section's permission and fails
   if its path is missing from that section's list, so a screen added later
   cannot slip out of its section.
2. **Currencies have no permission of their own**, and two questions are asked
   of them. *Which currency does this reader read and type in?* is
   `User::lens()`, which says none while the section is off — every screen that
   reads in another currency asks it. *Which currencies may a screen offer?* is
   `Currency::offered()`: the active ones, or the base alone while the section is
   off; the ten places that filtered `Currency::cached()` themselves ask it now.
   ⚠️ **`cached()` itself is never narrowed.** It is also how a document already
   written in dollars finds its currency to print, and narrowing it would strip
   the second figure off last month's purchase invoices.
3. **"Purchases are written in" is left alone, not saved over.** The box is not
   drawn while currencies are off — and it must not be drawn half-empty either:
   a select that no longer offers *USD* posts its first option, and saving the
   shop's phone number would quietly put purchases back into dinars. A field that
   is not posted is not written, so the setting waits, untouched, for the section
   to come back.
4. **The permissions editor keeps what it does not show.** It saves with
   `sync()`, which removes every key not posted, so saving a user while repairs
   are off would have dropped their repair keys for good — the opposite of
   *turning it back on brings back who could do what*. The keys of an off
   section are carried over from what the user already had; any posted for one
   are ignored.
5. **Stock rooms: the room box goes, and an old purchase keeps its room.** A new
   purchase goes to the main room. One booked into a back room before the section
   went off keeps that room when edited, rather than being moved on paper.

Smaller ones, settled the same way: a category's *"3 second-hand items"* count
stays but stops being a link; the currencies card on Settings goes; the guide's
repair topics, its *Buying in dollars* and *What a swap costs you* passages, and
the two What's-new entries about repairs and swaps go with their sections.

### Built — 2026-10-20, the shop's half

- **`App\Support\Sections`** is the one list: each section's key, name,
  permission group, paths, bell modules and whether it is in testing.
  `config/sections.php` reads the two `.env` lines.
- **`User::hasPermission()`** asks it first, ahead of the admin short-circuit,
  so the sidebar, *Find anything*, every `@can` and every `permission:` route
  follow. **`HideSwitchedOffSections`** answers 404 by address, on the web
  group, ahead of any permission.
- **`Navigation::groups()`** leaves out a screen whose keys all belong to an off
  section. ⚠️ **Found in a browser, not by a test:** the users form previews the
  menu a person will get, and for an admin that preview takes every screen on
  the map — so the owner of a shop without repairs was being promised a Repairs
  menu. Every PHP test was green.
- **`Currency::offered()`** and **`User::lens()`**, as above; the ten places that
  offered currencies ask `offered()`.
- **The guide, screen help and bell.** A topic or a What's-new item names its
  section as `section`; a passage names it as a third element after its
  paragraphs; a screen-help note is written `[text, section]`. The bell asks
  `Sections::allowsModule()`, because the currency list sits behind
  `settings.manage` rather than a key of its own.
- **`php artisan shop:sections`** and **`--json`** for the panel, and a
  *Sections* block in `shop:doctor`, both from one `Sections::report()`. The
  JSON carries `holds_checked`: false when the database did not answer, because
  *could not ask* is not *nothing holds it*.
- ⚠️ **The suite pins both lines empty** in `phpunit.xml`. It read the developer's
  own `.env` before that, and a shop switched off locally to look at it turned
  four tests red — a suite whose answer depends on the machine it runs on is not
  an answer. A variable set in the shell still wins, which is how the books were
  proved below.

**Proved.** `SectionsTest`, 28 tests: each off section is a 404 for the admin;
every route guarded by a section's permission is inside its paths; the menu,
the users form, the guide and the bell leave it out; a dollar purchase still
prints its dollars; saving a user or the settings with a section off loses
nothing; back-room stock and open jobs hold their sections; an unknown name is
reported; a testing section stays off until `SHOP_SECTIONS_ON` names it. **Each
of seventeen guards was broken on purpose and its test failed for that reason**
— including drawing the currency box half-empty, which really did save
*Purchases are written in* back to nothing. With all six off,
`AccountingAgreesTest`, `DataCheckTest`, `AcceptanceTest`, `FifoAuditTest` and
`ProfitBreakdownTest` pass unchanged: the books do not move. Driven in Chromium
as Hamza — stock rooms, second-hand and repairs off — signed in as the admin:
the menu lost exactly those, their addresses answered 404, the purchase had no
room box, the guide had no Repairs heading, and no page raised an error.

**Still to build: the panel's half**, in `ittz-soran/Soran-Panel` (its
`PANEL_DOC.md` Section 6b), and then Hamza's line written through it.

## 8b. Technical Standards

### Timezone
Set `APP_TIMEZONE=Asia/Baghdad` (UTC+3) and expose it as an editable **`settings.timezone`** on the settings page. Without it, a 10 PM sale is logged as the next day in UTC, which breaks daily reports, `occurred_at` ordering, and the 24-hour edit window.

### Soft deletes
Every financial and master table uses Laravel `SoftDeletes` (`deleted_at`): sales, purchases, both return types, payments, expenses, adjustments, products, customers, suppliers, categories, users.

- A "deleted" document disappears from lists but stays in the database — a hard-deleted invoice leaves a numbering gap nobody can explain later.
- **Soft-deleting a document must still reverse its effects** — restore batches, reverse ledger rows — exactly like an edit. It is a reversal plus a hidden record, not a way to skip the reversal.
- `document_no` stays consumed. Numbers are never reused.
- Restoring a soft-deleted document is **admin-only** and must re-check the lock conditions in Section 8, because the world may have moved on since.

### Bulk delete
A bulk-delete action is available on list pages, but it is a loop of the normal single-delete logic, not a mass `DELETE`:
- Each row runs its own `canBeModified()` check.
- Rows that fail are **skipped and reported** — *"12 deleted, 3 skipped: already used in sales."*
- Rows still referenced by a foreign key (a category holding products, a supplier with purchases) are refused with the reason.
- The whole batch runs in one transaction; any unexpected error rolls all of it back.

### Database indexes
The FIFO query runs on every sale line, so it must be indexed:

| Table | Index |
|---|---|
| `stock_batches` | `(product_id, quantity_remaining, received_at, sequence)` — the FIFO lookup |
| `stock_movements` | `(product_id, occurred_at, sequence)` · `(reference_type, reference_id)` · `(stock_batch_id)` |
| `sales` / `purchases` | `(sale_date)` / `(purchase_date)` · `(customer_id)` / `(supplier_id)` · unique `(document_no)` |
| `sale_items` / `purchase_items` | `(product_id)` · parent id |
| `account_transactions` | `(accountable_type, accountable_id, created_at)` |
| `payments` | `(payable_type, payable_id)` |
| `products` | unique `(sku)` · unique `(barcode)` · `(category_id)` |
| `activity_logs` | `(user_id, created_at)` · `(module, record_id)` |

### What a list of documents still owes — in bulk, 2026-12-18

Found by the review before selling (Soran, 2026-12-15: *"I want start selling this system, can check full system"*), fixed first at his word, 2026-12-18: *"lets start fix 5 problem first 1"*.

**The problem.** `amountDue()` is three queries: money in, money out, and what returns took off. Every list asked it once per document, and two asked it of *every document the shop ever wrote*: Sales history and Purchase history, to count the ones still owing for the strip at the top. Measured on a test shop with six months of trading (3,859 sales):

| Page | Queries | Time |
|---|---|---|
| Printed sales report, six months | 27,021 | 7.2 s |
| Sales history, any page | 11,752 | 1.7 s |
| Customer debts report | 11,602 | 1.7 s |

Soran's own shop, 154 sales in, was already at 631 for Sales history. It grows with every sale ever made, so on shared hosting a busy shop's lists would time out within a year or two.

**The rule now.** A page that shows what several documents owe works it out for all of them at once: one grouped query for the payments, one for what returns took off, whatever the number of documents. `App\Support\DocumentDues` does it, and loads the answers onto the documents, so `amountDue()`, `amountPaid()` and `creditedByReturns()` read them without asking again. Pages that show one document, and everything that writes, still ask the database directly.

⚠️ **This is a second way of working out the most delicate figure in the system**, which `AgedDebtService` refused to write for exactly that reason (see its comment: the return credit is the *applied* figure, not the return's total, and that was a bug once). So it is held to the first: `DocumentDuesTest` builds every case that has ever been wrong — part payments, change handed back, a return credited to the balance, a return paid out in cash, deleted payments and returns, dollar purchases with a rate difference — and asserts the bulk figure equals the document's own, one by one. If the two ever disagree, that test says which document and which term.

**Built 2026-12-18**:
- `DocumentDues::load()` puts the figures on a list's documents. `DocumentDues::dueFor()` answers "how many are still owing" for a whole filtered list without loading it. The documents keep them in `CreditedByReturns`.
- Used by Sales history, Purchase history, both debt reports, the printed sales and purchases reports, and the customer and supplier pages with their *Receive a payment* forms. `AgedDebtService` no longer eager-loads payments and returns, which never helped: `amountDue()` queries rather than reading them.
- After, on the six-month test shop:
  - Sales history: 29 queries, 0.2 s.
  - Customer debts report: 25 queries, 0.14 s.
  - Printed sales report: 10 queries. Its remaining 3 s is drawing 3,859 invoices with their lines.
- **Every page is byte-for-byte what it was**: 17 pages on the test shop and 19 on Soran's real backup (on MariaDB) were saved before the change and compared after.
- `DocumentDuesTest`, 3 tests. Eleven guards were sabotaged and all were caught. The first try at the "return total instead of the applied credit" sabotage changed nothing, because it added a ledger type that never occurs; rewritten as the real mistake, it was caught on the invoice paid back in cash.
- Run on MariaDB as well. Suite: 1,756 tests, 3 skipped as before.

### Backups
Financial records are the shop's only proof of who owes what.
- **Nightly `mysqldump`** on a cron schedule, kept **off the machine running the app** — a dead disk should not take both.
- Retain 30 daily and 12 monthly copies.
- **Test a restore before go-live and every few months after.** An untested backup is not a backup.
- Consider `spatie/laravel-backup`, which handles scheduling, compression, and remote upload.

### ⚠️ A backup that was cut short — Soran, 2026-09-20

**A truncated gzip is indistinguishable from a whole one.** Measured rather than assumed: an 11,422-byte archive cut to 6,853 bytes still opens, still reads back 217,598 bytes, raises no warning, and **`gzeof()` still returns `true`** — it reports a clean end of file in the middle of a row. Nothing in PHP will tell you, and the file's size and name both look right.

That is not a hypothetical on the hosting these shops run on. A shared plan has a quota — this codebase already carries `EnforceStorageQuota` for it — and a quota reached mid-dump stops the *writing* without stopping `mysqldump`, which goes on filling a pipe and exits 0. `gzwrite()`'s return was never read, so a short write was silence. The result was a plausibly sized file that `run()` **recorded as a successful backup, promoted to the month's keeper, shipped off the machine as the good copy, and counted as a daily — so it could be the reason an older whole backup was pruned to make room for it.** Four kinds of wrong from one unchecked return.

So **every backup ends with `-- end of backup`**, and `isWhole()` reads the finished file back and checks it gets there. A file that does not is deleted and the run fails loudly, *before* the promotion, the off-machine copy, the pruning and the log row. `gzwrite` and `gzclose` are both checked at the source as well, so the usual cause is named ("the disk is probably full") rather than inferred. `backup:check` reads the newest copy back the same way, which is the one check in it that asks about a real backup rather than about the machinery.

⚠️ **And two backups in the same second had the same name**, because the name is the clock to the second. The second run wrote over the first — so a shop that took two had one — and when the second failed, the `@unlink()` that tidies the bad file away **deleted the good one already sitting there. A failed backup destroyed the backup before it.** Names are now taken with `freeName()`, which suffixes rather than overwrites.

**The three checks are not interchangeable.** Not empty catches a dump that never started; whole catches one that stopped partway; a restore drill catches one that is complete and still wrong. Only the last needs a real server, and `docs/BACKUP.md` has the five steps.

---

## 8c. Settings & Appearance

Split into **three layers**, because they have different owners and different lifetimes.

### Layer 1 — Shop info (global, admin only)

Used on printed invoices, the login page, and the browser title.

| Setting | Example |
|---|---|
| `shop_name` | Soran Store |
| `shop_name_ku` / `_ar` / `_fa` | localised names for RTL invoices |
| `shop_address` | Sulaymaniyah, … |
| `shop_phone` / `shop_phone_2` | |
| `shop_email`, `shop_website` | |
| `shop_logo` | image path — printed on invoices |
| `invoice_footer` | e.g. return policy, thank-you line |
| `invoice_tagline` | one line per language, printed in the banner of the A5 government invoice (Section 9) |
| `invoice_a5_paper` | image path — the shop's own blank A5 invoice, printed under a government customer's sale (Section 9) |
| `invoice_a5_layout` | JSON — where each layer of the A5 invoice sits, its size and font size; set in the invoice designer (Section 9) |
| `invoice_font` | font file path — the font the A5 invoice prints in (Section 9) |
| `invoice_a5_options` | JSON — the A5 invoice's numbers, currency symbol, invoice number, empty layers, quantity units (Section 9) |

> Store logos as files with only the path in `settings` — never base64 in the database.

### Layer 2 — Appearance (global brand, admin only)

| Setting | Example |
|---|---|
| `primary_color` | `#0d6efd` |
| `secondary_color` | `#6c757d` |
| `font_family` | see the font note below |
| `sidebar_style` | expanded / collapsed |
| `default_theme` | light / dark — the starting point for new users |

**How to apply it:** emit the values as CSS custom properties in the layout `<head>`, then let Bootstrap read them. Never regenerate stylesheets or write CSS files at runtime.

```blade
<style>:root{
  --bs-primary: {{ setting('primary_color') }};
  --bs-body-font-family: {{ setting('font_family') }};
}</style>
```

> **Font choice matters more than usual here.** The UI must render Latin, Kurdish Sorani, Arabic, and Persian well. Many popular Latin fonts have poor or missing Arabic-script coverage and fall back to an ugly system font mid-sentence. Offer a short vetted list — **Noto Sans Arabic**, **Cairo**, **Vazirmatn**, **Tajawal** — rather than a free-text box. Self-host them so the shop works without internet.

### Layer 3 — User preferences (per user)

These belong to the person, not the shop. Add to `users`: `language`, `theme`, `items_per_page`.

| Preference | Default |
|---|---|
| `language` | English |
| `theme` | follows `default_theme` |
| `items_per_page` | 25 |

> **Why per user, not global:** two people share this system. One prefers Sorani, one English; one works in a bright shop, one at night. Forcing a single choice on both is the wrong call — and language already had to be per user anyway, since it controls RTL direction.

**Dark mode:** Bootstrap 5.3 has it built in — set `<html data-bs-theme="dark">`. No custom dark stylesheet needed. Offer light / dark / **auto** (follows the OS).

### Loading — cache it

Settings are read on every page but change perhaps twice a year. Never query them per request.

```php
Cache::rememberForever('settings', fn () => Setting::pluck('value', 'key'));
```

- **Clear the cache whenever settings are saved** — a stale cache after a logo change is confusing and looks broken.
- Share to all views via a **View Composer** or middleware, so `setting('shop_name')` works anywhere.
- User preferences load from the `users` row already in the session — no extra query.
- Provide a `setting($key, $default)` helper so views never touch the model directly.

### Also worth putting on this page

| Setting | Why |
|---|---|
| `timezone` | Section 8b — affects the 24h edit window |
| `usd_rate` | Section 6b |
| `books_closed_before` | Section 8 |
| `low_stock_threshold` | global default when a product has no `reorder_level` |
| `sku_prefix` | currently `SS` — configurable in case the shop is renamed |
| `date_format` | printed and displayed dates |
| `units` | what a product can be measured in — one per line |
| `default_unit` | what a new product starts on |
| Backup status | last backup time and a manual "Back up now" button (Section 8b) |

### Units — a list, not a table

`products.unit` (Section 4) stays the plain string it is. Settings holds the list the dropdown offers and which one a new product starts on; nothing is normalised into a `units` table, and that is a decision rather than an omission:

- **Nothing hangs off a unit.** A category groups products and is reported on. "kg" has no properties, no children and no history worth keeping.
- **Import and export name the unit as text.** A supplier's spreadsheet is not going to know anybody's row id.
- **A foreign key would make tidying the list impossible.** A shop that stops selling cable by the metre either cannot remove "m", or removes it and orphans every product measured in it.

Rules:

- The product form shows a **select**, filled from `units`, exactly as Category does.
- **Settings edits the list a row at a time**, with an Add and a Remove on each row — not a textarea. The textarea it started as was defended on the grounds that a plain list can be pasted and read at a glance; true, and beside the point, because it does not look like something you add to. Soran asked for add/remove twice before it was rebuilt. The rows post as `units[]` and are still **stored as one string with a line each**, so nothing about the settings table changed; `Units::parse()` takes either shape.
- ⚠️ **`pcs` is in every shop's list, whether the shop typed it or not** (`Units::ALWAYS`). Seeding it only covers the first morning; the list is one careless save away from empty, and an empty list leaves the product form with a dropdown offering nothing — on the one screen a shop cannot work without. It is pinned on the Settings page (read-only, no Remove) and re-added by `Units::all()` and on save, so a row edited straight in the database is covered too. Where the shop has ordered it themselves it stays where they put it rather than jumping to the top.
- ⚠️ **A product's own unit is always in its dropdown**, even after the shop takes it off the list. Otherwise opening a product measured in a retired unit and saving an unrelated field silently re-measures it — a data change made by looking at a page.
- `default_unit` must be one of `units`. A default the dropdown refuses to show is not a default.
- Validation on the product stays `string, max:32` and is **not** restricted to the list, so an import carrying a unit nobody has typed yet still lands.
- Taking a unit off the list changes no existing product.
- **One unit per product, and it buys and sells.** Asked for in exactly those words on 2026-09-14: *"Just buy and sale on same unit"*. There is **no conversion** — no pack ratio, no "1 karton = 12 pcs", no second unit on a line, no convert document. A shop that buys pens by the carton and sells them singly records two products, not one product with a ratio, and the books stay one number per line.
  ⚠️ This was designed the other way first and thrown out. Every ratio scheme has the same failure: FIFO layers, `quantity_remaining`, returns and the stock-cache recheck all count in one unit, and a second unit with a ratio means every one of them either converts (and rounds, per line, forever) or disagrees with the screen. The ratio is the feature; the rounding is the bug.
- **A quantity is never written bare.** `qty()` (`app/helpers.php`) writes the number and the unit together, and every screen that shows a count goes through it. Where a count is **typed**, the unit is the input group's suffix, the same shape the currency mark uses on a money box — the two carts, both return screens, the adjustment create and edit forms, and a new product's opening stock (which follows the select on its own form).
  The two deliberate exceptions are rows that would otherwise repeat one product's unit three times in a sentence: the stock-cache-mismatch alert on the product page, and a return row's "already returned" and "can return" columns, which sit beside a "sold" column that already says it.

**Guard the whole page** behind a `settings.manage` permission — these values change invoices, costing, and the edit window across the entire system.

---

## 9. Pages

- [x] **Login / auth** — Breeze; roles **admin** (full) and **user** (per-user permissions)
- [x] **Dashboard** — totals, low-stock alerts, today's sales and expenses
- [x] **Products** — CRUD + opening stock (qty + cost), one category each, SKU (typed or auto `SS65`), barcode (typed or auto-generated)
- [x] **Categories** — CRUD, sub-categories, **filter products by one or several selected categories at once**, and bulk-move selected products into a category
- [x] **Suppliers** — CRUD + balance statement, what each purchase still owes, and one payment over several purchases (below)
- [x] **Customers** — CRUD + balance statement, what each invoice still owes, and one payment over several invoices (below)
- [x] **Users** — CRUD, admin only; **per-user permission checkboxes** (role sets defaults, admin adds/removes individually)
- [x] **Purchase** — cart interface, one discount column, partial payment, **USD entry helper** (Section 6b)
- [x] **Purchase History** — list/filter (including by status); badge for partly-returned and fully-returned; detail shows timeline (created → payments → returns)
- [x] **Sale** — cart interface, per-line pricing, no discount, partial payment
- [x] **Sales History** — list/filter (including by status); badge for partly-returned and fully-returned; detail shows timeline
- [x] **Sale Return** — partial or full, per line
- [x] **Purchase Return** — partial or full, per line, editable credit
- [x] **Payments** — record money in or out against a specific sale or purchase: a customer paying an invoice (`in`), paying a supplier (`out`), a cash refund to a customer (`out`), or cash back from a supplier (`in`)
  - *2026-12-18, the pre-sale review:* the payment screen is always opened from its document, by the document's **Record payment** button. Opened with none behind it — a typed address, an old bookmark — it answered with an error page. It now goes back to the payments list and says where a payment is recorded from. A document that is not there is still a plain *not found*.
- [x] **Expenses** — CRUD against a managed category list
- [x] **Expense Categories** — CRUD, admin only; deactivate rather than delete
- [x] **Stock Adjustments** — manual +/− with reason (damage, theft, miscount, fixing a locked document). Decreases consume FIFO batches; increases create a batch with an entered cost. **Without this, any mistake older than 24h is uncorrectable.**
- [x] **Statistics / Reports** — sales, purchases, profit, discounts received, top products, amounts due and owed. Charts above the tables: the period day by day (sales, purchases and profit on one scale, stock value as a band beneath on its own), the till day by day, best sellers by revenue, and where the money went. **Drawn by the server as inline SVG and HTML, never by a charting library** — these installs sit on shared hosting behind a slow connection, the app self-hosts every font and icon rather than reaching for a CDN, and this page gets printed, where a canvas chart prints as an empty box and an SVG prints as a chart.
- [x] **Activity Log** — every login, create, update, delete
- [x] **Settings** (admin) — shop info, appearance/branding, timezone, USD rate, `books_closed_before`, backups (Section 8c)
- [x] **My preferences** (every user) — language, light/dark/auto theme, rows per page
- [x] **Recheck stock** (admin) — compare cached `products.quantity` against batch sums, list mismatches
- [x] **Printable invoices** — sale, purchase, sale return, purchase return
- [x] **Guide** (everybody) — the reference, arranged by task rather than by menu; five headings, a reading time on each topic, a browser-side search over the whole text, and What's new. **No permission**: the reader most likely to need it holds the fewest. The one link out of a topic to a real screen is still checked per reader.
- [x] **Help on the screen you are on** — a `?` in the topbar opening the help for that route and no other, and nothing where there is nothing to say. Also no permission of its own.
- [x] **First-week checklist** (dashboard, admin) — five steps in the order the system needs them, read from the shop's own data, dismissible, gone once finished.

### One payment over several invoices — Soran, 2026-12-02

*"i have this customer with some transaction after 2 to 3 moth, when customer want pay 25000 to decrease on his acc i cant directly -25,000 to acc because this 34,000 not all on one invoice, and i want have this invoices are have remaining balance as another table like Statement"*

His screenshot: Aso Kara owes 34,000, and it sits on three invoices: INV-00107 owes 5,000, INV-00150 19,000, INV-00159 10,000. Until now a payment settled **one** document (Section 4, `payable`), so 25,000 had to be worked out and typed invoice by invoice.

**Decided with Soran, 2026-12-02** (asked; his answers): **oldest first**, the figures changeable before saving; **customers and suppliers** both; **one receipt** for the customer to take away.

- **What is still owed — a table above the Statement.** On a customer's page, every invoice of theirs that still owes something, oldest first: date, invoice, total, paid, returned, still owed, and the total of the last column. On a supplier's page, the same for purchases. Each figure is the document's own `amountDue()`, the arithmetic the aged-debt report already uses; it is not summed again in SQL (see `AgedDebtService` for why).
- **Not on an invoice.** When the balance and that total differ, the difference is shown as a line of its own rather than hidden, as on the aged-debt report: it means the ledger and the documents disagree, and that is worth seeing. Nothing writes an opening balance today, so in a healthy shop the line never appears. It cannot be paid from here, because there is no document to pay.
- **Receive a payment** (a customer) / **Pay the supplier** (a supplier): one button on the page, shown to somebody who may record payments, when something is owed. The form takes the amount, the method, the date and a note. Below them are the open documents, oldest first, each with what it owes and a box for what this payment puts on it. Typing the amount fills the boxes oldest first, so 25,000 fills INV-00107 with 5,000, INV-00150 with 19,000 and INV-00159 with 1,000 (9,000 left on it). Any box can then be changed; the boxes must add up to the amount.
- **Refused:**
  - more than the documents owe together (a balance never goes below zero, Section 7);
  - a box above what its document owes, or below zero;
  - boxes that do not add up to the amount;
  - a date in a closed period (Section 8).
- **Saved as ordinary payments.** One payment per document that gets something: the usual `PAY-` payment against that invoice or purchase, `in` for a customer and `out` to a supplier. Each is posted to the ledger exactly as a payment made from the document's own page. Nothing new enters the books, and every report, the payments list and the document's own page read them as they always have.
- **The receipt is a number, not a table.** All of them carry one **`RCP-NNNNN`**, `payments.receipt_no`, taken from the shared counter (Section 7b). The receipt is those payments, read live: its total is their sum, so correcting or deleting one of them on its own page changes the receipt with it. Nothing about it is stored twice.
- **The receipt page and its paper.** Received from (a customer) or paid to (a supplier), the date, the method, each document and what went on it, the total, and what they still owe now. It prints through the same layout as the invoices.
- **Deleting a receipt** deletes every one of its payments, each with the same reversal as deleting a payment on its own (Section 8): the whole receipt or nothing, in one transaction. There is no *edit receipt*: a wrong one is deleted and recorded again. One line can still be corrected on its own payment page.
- ⚠️ **A dollar purchase is left out of the split.** It is owed in dollars and paid at the day's rate (Section 6), so it is paid on its own page. The table shows its dollars, with no box.
- ⚠️ **The documents are locked while the split is checked and saved**, so two people taking money for the same invoice at once cannot both put it there.

**Built 2026-12-02**:
- Migration `000065` adds `payments.receipt_no`. `ReceiptService` holds the rules: the open documents, the oldest-first split, recording under the lock, and deleting.
- `ReceiptController` turns the form into dinars. The boxes are checked against the amount *in the currency they were typed in*. A box holding all of a document's debt in dollars settles it exactly: $3.79 is 5,000, while converting $3.79 back gives 5,003.
- Pages: `partials/still-owed` on both party pages; `receipts/create`, whose script fills the boxes by the same rule as `split()`; `receipts/show`; and `print/receipt`, with the amount in words. The payments list and each payment's page link to their receipt.
- Undoing a payment moved from `PaymentController` into `PaymentService::remove()`, so a payment deleted on its own and a receipt deleted whole are reversed by the same code.
- `ReceiptTest`, 17 tests. Eleven guards were sabotaged and all were caught. The first run caught only ten: the dollar-purchase test was refused by *more than is owed* before its own check was reached. So the test now leaves dinars owing, and every refusal test checks its own message.
- `DocumentReferenceTest` counted a purchase number across the whole supplier page; it now counts inside the statement, which is what it meant.
- Driven in Chromium on Aso Kara's figures, through the touch keypad and the press-and-hold Save. 25,000 paid INV-00002 5,000, INV-00003 19,000 and INV-00004 1,000, leaving 9,000, and each statement line names RCP-00001. A supplier paid 15,000 over two purchases. Deleting the receipt put all 34,000 back. Checked in English and in Sorani, right to left.
- Not run on MariaDB here, since this adds no raw SQL; CI runs the suite on MariaDB for the pull request. Suite: 1,753 tests, 3 skipped as before.
- ⚠️ **Found, not changed:** a single payment from a document's own page does not check the closed period on its date, though Section 8 says nothing dated before it can be created. A receipt does check.

### Several of the same second-hand thing — Soran, 2026-10-20

*"have quantity when buy some second-hand items, for ex today i bought 2 laptop
dell both same"*

**Decided with Soran: one form, separate items.** The buying form takes *How
many*. Two makes two second-hand items, each holding one unit, each with its own
SKU and barcode — same name, condition, category, asking price, and the same
agreed price **each**. Both go on **one** purchase document with one line per
item, because it was one deal with one person, and *Paid now* may be anything up
to the whole of it.

⚠️ **Not one item with 2 in stock.** That was the other choice and it was turned
down: every second-hand item is its own record on purpose (`SecondHandService`),
because two used laptops are two machines. Separate rows keep what that buys —
a label for each, and when one comes back, which one it was.

**At most twenty at a time.** A slip of the finger that types 200 would make two
hundred products, each with its own barcode, in one press; twenty is far beyond
any real second-hand buy and small enough to undo by hand.

⚠️ **Paid now is checked against the whole deal.** The old check compared it
with the price agreed — of one — and would have refused paying for both laptops.

**Built 2026-10-20**, `SecondHandQuantityTest`. Driven in Chromium through the
real form and its press-and-hold Save: two *Dell Latitude 5490* at 300,000 each
came out as SS1 and SS2 on one PUR.

### Government customers, and their A5 invoice — Soran, 2026-10-20

*"my customers have some types -> cash customer (allready i have) goverment
customers (i want show as deferet list in customers) like "بەڕێوەبەرایەتی
پۆلیسی پاریزگای ‌هەڵەبجە" and this type need A5 invoice. and normal customers"*

**Three kinds of customer.** The Cash Customer stays what it is — the one
system row, `is_system`. Every other customer is **normal** or **government**,
in a new `customers.type`, chosen on the customer form. Existing customers are
normal. The Cash Customer is never government.

**Two lists on the Customers screen**: *Customers* and *Government*, each with
its count, the Cash Customer at the top of the first as now.

**A government customer's sale invoice prints on A5 portrait, laid out as
Soran's own legal invoice book**, which he sent on 2026-10-20. Every other
document, and every other customer's invoice, is unchanged. A link on the
screen prints the ordinary invoice instead, for the day somebody asks.

- **The banner**: a dark band with the shop's logo, its Kurdish name in the
  brand colour, its English name in white, and the tagline beside them.
- **The lines**: *Mr./M/s. — بەڕێز / السيد* with the customer's name; *Date —
  بەروار / التاريخ*; *Address — ناونیشان / العنوان*.
- **The table**, headed in the brand colour: *Price — نرخ / السعر*, *Qty — بڕ /
  الكمية*, *Content — ناوەڕۆک / محتويات*, *Amount — کۆ / إجمالي*, left to right as
  on the paper, the logo faint behind the lines. Padded to ten rows so a short
  invoice still looks like the book; a long one runs on, its headings repeated.
- **The total**, in the brand colour: *The Total — کۆی گشتی / المجموع*, and in
  the same yellow band, beside it, the amount in words **in Kurdish, after
  *تەنها*** — *تەنها بیست و پێنج هەزار دینار* — whatever language the screen is
  in, like every other label on the page.
- **Below**: in red, *Signature — واژوو / توقيع* and *Fault goes back to both
  sides — هەڵە دەگەڕێتەوە بۆ هەردوو لا / الغلط و السهو مرجوع للطرفين*, and under
  them the empty space the book leaves for the signature and the stamp.
- **The foot**: *Inv. No. — ژ.م وەصڵ* with the document number, the shop's
  phones and its website.

⚠️ **Reversed the same day — Soran, 2026-10-20: *"Use my uploaded invoice
without change anything, because already have aria to signurate and stamp, and
have total text near total on yellow background"*.** He had picked a
receiver's line and a stamp box on top of the book's own; the book already has
the room for both, so they are gone, and the page is the book with nothing
added. The amount in words moved off the line under the table and into the
total band, in Kurdish, as he wrote it.

⚠️ **His own paper, printed as it is — Soran, 2026-10-20: *"please use this
without change any thing, and text need rtl if arabic and kurdish, and lrt if
english"*,** sent with the book's design itself as a PDF, A5. The page drawn
above came close to his paper and was still not his paper — not his logo
artwork, his letters, the yellow S behind the lines. So when a shop has its
paper, **the page prints the paper itself and writes only the sale on it**:

*(The places, the eleven lines and where the paper is uploaded were replaced
the same day by the invoice designer, below.)*

- **Settings → A5 invoice paper**: a picture of the blank page, the whole A5
  sheet, portrait — PNG or JPG. His PDF was turned into a 300 dpi PNG here and
  handed to him to upload; a cPanel host cannot be relied on to read a PDF.
  Kept like the logo: a file under `branding/`, its path in
  **`invoice_a5_paper`**, sent by `BrandingController` — behind the login, as
  only the invoice uses it.
- **Printed at 148 × 210 mm with no page margin**, and the sale written on it at
  the places of his paper, measured off his PDF in millimetres from the top
  left of the sheet:

  | What | Where |
  |---|---|
  | The customer | on the *Mr./M/s.* line, 20.5 → 125.2 across, the line 59.5 down |
  | The date | on its line, 14.4 → 40.8, 69.5 down |
  | The address | on its line, 83.7 → 117.0, 69.5 down |
  | The columns | Price 2.4 → 28.0, Qty 28.2 → 41.8, Content 42.0 → 118.5, Amount 118.6 → 145.5 |
  | The lines | **eleven**, from 81.3 to 171.5 down |
  | The total band | 171.8 → 180.1 down: the words sit against *کۆی گشتی / المجموع*, on its left — the label starts 95.5 across; the figure in the Amount column |
  | The invoice number | on the *Inv. No.* line, 18.5 → 37.0, 201.3 down |

- **Each value reads in its own direction**: Kurdish or Arabic right to left,
  starting at the right-hand end of its line or cell; English left to right,
  from the left (`dir="auto"`, aligned to its start). Figures and dates are left
  to right. The words in the total band are Kurdish, so they begin beside the
  label and run on to the left. The drawn page follows the same rule.
- **More than eleven lines** print on as many sheets of the paper as they need,
  eleven to a sheet, each sheet with the customer, the date and the invoice
  number, and the total and its words on the last.
- **Without a paper** — every other shop, until it uploads its own — the drawn
  page above, unchanged. The places are his book's: another shop's paper lines
  up only if it is laid out the same, which is what the drawn page is for.
- ⚠️ **The edges.** His paper is drawn to 2 mm from the edge of the sheet, and
  most office printers cannot print the last 3–5 mm. Printed as it is, at his
  word, a printer that cannot reach the edge leaves off the outer line of the
  frame. That is the printer, not the page; printing at a slightly smaller
  scale in the print window brings it back, at the cost of the paper's size.

**Built 2026-10-20**: `invoice_a5_paper`, `print/sale-government-paper.blade.php`,
`BrandingController::paper`. Uploaded through the Settings form and printed
from Chromium on his own PDF turned into a picture: his sheet whole, every
value on its line — Kurdish and Arabic from the right, English from the left —
a 13-line sale on two A5 pages with the total on the second. Nine guards
sabotaged and caught.

⚠️ **A file response marks itself `public` whatever `Cache-Control` says** —
Symfony's `BinaryFileResponse` does it in its constructor. The paper is behind
the login, so it is set private after the fact; the test that asks for
`private` is what found it.

#### The invoice designer — Soran, 2026-10-20

*"i need more flexible -> should layers are changeable and sizes with fonts,
for ex i want use specific font, and products lines issuse -> some time product
have more one line -> for this case invoice need have line after full name text
then next line"*, and while it was being planned: *"use best tool to design
invoice inside system"*. Asked, he chose: **the row grows to fit the whole name
and its line comes after it**; **drag the boxes on the paper**; **upload his own
font file**.

This replaces the fixed places and the eleven printed lines above; the paper
itself is still printed as it is.

**Settings → Invoice designer** (`settings.manage`) is one page with three
parts:

- **The paper** — the upload moves here from the Settings form, unchanged
  (`invoice_a5_paper`).
- **The font** — a font file, `.ttf`, `.otf`, `.woff` or `.woff2`, up to 5 MB,
  checked by its first bytes rather than by what the browser calls it. Kept like
  the logo under `branding/`, its path in **`invoice_font`**, sent behind the
  login. Every layer of the invoice prints in it — on the paper and on the drawn
  page — and the designer shows it. Without one, the shop's own font, as now.
- **The layers**, drawn on the paper at its real proportions, each a box to
  drag and resize, with a sample of what it will hold, in the font, at its
  size:

  | Layer | Holds | Starts at (mm: left, top, width, height) |
  |---|---|---|
  | Customer | the name after *Mr./M/s.* | 21, 54.5, 103.7, 5.4 |
  | Date | the sale date | 15, 64.7, 25.4, 5.4 |
  | Address | the customer's address | 84.2, 64.7, 32.4, 5.4 |
  | Item lines | the item rows, Price · Qty · Content · Amount | 2.4, 81.3, 143.1, 90.2 |
  | Total in words | تەنها … دینار | 4, 172, 90, 7.9 |
  | Total | the figure | 118.8, 172, 26.5, 7.9 |
  | Invoice number | after *Inv. No.* | 17.5, 196.4, 20.5, 5.4 |

  Each layer has its **font size** (6–28 pt), **bold**, and **show** — a paper
  with no address line hides that layer. *Item lines* also has its **row
  height** (8.2 mm on his book) and the three **column dividers**, dragged
  inside its box to sit on the paper's printed column lines (25.7, 39.5, 116.1
  mm from its left edge). Arrow keys nudge the chosen layer by 0.5 mm, Shift
  with an arrow by 0.1 mm; the numbers are also typed. Undo steps back. *Back to
  the book's places* puts every layer where it started. Nothing is kept until
  Save is held, as everywhere.

  Kept as one JSON setting, **`invoice_a5_layout`**, checked on save: every box
  inside the sheet, at least 3 mm each way, sizes and row height in range, the
  dividers in order at least 5 mm apart. A layer the setting does not mention
  takes its starting place, so a layer added later needs no data step.

**The item rows grow.** The system draws the rows: each item is one row, at
least the row height, as tall as its name needs — the name wraps inside
*Content*, the figures sit on its first line — with a thin grey line after it,
like the book's. Under the last item, empty rows to the bottom of the box, so a
short invoice still looks like the book. The paper's own printed row lines would
now be drawn twice, so **the paper's item area is uploaded without them**; his
was handed back that way, the rest of it untouched. The column lines stay on the
paper.

**More items than fit** go on to another sheet of the paper, with the customer,
date and number again and the total and its words on the last. How much a name
wraps depends on the font, so it is the browser that measures and splits, after
the font has loaded; the server sends every row once. A single line that is too
long for its box — a long name, a long amount in words — is made smaller until
it fits, down to 6 pt, rather than cut.

**The tool**: the designer is the invoice's own page — the same boxes, the same
CSS millimetres — so what is placed is what prints. Dragging and resizing are
**interact.js** (MIT, pinned at 1.10.27), the standard library for exactly this:
pointer and touch, edges and corners, kept inside the sheet. A canvas editor
(Fabric, Konva) was not chosen: it draws text its own way, and the print is HTML,
so the two would disagree on where a Kurdish line wraps. A page builder
(GrapesJS) designs free HTML, which is more than a layout of fixed fields needs
and would put stored markup into a printed page.

**Built 2026-10-20**: `App\Support\InvoiceLayout`, `App\Support\GovernmentInvoice`,
`InvoiceDesignController`, `App\Rules\FontFile`, the shared
`print/partials/invoice-layers*` and `invoice-font`, `resources/js/invoice-print.js`
and `invoice-designer.js`. `InvoiceDesignTest`, sixteen guards sabotaged and
caught, and the sheet-splitting switched off in the browser to see the long sale
crowd on to one sheet. Driven in Chromium on his paper: drag, resize from every
edge, the column lines, arrow keys, undo, a font previewed and saved, a 13-line
and an 11-line sale with long Kurdish, Arabic and English names over two sheets.
His paper was handed back with the printed row lines taken out of the item area
and nothing else touched.

⚠️ **Three things only the browser found.** (1) A box made smaller leaves the
pointer over the paper, and the browser's own picture-dragging started and
cancelled the resize: a 6 mm pull resized 1 mm. The paper is not draggable now.
(2) A font over the host's upload limit (2 MB here) was refused and the page came
back with the saved places, every move thrown away; it now comes back with what
was on screen, and the message names the limit. (3) A Kurdish line in a Latin
font draws from a second font and comes out a little taller than its
line-height, so with equal room above and below every such row grew and the
book's eleven lines held ten; the room under the text is now smaller than over
it.

#### What the invoice says, and how — Soran, 2026-10-20

*"add more changeable -> set numbers language -> have curency Symbol or not ->
text color -> INV-009 show as 009 or not -> if one of Layers not text show as
" - " or empty " " -> in kurdish 1 psc is "١ دانە" or just show " ١ ""*.

Five choices for the whole invoice, on the designer under **Invoice options**,
and a colour for each layer. The starting value of each is what the invoice
printed before, so nothing changes until a shop changes it.

| Option | Choices | Starts at |
|---|---|---|
| **Numbers** | 123 · ١٢٣ (Kurdish and Arabic) · ۱۲۳ (Persian) | 123 |
| **Currency symbol** on the total | shown · not shown | shown |
| **Invoice number** | as it is, *INV-00009* · the number only, *00009* | as it is |
| **A layer with nothing to say** — an address never typed | left empty · *-* | left empty |
| **Quantity** | with its unit, *١ دانە* · the number only, *١* | with its unit |

- **Numbers** changes the digits of the figures only — the date, the prices,
  quantities and amounts, the total and the invoice number. A customer's name,
  an address or a product name is written as it was typed, since *LBP6030* is a
  model, not a figure. The commas stay commas.
- **The unit's word.** A unit is a label the shop typed (*pcs*), so the invoice
  has its own word for each: under the quantity choice, every unit the shop
  uses with a box for what the invoice prints — *pcs → دانە*. An empty box
  prints the unit as typed.
- **The number only** is the digits at the end of the document number —
  *INV-00009* → *00009*, the zeros kept, as Soran wrote it.
- **Text colour**: each layer has its own, black to start, in the layer's panel
  beside its size. The item rows take their layer's colour; their lines stay
  grey.

Kept as one JSON setting, **`invoice_a5_options`**, checked on save like the
layout; anything it does not hold takes its starting value. The colour is a
field of each layer in `invoice_a5_layout`. The designer shows every choice on
the sample as it is made, written by the browser with the same rules the server
prints with — and a test in the browser holds the two to the same words.

These choices are for the invoice on the shop's paper — the one the designer
places. The drawn page a shop without a paper prints is unchanged.

**Kurdish hundreds are two words** — Soran, the same day: *"for 674,000 should
show "تەنها شەش سەد و حەفتا و چوار هەزار دینار""*. The vocabulary had joined
them, *شەشسەد*; it writes *شەش سەد* now. That is the one list every Kurdish
amount in words comes from, so the line under the total on the sale screen
changes with it.

**Built 2026-10-20**: `App\Support\InvoiceOptions`, `GovernmentInvoice::fill()`
now the sale's raw parts and `present()` the options applied, `Digits::in()`,
`present()` again in `resources/js/invoice/layers.js` for the designer, a colour
on every layer. `InvoiceOptionsTest`, sixteen guards sabotaged and caught.
Driven in Chromium on INV-00006 for 674,000: every option set, saved, and the
designer's words compared with the printed page's, layer by layer — the same;
with the browser's digits broken on purpose, six layers differed.

⚠️ **Found by driving it:** Ctrl+Z after ticking a box did nothing, because
the shortcut stood aside for any field with the focus, so a text box keeps its
own undo. A tick box, a list or a colour has none; it stands aside for text
boxes only now.

⚠️ **The labels are the paper's, in its three languages, whatever language the
screen is in.** An official document reads the same whoever printed it. The
shop's own details all come from Settings — name, Kurdish name, logo, phones,
website, brand colour — so a shop that is not Soran's prints its own. The one
thing Settings did not hold is the tagline (*for electronics and programming*),
so it gains **`invoice_tagline`**: optional, one line per language, printed in
the banner.

The receipt rule is unchanged: **one currency on a receipt** (Section 2b).

**Built 2026-10-20**: `customers.type`, the two lists, the type on both customer
forms, `print/sale-government.blade.php`, `invoice_tagline`. The words are
written with the locale set to `ckb` for that one call, so the amount-in-words
vocabulary stays the one list the rest of the system uses.
`GovernmentCustomerTest`. Printed from Chromium to PDF: one page, 420 × 595
points, which is A5.

⚠️ **Found by looking at the printed page, not by a test:** the tagline was
split into lines with `preg_split('/\R/')`, and without `/u` the pattern `\R`
also matches the byte 0x85 — the second half of the letter **م** in UTF-8. So
*پرۆگرامسازی* and *والبرمجة* were cut in two, with a replacement character where
the م had been. Every test passed, because every test typed English. It splits
with `/u` now, and a test prints both words.

### Stock check — Soran, 2026-10-30

*"another thing is stock check manually, for ex in Stock Check show PD-17L-UK In stock, batches, movments... and Show Confirm (mean all correct not need movment), Skip (Show another product), Wrong (mean need correction by ADJ or return)"* — and he asked for more options first. Offered three questions, he chose: **a wrong product is counted and fixed now or later**; **rounds with progress**; and **all four extras** — scan to open, a blind count, *last checked* on products, a report at the end.

**A round** is one pass over the shelves, numbered **CHK-00001** like every document (Section 7b), so it has a page, previous and next, and a place in the activity log. Started with:

- **What to count** — every product, one category, or one stock room (only while the stock rooms section is on, Section 8h). Services hold no stock and are never in a round.
- **Only products the system says are in stock**, ticked to start; untick to take in the ones at zero too, for the shelf that has something the books say it does not.
- **Blind count**, off to start — see below.

The round lists its products when it starts, in category and then name order, the order a shop's shelves are most likely to be in. **It does not fix their figures then**: a round runs for days, the till keeps selling, and the figure a product is checked against is the one it has *when it is checked*.

**Checking one product** shows its name, codes and category; what the system says it has — and, with rooms on, how much in each room; its **open batches** (date, the document that brought them, what is left, and the cost to a reader who may see cost); its **last movements**; and when it was last checked and by whom. Then three answers:

- **Confirm** — the shelf agrees. Nothing moves.
- **Skip** — not now. It comes back after every product not yet looked at, so a skipped one is never lost and never in the way.

**Next product** opens the first product still waiting, in shelf order — it skips nothing. On a product still waiting it would open that same product again and seem to do nothing, so (Soran, 2026-10-31: *"yes fix next product … then push"*) it is drawn **only when the product on screen already has an answer** — one reopened from the report, or opened by a scan — and the round is still open. On a product still waiting, Skip is the way past it.
- **Wrong** — the count is typed and the difference shown (*system 5, shelf 3: −2*), and then either:
  - **Make the ADJ now** — Section 4's adjustment, filled in: the product, the direction and the number from the difference, the reason **miscount** — one of Section 4's five, which is all the column holds — and the notes *Stock check CHK-00003* followed by the note typed, if any. Out takes the units FIFO at their true cost; in needs a cost, offered as the latest batch's and changed if it is wrong. Only for a reader who may make adjustments (`stock_adjustments.create`), and only against the main room, because that is the room every adjustment acts on (stock rooms, 2026-09-15). If the main room does not hold the units, the refusal says where they are, as it does at the till.
  - **Fix later**, with a note — *"Hawkar has one, needs a return"*. It goes on the **To fix** list.

⚠️ **The stock is read again when the answer is saved.** If it changed while the shelf was being counted — a sale at the till — the answer is refused and the product shown again with the new figure. A count against a figure that has since moved is not a count of anything, and an adjustment made from it would put a wrong number right by making it wrong the other way.

**Blind count**: the system's figure, the batches and the movements are hidden until the count is typed. Then they are shown: a count that agrees is confirmed, and one that does not goes on as *Wrong* with the count already in. It stops a tired person confirming because the screen said so.

**Scan to open**: in a round, scanning a product's barcode or typing its code opens that product, wherever it is in the list. A code not in this round says so.

**Progress**: *120 of 450 · confirmed 110 · wrong 6 · skipped 4*. A round can be left and continued any day, and **finished** when the shop says so; what was never looked at is reported as *not checked*, not as confirmed.

**To fix** is every *wrong* answer not yet put right, from every round. Each can still have its ADJ made, or be marked **fixed** with a note when the fix was something else — a return, a sale entered late.

**Last checked** on the product page — *Checked 12 days ago by Soran: confirmed* — and on the products list a filter, **not checked for 30 days**. Read from the rounds' answers rather than kept on the product, so it can never disagree with them.

**The report** is the round's own page, and prints: the counts; every wrong product with the system's figure, the count, the difference and its value at cost; how each was put right, or that it is still to fix. The value of an ADJ is its true FIFO cost; a difference not yet adjusted is valued at its latest batch cost and **says it is an estimate**. Values are shown only to a reader who may see cost (Section 4).

**Permissions**: `stock_checks.view` — the rounds, the report, the To fix list; `stock_checks.count` — start a round and answer in it. Making the ADJ needs `stock_adjustments.create` as well. Added to the catalogue and, for a shop already running, by a migration, since an update only migrates.

**Built 2026-10-30**: `stock_checks` and `stock_check_lines` (migration 000062, which adds the two permissions too), `StockCheck`, `StockCheckLine`, `StockCheckService`, `StockCheckController`, the pages under `stock-checks/` and `print/stock-check`, the menu item after Stock adjustments. CHK joins Section 7b's numbering, the integrity check and previous/next (Section 9b), and a counted product is held by its round, so it cannot be purged from under the report (Section 8). The shelf order is *natural* — *Cable no.2* before *Cable no.10*, as a person shelves them, where a plain sort put 10 first.

- ⚠️ **Confirm and Skip are one tap**, not the two-second hold every Save has. Neither moves stock or money, a round can run to four hundred products, and a hold on each would be a quarter of an hour of holding. Start, Wrong, its ADJ, Mark fixed and Finish keep the hold. Soran's to overrule.
- **Blind is against a tired eye, not a dishonest one.** The figure the screen was built on travels with the form, hidden, so the answer can be checked against the stock as it is now; somebody who opens the page's source can read it.
- `StockCheckTest`, 23 tests. Nineteen guards sabotaged and caught — three only after the tests were tightened: a service holding stock was never tried, a code from *another* round was never scanned, and the blind count's own refusal of a moved figure had no test at all. The whole suite found one more: the report valued an ADJ out with `unit_cost` multiplied in raw SQL, which `UnsignedCostTest` forbids (Section 5); it uses `StockMovement::VALUE`. ⚠️ **CI on MariaDB found what SQLite could not:** the first version wrote *Stock check CHK-00001* as the adjustment's reason, which is an enum of Section 4's five; MariaDB refused the row (*data truncated*) and every ADJ from a round failed, shown as "something else depends on this record". SQLite here stores any word in that column — an earlier migration rebuilt the table without the enum's check — so 23 green tests said nothing. The reason is *miscount* now, the round's number is in the notes, and the test asserts the reason is one of `StockAdjustmentController::REASONS`.
- Driven in Chromium: a round started, one confirmed, one skipped, a Wrong with the ADJ made (ADJ-00001, −1 at its FIFO cost), a Wrong left to fix with a note, the report — *3 of 14 · confirmed 1 · wrong 2 · skipped 1*, the unadjusted value marked *estimate*, eleven not checked — the To fix list, and a blind round that showed the figure only after a count. No script errors.
- 104 new strings in Sorani, Arabic and Persian.
- ⚠️ **Start fresh clears the stock checks too** (found 2026-10-31, while adding the sending below). The reset puts every document counter back to one, so a round left behind held CHK-00001 against the first real one, and a round that had counted a second-hand product made the reset fail outright: the reset deletes second-hand products, and the round's line held one. Stock checks are the testing period's like every document; they go first, children before parents. `SystemResetTest` reproduces both.

### Stock check sent to someone — Soran, 2026-10-30

*"i want send stock check request to from admin to other users to start, for ex i send check request by blend count and set properties -> user start and results show by both user and admin"*. Asked first; he chose: **one person per round**; they are told by **the bell, a phone notification and a card on the dashboard**; the counter **counts only, and the admin fixes**; and in a blind round *"the person after one type count and check show system says"* — the figure shows after one count, as it already does.

**Sending.** The start form gains **Send to**: nobody (the round is anyone's, as before), or one person — an active user, not the sender, who may count (`stock_checks.count`). Everything else on the form is the same: what to count, the ones at zero, blind. The round is numbered and its products listed **when it is sent**, so the sender sees *0 of 133* at once; it is *not started* until the first answer, *counting* after, *finished* when either of them finishes it. Sending needs **`stock_checks.assign`**, a new permission; the admin has it, as every permission.

**Telling them.** One entry in the activity log, **addressed to that person**: *Soran sent you stock check CHK-00004 — Computer accessories, blind*. The bell and the phone (Section 9b, notifications) read the log; an addressed entry reaches its one person and nobody else, and it is an **alert**, the tier that is always on, because work sent to somebody by name is not news they may have switched off. When the round is finished, the same goes back to the sender: *Hawkar finished CHK-00004: 130 confirmed, 3 wrong*. The dashboard shows the counter a **Sent to you** card — each open round sent to them, its progress, and *Start* or *Continue* — until it is finished.

**Who answers.** ⚠️ **A round sent to someone is answered by that person only** — not by the sender, not by the admin. Two people answering one list is the thing *one person per round* rules out, and a count the admin typed into Hawkar's round would read as Hawkar's. The sender, and anyone who may send, can still **finish** it early. A round sent to nobody is answered as before.

**Count only, the admin fixes.** In a round sent to someone, **Wrong** has no *Make the ADJ now*: every wrong count goes on **To fix**, and the ADJ is made from there by someone who may adjust — even when the counter could. The counter never moves stock.

**What each sees.** The counter needs only `stock_checks.count`: the rounds sent to them are on the Stock check page and the dashboard, and their round's report is theirs to read, finished or not. Everything else — other rounds, To fix — still needs `stock_checks.view`. A value at cost shows only to a reader who may see cost (Section 4), whoever they are.

**The first count.** In a blind round, a count that does not agree shows the system's figure, and the counter counts again. ⚠️ **The first count is kept** (`stock_check_lines.first_count`), and the report lists every product whose answer differs from its first count — *first 3, answered 4, system 4*. Showing the figure after one count is his choice; keeping the first count is what stops a blind count from becoming *type anything, read the answer, type that*. The admin sees who counted and who copied.

**A count that agrees, typed into Wrong.** *"i see 3 on shelf after check show 4 on shelf again i counted have 4 , are i type 4 and click on save dont tuch any thing and create new adj or ....?"* — it was already a confirm, with no ADJ, whichever fix was ticked; the screen did not say so. Now, while the count typed matches the system, the fix choices and the note are hidden and the button reads **Confirm — the shelf agrees**, in green.

**Built 2026-10-31**: migration 000063 (`stock_checks.assigned_to`, `stock_check_lines.first_count`, `activity_logs.recipient_id`, the `stock_checks.assign` permission); `StockCheck::visibleTo / answerableBy / finishableBy`, asked by every round-level action and again by the service; `ActivityLogger::log(recipient:)` and the bell's rule for addressed entries; the **Send to** box, *Counted by* and *Waiting for Hawkar* on the rounds page; the **Sent to you** card on the dashboard; **Counted again** on the report. The menu item shows for `view` or `count`. 31 new strings in Sorani, Arabic and Persian.

- ⚠️ **An addressed entry is left out of everybody else's bell by its own rule**, not because no one else hears its module — a message to one person must not become everyone's news if `stock_checks` is ever added to the modules list. `StockCheckTest` addresses one in `products` and checks a reader of products does not get it.
- ⚠️ **A skipped product in a blind round showed its figure** when it came back — the blind check asked for *pending* only. Skipped is unanswered too; fixed, with a test.
- **The scrollbar in his screenshot** (beside *Open batches* and *Last movements*): rows of 32.5px round to one pixel more than their box, and Windows draws a scrollbar with arrows for that pixel. Reproduced in Chromium with its scrollbars shown; the stock check's table boxes now scroll sideways only (`overflow-y-hidden`). The dashboard and the product page had the same pixel on some tables; Soran, 2026-10-31: *"fix the dashboard and product page scrollbar too"* — every table box on both pages scrolls sideways only now, whether or not its rows happen to round over today, because how many rows a box has, and so whether it rounds over, changes with the data.
- **Previous and next** (Section 9b) take a `permission`: on a round's page they are drawn only for a reader with `stock_checks.view`, because for the counter they would lead into other people's rounds and a refusal.
- `StockCheckTest` 32 tests. Twenty-six guards sabotaged and caught — two only after the tests were put right (a "reload" that still carried the redirect's count; a check of the send box that matched a category's id on the same page) — and one guard found dead and taken out: the ADJ choice was already replaced in a sent round by the screen itself.
- Driven in Chromium at his screen's width, as Soran and as Hawkar: sent blind, *Waiting for Hawkar*, the card and the bell for Hawkar alone, a first count of 0 shown as *first 0, answered 4* on the report, the green Confirm at 4 and red again at 5, a wrong one to To fix with no ADJ choice, and *Hawkar finished CHK-00003: 1 confirmed, 1 wrong, 12 not checked* on Soran's bell. No script errors.

### Repair jobs — Soran, 2026-09-20

**Asked for as "a useful section that is not in my system", and it is the biggest gap a phone shop has.** *Services* already exists and is often mistaken for this: it is a price line — *Screen replacement, 25,000* — added to a sale. It records the money and nothing about the job. Whose phone it is, what is wrong with it, what it looked like when it came in, which stage it is at, and what went into it are all on paper today.

**What a job holds**

| | |
|---|---|
| Who | a customer, or a walk-in the same way a sale takes one |
| What | the device as words — *iPhone 12 Pro, blue*, *PlayStation 4*, *Dell Latitude 5490* — and an identifier, a serial or an IMEI, typed rather than tracked |
| The fault | what the customer says is wrong, in their words |
| **On arrival** | ⚠️ the condition it came in with. This is the field that stops an argument: a screen already cracked, a missing back cover, a phone that would not power on. Without it the shop carries every mark the customer notices later |
| Promised | when they were told to come back |
| Estimate | what it was quoted at, which is not what it ends up costing |
| Who does it | ⚠️ the **repair person**, who is a **user with a login** and the `repairs.edit` permission. Named on the ticket, with their phone |
| Status | received → **quoted** → **working** → ready → collected, plus **returned unrepaired**, which is a real outcome and not a failure to record |

**⚠️ A REPAIR PERSON IS A USER — Soran, 2026-09-22, reversing his own earlier choice.**

On 2026-09-21 this was *"some person are repairing with name and phone"*, and technicians were their own small table with no login. That is now wrong, and the reason given is the one that settles it: *"every technician or repair person should have acc, because monthly or weekly show data statistics and how many tacked jobs and profits"*. A name in a box cannot sign in, cannot take a job in itself, and cannot be reported on beside the staff who can. So the `technicians` table is gone and `repairs.technician_id` points at `users`.

**Who may be given a job**: any active user holding `repairs.edit` — the permission that already means *work on a repair*. No new permission was invented for it, because the question "may this person work on repairs" was already asked and answered.

Two consequences, both wanted:

- **They take the job in themselves.** `repairs.create` is the counter half and `repairs.edit` the bench half; a person holding both does the whole thing without an owner in the middle.
- **`users.phone`** is new, and nullable. The ticket has always printed the repair person's number so the customer can ask about their own device, and losing it to make this change would be paying for statistics with the thing the ticket was for.

- **A fourth staff preset, *Mends things*.** Section 4's presets were the counter, the stock and the manager; the bench is now a job the shop has. It holds `repairs.view/create/edit`, `products.view`, `customers.view/create` and `stock_rooms.view` — ⚠️ and **no `sales.*`**, because collecting a repair *is* a sale and is the one moment in the module when stock and money move. Taking the money stays at the counter.

**⚠️ WHAT A REPAIR PERSON SEES OF COST IS THE SETTING THEY ALREADY HAVE — Soran, 2026-09-22: *"see both sale price and cost of same batch by permission like other system users are can see real cost or increase price by percentage"*.**

`users.cost_visibility` is `real`, `markup` or `hidden`, with `cost_markup_percent` beside it, and `cost_seen()` is the one door every cost figure in this system comes through. Repairs use it unchanged: no second rule, no `repairs.cost.view` key, nothing to keep in step. A person set to `markup 20` sees every repair cost 20% above the real one, exactly as they do on the products page, and the profit shown beside it is worked out from **that** number rather than the true one — otherwise the real cost is one subtraction away from a masked one, which is the whole reason `cost_seen()` exists.

**The cost shown is the cost of the batches FIFO would actually take**, not the product's list cost:

- **Before collection** it is a forecast, read off the FIFO queue as it stands today, and labelled as one. A part not yet in stock is valued at what the product last cost, and the screen says so rather than quietly guessing.
- **After collection** it is the real thing, read from the `stock_movements` the sale wrote — the same rows the P&L adds up. So a job's profit and the shop's profit can never disagree.

**Per-person statistics** are a report, `reports/technicians`, over the period already chosen at the top of every report: jobs taken in, still on the bench, collected, what was charged, what it cost, and the profit. The money columns come from the collected jobs' sales, so they reconcile with Profit & Loss by construction, and every cost figure passes through `cost_seen()` like any other.

**⚠️ ANY DEVICE, NOT ONLY PHONES — Soran, 2026-09-22: *"I want work with all repairing cases, such as mobile, console, laptop, electronics devices"*.**

Nothing in the module is specific to a phone and nothing needs to be added for the rest. `device` and `identifier` are free text, the fault is the customer's own words, and the parts are ordinary products off the same shelf — so a PlayStation with no parts at all, a laptop with a keyboard and an SSD, and a television with a power board all run the flow already described, unchanged, and reach the P&L at their real FIFO cost by the same sale.

What **was** wrong was the wording. Three labels had been written for a phone shop and would have read as nonsense on a television ticket, so they are now device-neutral: *The device* rather than *The phone*, *Customer phone* rather than *Phone* for the number to ring, and *Serial or IMEI* rather than *IMEI or serial* — a serial is what every device has, an IMEI only a mobile.

**No device-type field**, deliberately. A drop-down of *mobile / console / laptop / other* would buy a filter and a report breakdown, and cost a required choice at the counter on every job plus a list that is wrong the first time somebody brings in a drone. The words the shop already types are searchable, and that is the same bargain `device` was chosen on in the first place. Worth revisiting only if a breakdown by type is actually asked for.

**The shop quotes; the customer accepts; then the work starts.** *Soran, 2026-09-21: "this part shop decided which needed → after customer accept about parts and cost of repairing → system save job as on Working and print an Ticket"*. So `quoted` is a real state, and **acceptance is the event that prints the ticket** — the customer walks out holding the list of parts, the price and the warranty they agreed to.

⚠️ **PRICES MAY CHANGE AFTER THAT, AND THE TICKET IN THEIR HAND MAY NOT.** *"prices may changeable while customer and person are do this repair both accepted on job"*. So the total agreed is **frozen at acceptance** as `accepted_total`, and the job's live total is allowed to move away from it. Neither figure overwrites the other: the job screen shows both, and the difference, because the paper the customer is holding says the first one and the argument at the counter is about the second. A system that silently replaced it would be right about the money and useless about the conversation.

**Warranty is set up once and offered per line.** Each product carries `warranty_days` — a screen 5, a battery 30 — and ⚠️ **the number is COPIED onto the repair line at acceptance**, for the same reason the price is: what was promised on that ticket must not change because somebody edited the product afterwards.

⚠️ **Warranty runs from COLLECTION, not from when the work finished.** The phone is in the shop until the customer takes it, and a warranty that expired while the shop still had the device would be worth nothing.

**⚠️ THE MONEY AND THE STOCK HAPPEN ONCE, AT COLLECTION, THROUGH AN ORDINARY SALE.**

The parts a job needs are held on the job as lines. They are not taken out of stock when they are fitted. Collecting the job creates a normal `Sale` carrying those parts plus the labour, and **that** consumes FIFO, posts to the ledger, takes payment, prints an invoice, appears in the P&L at its true cost, and can be returned — all through machinery that already exists and is already tested.

The alternative — moving stock when a part is fitted, then billing separately — would be **a second implementation of FIFO**, and Section 5 is the part of this system least able to afford one. It has been the source of the worst bugs here.

The cost of that choice, stated rather than hidden: **a screen fitted into a customer's phone still counts as on the shelf until the job is collected.** For jobs turned round in days that is invisible. For a job waiting weeks on a part it is a number that is briefly wrong in the shop's favour, and the repairs list — which shows exactly which parts are committed — is where the truth is.

**⚠️ A PART THE SHOP HAS NOT GOT, BOUGHT FOR THE JOB — Soran, 2026-09-23: *"some times repair person change screen for customer but new screen is not in stock or rooms, just when start the job buy new screen somewhere… while creating an job can add items without in stock such as cost, price, warranty"*.**

What happened before this was worse than not being able to add the part. The line went on, the customer accepted, the ticket printed — and **collection was refused**, `Not enough stock: 0 available`, with the mended phone on the counter and the customer's hand out. The job sat at `working` for ever.

**It is recorded as a purchase, because that is what it is.** The shop really did buy a screen. `SecondHandService` set the precedent and the reasoning is the same: *it invents no costing, writes no batch and touches no ledger of its own* — it hands the thing to `PurchaseService`, which opens the batch, posts what is owed and records what was paid. So does this. ⚠️ A cost carried on the repair line alone would be Section 5's second costing path, and the repair would show a profit the books never saw.

**Done from the repair screen, not the purchase screen** — *"do purchase directly on repair page… without going to purchase page"*. One panel: the part's name, which supplier it came from, how many, what it cost, what the customer is charged, and the warranty. One button, and the part is on the shelf and on the job.

- **The supplier is picked from the ones already in the shop's list.** Not invented per purchase, because a supplier nobody set up is a supplier nobody can be paid or reconciled with.
- **⚠️ Cash and paid in full**, always. The repair person paid at the counter of the shop down the street; a debt to record would be a lie, and a choice at the counter nobody wants to make with a customer waiting.
- **The part becomes a normal product.** Next time that screen comes in it is already there with its price and its warranty, so the catalogue builds itself out of real work. The picker offers what exists before it will create anything, which is what keeps *iPhone 12 screen* from becoming four products.
- **Price and warranty typed here are the product's**, and the warranty is copied onto the line at acceptance exactly as any other part's is.

**⚠️ ITS OWN PERMISSION, `repairs.buy_part`, AND NOT FOR A MASKED READER.**

Spending the shop's money is not the same power as working on a repair, so it is not `repairs.edit`. It is in the bench preset, because the person who buys the screen is the person mending the phone — and an owner who does not want the Thursday man creating purchases can take it away.

It joins the keys Section 4 refuses to anybody shown a masked cost, for a reason that only appears here: they **type** 20,000 and the job screen then shows them 24,000 through `cost_seen()`. From those two numbers the markup is arithmetic, and once the markup is known every masked cost in the system divides back to the real one. The one screen where a reader supplies a true cost is the one screen that cannot also show them the mask.

**⚠️ THE DEVICE HAS BEEN HERE BEFORE — Soran, 2026-09-23: *"add warranty warning when device come back"*.**

The warranty was already *printed* — on the ticket and on the job — and that was the whole of it. Nothing said a word when the device came back through the door. The shop had to remember, or search the IMEI with the status filter set to *Collected* and read the dates itself. A shop that forgets charges a customer twice for the same screen, which is the argument this module exists to prevent.

**The identifier is the key**, because it is the one thing about a device that does not change: an IMEI, a serial, the number already typed on every ticket. Matched trimmed and without case, against **collected** jobs only — a job still on the bench is the same visit, not a previous one.

Two places, and deliberately both:

- **On the take-in form, as the identifier is typed.** This is where the decision is made — before a price is quoted, while the customer is still at the counter. It asks the server as the field is filled in.
- **On the job screen.** ⚠️ The one that survives: a browser with the script blocked, a job taken in before the part was known, a second person opening the ticket later. A warning that exists only in JavaScript is a warning the shop cannot rely on.

**What it says is what the shop needs to decide:** which earlier ticket, what was fitted, and the day each line's cover runs out. A device whose cover has all expired still says so — *"here before, nothing still covered"* — because *"his screen ran out on the 20th"* ends an argument just as well as *"it is covered until the 26th"* does.

**No new warranty state, and nothing is charged differently.** The system says what it knows and the shop decides; a job done under warranty is a line at nothing, which is already how it was recorded and already lands the part's real cost in the P&L. Making the system decide would mean guessing whether the same fault came back or the customer dropped it again, which no system can know and the person at the counter can.

**Deposits are not in this first version.** A customer leaving 20,000 to order a part is ordinary, and there is nowhere honest to put that money before a sale exists: `payments` is polymorphic over sale, purchase and the two returns, and adding a fifth payable is a ledger change rather than a screen. Left out deliberately, and worth doing next rather than never.

**A ticket prints**, on the same letterhead as every other document, because the customer walks away with half of this record.

**⚠️ FIFO was questioned and kept — Soran, 2026-09-21: *"why fifo make wrong in system, i want every item saled user real cost"*.** It is not wrong, and it is not an average: Section 5 is explicit, and measured on his own data three screens bought at 20,000 are charged 20,000, 20,000, 20,000 and the fourth 24,000 — each the real price actually paid for that unit. The only case it cannot answer is *"which physical screen did I fit"*, when a newer one is taken while older ones are still on the shelf; that is **specific identification** and needs per-unit serials, which is a separate and much larger change. Nothing in Section 5 was touched.

**Numbering** follows Section 7b: `REP-00001`, its own counter.

**Locks** follow Section 8: a job is freely editable until it is collected, and a collected job owns a sale, so it locks for the same reason a sale does.

### A faulty item goes back to the supplier — Soran, 2026-09-23

*"when return an item and this item dont add to shelf or stok, just i hold it, and supplier refund as cash to me, and should refound cash to customer or sell new item on same price are can refound"*.

**⚠️ THE MONEY ALREADY WORKED. What was missing was that nobody was told which document to use.**

A faulty unit is **not** a damage write-off. It goes back where it came from, and the purchase return does both jobs at once — takes it out of stock and brings the supplier's cash in:

| | stock | cash |
|---|---|---|
| customer brings it back — sale return | +1 | −60,000 |
| sent back — purchase return on the original purchase | 0 | +40,000 |

Net zero. ⚠️ Measured, and so was the wrong way: adjusting it out as `damage` books the 40,000 as the shop's own loss **and then makes the purchase return impossible**, because the batch is empty — so the supplier's money has no document to arrive on. The shop takes the loss twice over.

⚠️ **A hold room cannot work, and was tried.** Transferring the unit to a "faulty" room severs its link to the purchase (`purchase_item_id` becomes null on the carried batch) and the purchase return then refuses: *"Not enough stock from this purchase: 0 available."*

**So the shop is handed the right document instead.** On the sale return, each line can be ticked **faulty — going back to the supplier**. The screen already shows which purchase and which supplier that unit came from, traced through its own stock movements, so the decision is made with the answer on the page. Saving writes **both documents in one transaction**: either the customer is refunded and the supplier billed, or neither happens.

⚠️ **The units are chosen in the same order the restore uses — last consumed, first returned.** A line filled from two purchases must send back the units it actually took, to the suppliers it actually took them from; picking a different order would refund the wrong supplier at the wrong cost.

What it deliberately does not do:

- **No quarantine.** Untick it and the unit is ordinary sellable stock again. There is still no "not fit to sell" shelf, for the reason above.
- **Nothing for stock that has no purchase behind it.** Opening stock and transferred units carry no `purchase_item_id`; there is no supplier to send them to, the screen says so, and a `damage` adjustment is then the correct tool.
- **No supplier warranty.** Whether that supplier still accepts returns is the shop's knowledge, not the system's. It offers; the shop decides.

**⚠️ AND THE INVOICE HAD TO BE FINDABLE.** *"shoud i found same inv??"* — yes, and the sales list searched **document numbers only**, as did the global search. A customer arriving with a power bank and no paper could not be served. The sales search now also matches the **product name, the SKU, and the customer's name or phone**, so the question a shop actually asks — *who bought one of these* — has an answer.

### Swapping a faulty item — Soran, 2026-09-23

*"1- if I have same product I change for him and back this faulty PD-17-UK to supplier and refund, not change inv lines, 2- if not have same product on stock should I refund money or I change to other product but if I change to other deference product should same price if not should make refund or pay more from customer"*.

**One page, three outcomes, and the system reads the stock to say which are open.** *"just select product and do swap and system read stock and let user as option swap same if available or change to other or refund"*.

| the customer walks out with | the invoice | what it is made of |
|---|---|---|
| **the same product** | ⚠️ untouched | a **swap** — new |
| **a different product** | the faulty line is returned | sale return + a new sale, difference settled |
| **their money** | the faulty line is returned | sale return, which already exists |

Two of the three were already built. Only the first needed anything new, and only because of one fact:

**⚠️ THE FAULTY UNIT IS ALREADY OUT OF STOCK.** It left when it was sold. It comes back over the counter physically, but the shop's count never saw it again — so a swap moves stock **once**, not twice, and the shop is out only the difference between what the replacement cost and what the faulty one did. On a 44,000 replacement for a 40,000 original that is 4,000, and the screen says so rather than hiding it.

**Why it cannot be built from the documents that exist.** Every one was tried:

- a **purchase return** alone refuses — it deducts from the batch the unit came from, and that unit is not in it;
- a **stock adjustment** moves the replacement but books its cost as the shop's own loss, with nowhere to record the supplier's credit against it;
- a **sale return** works and **changes the invoice**, which is the one thing that must not happen here.

**So `swaps` is a document of its own, `SWP-00001`.** What it does, in one transaction:

1. puts the faulty unit back into **its own batch**, the way a sale return does;
2. raises a **purchase return** for it against the purchase it came from, so the supplier carries the cost — the same document the faulty sale return already uses;
3. consumes a **replacement** from stock, FIFO, and hands it to the customer.

⚠️ **`sale_items.quantity_swapped` exists to stop the same unit being given back twice.** The invoice line is not changed — same quantity, same price, same printed paper — but a line whose unit has already been swapped must not also be returnable, or a second unit that never existed would be put back on the shelf. `returnableQuantity()` subtracts it. That counter is a fact about handling, not about what was sold.

**What is deliberately not in it:** no store credit (the ledger refuses a negative customer balance, so a dearer replacement is refund-then-sell and the money moves twice), no quarantine shelf, and no supplier warranty limit.

#### The swap page

**Three states, one URL.** `swaps/create` is the whole counter conversation, and which state it is in is read off the query string rather than kept in a session:

| query | what the page asks |
|---|---|
| nothing | *find the product* — a single box matching name, SKU or barcode |
| `?product=` | *which invoice sold it?* — the lines that still have one to give back, **newest first** |
| `?sale_item=` | *what do you want to do?* — with the shelf already read |

⚠️ **Only one of the three outcomes is a button on this page.** Handing over the same product is the swap. Giving something different, or the money back, is a **sale return** — already built, already sends the faulty unit to its supplier — so the page links there rather than growing a second copy of it. A page that offered all three as equals would be three implementations of taking an item back, two of them worse than the one that exists.

⚠️ **The shelf is read above the buttons, not beside them.** It was in the side column first, which on a phone lands *below* the decision: the one number that decides which way out to take would have been the one below the fold. It is now a fact in the summary card, with what is left on the line next to it.

**Where the faulty one came from is shown before anything is done** — the same `originsFor()` trace the faulty sale return uses — so the shop can see which supplier will carry the cost while the customer is still standing there. When there is no purchase behind the unit, the page says so, and the swap still happens: the customer is served either way and the shop carries it.

**The return screen arrives with the line marked.** *"after select one open it on sale return and marked as wanted product to return"*. `sales/{sale}/return?line=` fills that line's box with one and ticks its *faulty* box. ⚠️ The id is looked up among **that sale's own lines**, so a hand-typed number cannot mark a line belonging to somebody else's invoice; and it only fills a box in — the reader still presses the button.

⚠️ **`swaps.view` and `swaps.create` are their own keys, and are in no staff preset.** A swap moves stock *and* bills a supplier, which is more than taking a return and more than selling — somebody trusted with one is not thereby trusted with this. It is also why the counter preset does not get it: that preset holds no `purchases.*`, and this page names the purchase the faulty unit came from and the supplier who will be billed for it. (Correcting what this paragraph said on 2026-09-23: it also claimed the counter sees no cost. The counter holds `products.view`, and the product page has shown batch costs to that key for as long as it has existed — there is no separate cost permission in this system. The purchase half is the real reason; the cost half was wrong.) The owner grants it to whoever they trust with it.

⚠️ **`'swap' => Swap::class` had to go in the morph map**, exactly as `transfer` did before it. A swap writes movements whose `reference_type` reads `swap`, and the product page resolves that column as a relation: without the alias, the product page answers 500 — but only after a shop has actually swapped something. Found by a test that opens the product page after a swap, not by reading the file.

⚠️ **A swap is a cost, and the profit figure did not feel it — found 2026-09-24, a day after the swap shipped.** The invoice is untouched by a swap, so revenue does not move; the replacement that walked out of the door was therefore profit the shop never made. Sold at 60,000 against a 40,000 cost while a 44,000 replacement was handed over, and the P&L still read 20,000.

The two swap movements say exactly what it cost: the replacement leaves at what **it** cost, the faulty one returns at what **it** cost, and their values net to `Swap::cost()`. The purchase return that follows nets to nothing, because the supplier refunds what they were paid — so it is rightly not counted. `TradeProfit` adds that term to cost of sales, and the shop-wide P&L carries it as **its own line, "Faulty goods replaced"**, between the write-offs and the expenses. Its own line rather than folded into cost of sales because it is neither: the goods were sold and costed already, and nothing was written off. It is also worth reading on its own — a figure that climbs is a supplier selling the shop junk, which no other line on that page says.

**Still missing, and known:** the second half of case 2 — swapping for a *different* product with the price difference settled in one go. Today that is a return followed by a sale, which is two documents and correct, but it is two screens for one counter conversation.


### Taking apart and building — Soran, 2026-09-24

*"I purchased second hand ps5 slim digital have box and 2 controller -> I purchased all at 750,000 -> today I want sale it but customer say need 1 controller!! I don't know how sale just ps5 and 1 controller in system. And this cases repeat daily in gaming pc build or any product have some parts at purchase and I want sale one by one."*

⚠️ **THE MONEY DOES NOT MOVE.** What comes out is worth exactly what went in. A shop has neither earned nor lost anything by opening a box, so the movements net to zero in value and the profit report never sees them. That one sentence is the whole design; everything else exists to keep it true.

**Why not two stock adjustments.** An outgoing adjustment is a **write-off**, and the profit report counts it as one — so a shop that took a 750,000 console apart would read a 750,000 loss that day, with a matching pile of stock appearing from nowhere. The adjustment screen is for the shelf being *wrong*; here the shelf was right. Word for word the reason the faulty swap could not be an adjustment either.

**One document, both directions, because they are the same arithmetic.**

| | consumes | creates | the cost is |
|---|---|---|---|
| **Take apart** | one line, at FIFO | several | **typed**, and must sum to what was consumed |
| **Build** | several, at FIFO | one line | **the sum of the parts** — never typed |

⚠️ **Building types no cost, deliberately.** A machine is worth what its parts cost, and anybody able to type that figure could invent value out of nothing — a 1,300,000 pile of parts becoming a 5,000,000 asset, the difference surfacing as profit the first time it sold. A cost sent in that field is **ignored, not honoured**, and there is a test that sends one. The plain tests could not see it: they send no cost at all, and a fallback to the right answer looks identical.

⚠️ **Both kinds of product, not only second-hand** — Soran, 2026-09-24: *"This is for both products in stock and second hand"*. The PS5 bundle is only the example that named the problem; a carton of ten chargers bought as one line and sold by the piece is the same thing. Ordinary stock in gives ordinary stock out, and nothing becomes second-hand by being opened. Both directions are guarded by tests for both kinds, and a sabotage forcing either kind fails them.

⚠️ **A piece of a second-hand thing is second-hand too.** The kind is inherited from what went in, so a used console does not produce brand-new controllers on the shelf. A piece may also land in a product the shop already has, rather than always making a new one — a controller out of a PS5 box wants its own row, a stick of RAM out of a PC may not.

**The balance check is the point of the whole document.** Out to the last dinar, checked on the figures actually written rather than on the input, because a check on the input can still be defeated by a rounding done afterwards. A penny of difference is a penny of profit invented by typing, and it would sit in the stock value forever with nothing to explain it.

#### Editing and deleting one

**Delete** puts everything back: the pieces come off the shelf and what they were made of goes back on. ⚠️ **What came out has to still be there** — once a piece is sold there is nothing left to take back, and the button says so rather than failing when pressed.

**Edit is a full undo and redo**, not a patch — Soran chose *"everything, including the date"*. The shelf goes back exactly as it was and the new figures are applied from scratch, so an edit can never leave half the old document behind; the document number and the row survive, so whatever points at it still points at it. `apply()` and `unwind()` are shared by create, update and delete, the arrangement `StockAdjustmentService` already uses, so the three can never drift.

⚠️ **Both dates are checked against the closed period** — the day it was on and the day it is moving to. The books close *before* a date, so a document can only move INTO them by moving earlier; a test that closes the wrong side proves nothing, which is what the first version of it did.

⚠️ **The edit form has to be able to price the thing it took apart.** That bundle's batch is empty — this very document emptied it — so the form opened with its source reading no cost at all, the remainder never reached zero and the save button never lit. The units this document consumed are added back into the list it offers, read off the movements that say exactly which batches gave up how many. Found by editing one in a browser; every test passed without it.

⚠️ **Undoing empties a batch rather than removing it**, the same as every other reversal in this shop. So an edited document leaves an empty husk at the old cost behind it — harmless, since stock value counts what remains — but a test that sums `unit_cost` across a product's batches counts it, and should ask the batch that still holds something.

#### The bug that shipped with it

⚠️ **The pieces a take-apart made said they were adjustments.** `FifoService::createBatch` chose between two words — a purchase, or else an adjustment — which was true for as long as a batch could only be born of those two. The day take-apart shipped, "else" became a lie in the one table whose whole job is to say truthfully what moved a unit: every created piece was an `adjustment` row pointing at an assembly id, so the product page looked up an adjustment that was not there, and **undoing the document could not find its own movements to reverse**.

The tests that existed could not see it. They counted the OUT side, which was always right, and read the created side's document number off the **batch**, which was also right. It took a fixture written for the delete button to find it. Every source now names itself, a test asserts both sides of a document say `assembly`, and a migration puts right the rows written in the hours before the fix — an adjustment movement sitting on a batch whose source is an assembly can be nothing else.

#### Sharing the cost out

Soran asked for both: *"type costs, with a button to fill them"*. The button shares the total by what each piece will **sell** for, and he corrects it by hand afterwards.

⚠️ **It returns a cost PER UNIT, and that is the whole difficulty.** A line of two controllers carries one cost for both, so a line total of 150,001 cannot be expressed. A first version shared out line totals and divided afterwards, stranding a dinar and handing the shopkeeper a form that **its own balance check would refuse**. The remainder is now walked back out in whole units, smallest quantity first — and with a single piece anywhere in the document, which there almost always is, it lands exactly. When it cannot, it stops short and the screen shows what is outstanding: a button that silently loses a dinar is worse than one that stops.

⚠️ The order of that walk is **only a tie-breaker** about where a few dinars sit — the walk visits every line either way. A sabotage reversing it passed, which is how that was learnt; the comment says so now, and the guard is a property test over two hundred totals and four shapes rather than one example.

**One implementation.** The share-out is a round trip to the server for a button press, because where the remainder lands is a real decision with a test behind it. A second copy in JavaScript would be the arithmetic about money written twice.

#### Two traps this screen walked into

⚠️ **`@json([...])` written inline broke the page.** Blade's paren matcher stops at the first nested `[`, and the compiled view dies with `Unclosed '['`. The array is assembled in a `@php` block and handed over as one variable. Exactly the trap already recorded under "Blade traps that fail in silence" — and caught here only because the page tests **render**.

⚠️ **`$assembly->sources` was a second relation and a lazy load.** Under `preventLazyLoading` that is a 500 on a page whose controller eager-loaded `items.product` and had every right to think it was done. `sourceLines()` and `resultLines()` read the lines already in hand.

**And the rows are a grid on a phone**, the same answer the cart row needed and for the same reason: the two figures being compared — what a piece cost and what it will sell for — cannot land on different lines. Every flexible track is `minmax(0, …)`, because a number input asks for about twenty characters and that is what cut `570654` to `57065` and pushed the remove button off a 390px screen. ⚠️ Each box also carries its own small label there, because the column header is clipped and three unlabelled number boxes is a guessing game between cost and price.

#### Selling it — the whole thing, or the pieces

*"in sale page can sale main product(What went in) or splited lines (What came out) , if sale or add to card one of 3 main or lines should lock other, now when i ASM-00001 in sale show 0 pcs Bundle Asus MotherBord B450M-KII+R5 5500 however not sale each splited lines"* — Soran, 2026-09-24.

A take-apart leaves the shop holding three sellable things — the bundle and its two pieces — and only two of them ever existed on the shelf. The till showed the third at **0 in stock** and refused it, which is a lie: the shop can hand that bundle over any time it wants, because the parts of it are sitting right there. The customer who asks for the whole board-and-CPU pair should not be told no by a system that would say yes if somebody screwed them together first.

**A recipe is a take-apart that actually happened**, not a bill of materials somebody maintains. `recipeFor()` finds the **latest** apart document naming that product as its source and reads the pieces off it. Nothing new is stored, nothing is kept in step, and a shop that never takes anything apart never sees any of this.

⚠️ **The latest one wins, and that is the point.** Split the same bundle differently next month and the till follows the new split — the old document is history, not a standing instruction. A **deleted** take-apart is not a recipe either: `unwind()` hard-deletes its lines, so there is nothing left to read. (The soft-deleted row survives; the lines do not. A sabotage that removed the line delete is what proved which of the two was doing the work.)

**How many could be put back together** is the scarcest piece: for each one, how many whole units its shelf could supply — `floor(stock ÷ what one whole needs)` — and the smallest of those. A recipe that made two bundles at once divides by two, because one of them needs half of what that document consumed. ⚠️ **And when it does not divide evenly, the answer is none** — two bundles that came apart into three boards say one and a half boards each, and there is no such thing as half a board. Offering it would have the till take two off the shelf and call the result a bundle, which is not what that document says happened. The Build screen still does it, because there the quantities are typed.

⚠️ **Putting it back together is `putTogether()`, with no special path.** The sale calls the same service the Build screen does, so the bundle comes back at the **sum of its parts** — it cannot be typed, the cost cannot drift, and the money still does not move. The whole section above stays true on the way back.

**Only the shortfall, and inside the sale's transaction.** Two on the shelf and three sold rebuilds **one**. The rebuild and the sale are written together, so a sale that fails for any reason leaves the pieces exactly where they were — there is no state where the shop has eaten its parts and has no invoice to show for it. Lines are summed by product first: the same bundle on two lines at two prices is one shortfall, not two.

⚠️ **Asked before it happens, never after.** Soran chose *"yes, but ask me first"*: the till names the pieces — *"There is no Bundle… on the shelf. Put Board, CPU back together to sell it?"* — and a shopkeeper who says no is back at the scanner with nothing changed. Taking parts off a shelf is a decision, and discovering it from the stock report the next morning is not a decision.

⚠️ **Asked from both ways in, and against the quantity the line will REACH.** Scanning a third with two on the shelf is a rebuild as surely as scanning a first with none, and typing a 3 into the quantity box is the same decision as scanning it — both went through in silence in the first version. The quantity box asks on `change` rather than `input`, or typing "10" would ask at the "1"; that is also the event the number pad's OK fires, so the phone way in is the same one. A line already agreed at that quantity is not asked twice.

⚠️ **And when more is asked for than the shelf and the pieces together could ever come to, the till states the ceiling instead of asking.** The save would otherwise refuse with **"Not enough stock: 1 available"** — true of the shelf, and wrong about this shop, which can hand over two. A shopkeeper told one sets the line to one and never learns about the second. The alert names both halves, and the box lands on the real maximum.

⚠️ **One of the whole and its pieces per cart** — *"if sale or add to card one of 3 main or lines should lock other"*. The stock would refuse the second one anyway, at the end, once the rebuild had eaten what the other line wanted. At a till that is far too late: the customer is waiting and the cart has to be unpicked to find out why. So it is said the moment it is asked for, in both directions, naming both products and which to take out.

#### The old swap screen is gone — Soran, 2026-09-25

*"remove page swaps because i use goods-back it"*.

⚠️ **It was the only one of the three that was fully redundant, and that is why it is the only one removed.** The sale-return and purchase-return create pages still do something this counter cannot: a whole invoice, or a whole purchase, several lines in one document. The swap screen did nothing `Goods coming back` does not do better, so keeping it would have meant two screens to teach, two to translate, and two that must stay true to the same rules.

What went: `swaps/create`, `swaps.store`, the controller methods and the view. What stayed: the list, the document, its note and deleting one — a swap still has to be read back and undone somewhere.

⚠️ **Nothing was left pointing at a hole.** Five places linked to that page and each now opens the counter with what it already knew: the swaps list's own button, the Find page's product-level *Came back faulty*, the Find page's per-line one (straight to `?sale_item=N&answer=same`, because a button on a line that landed on a search box would make the reader find the line they were looking at), the guide topic, and the `?` help.

⚠️ **The help moved with the flow rather than being left on a page nobody can reach**, and was rewritten for the screen that exists: three answers instead of two, a quantity on every one, and the sentence that matters — *only a swap leaves the invoice alone*. That also closes the one gap this feature shipped with: the counter had no `?` help of its own.

`/swaps/create` still answers, as a redirect, so a bookmark or a printed link does not land on a missing page. Deliberately **unnamed**: `route('swaps.create')` must fail loudly wherever it is still called rather than quietly sending a reader somewhere a button did not promise.

⚠️ **Two tests had to change for reasons worth knowing.** One asserted the reader without swap permission could not see *"the same thing again"* — and started failing the day the help arrived, on a page behaving perfectly, because the help explains all three answers to whoever opens it. It asserts on the buttons now. The other asserted a URL raw; the new one carries two parameters, and Blade escapes the `&` between them.

#### Correcting how many were swapped — Soran, 2026-09-25

*"now make swap quantity change"*.

Until today a swap could have its **note** corrected and nothing else. The comment on the controller said a different quantity was *"delete and do it again"*, which is true of what happens underneath and useless as an instruction: the shopkeeper who typed 1 for a customer who handed back 2 had to find the delete button, read a warning about un-billing a supplier, press it, walk back to the counter screen, find the invoice line again, and start over. The correction is now a number box on the document.

⚠️ **It really is delete-and-do-it-again — the screen just stops making the shopkeeper do it by hand.** `SwapService::update()` unwinds the whole swap and lays it down again at the new figure, in one transaction, on the same row: same `SWP-` number, same id, same place in the history. Three motions come back and three go out again.

⚠️ **`create()`, `update()` and `delete()` now share `apply()` and `unwind()`.** That is the whole reason a correction can be trusted: a swap corrected to two is the same code path as a swap made at two, so the two cannot drift. The test file holds exactly that sentence as its main assertion — it builds a shop, swaps one and corrects it to two, records the shelf, the invoice line, the supplier's credit, the document's cost and every movement; then wipes the trade, builds the same shop again, swaps two from the start, and requires all five to match.

⚠️ **The shelf is read AFTER the undo, not before.** Raising one to two needs a second replacement, and whether the shop has one is a question about the shelf **with the first replacement already back on it**. Asked the other way round, a shop holding exactly one spare could never correct a swap it had just made — the commonest case there is. A test holds a shop at zero on the shelf and corrects its swap anyway; a sabotage that asks the question first fails it.

⚠️ **`swaps.edit` was NOT widened, and that was the main decision.** It was sold to shops as *correct the note on a swap*. Changing a quantity un-bills a supplier, moves stock twice and rewrites what the profit report reads, so `Swap::canBeChanged()` asks for **`swaps.edit` and `swaps.delete` together** and `canBeDeleted()`/`canBeChanged()` share one private `canBeUndone()` — closed books, sold units and missing stock refuse a correction for exactly the reasons they refuse a deletion, because it *is* one. A shop that granted "edit the note" last month did not thereby grant this.

⚠️ **Refused with the reason printed, not by hiding the field.** Somebody holding only `swaps.edit` still gets the note box and a line of text saying why the quantity is not there. A form that silently lacks a field reads as a system that has forgotten how.

⚠️ **A correction is asked the same question a new swap is.** `canSwap()` still runs, so a correction cannot make a swap that `create()` would have refused — in particular the mixed line, where some units came from a purchase and some did not. Because that refusal exists, `faulty_cost` is in practice always rewritten by `apply()`; the clearing before it is a guard for the day somebody softens that refusal, and its comment says so. **An earlier version of that comment claimed `apply()` "only ADDS", a sabotage removing the clearing passed the test written for it, and the comment — not the code — was the thing that was wrong.**

⚠️ **`mostItCouldBe` on the page is counted with the swap undone too**, for the same reason as the shelf: the ceiling a reader sees is what is left of the line plus what this swap is already holding, capped by what the shelf would hold once the replacement is back on it.

#### Its guide topic — Soran, 2026-09-25

*"make guide for goods coming back page"*.

⚠️ **The topic that existed was describing a screen the shop no longer has.** `faulty-swap` told the reader that for anything other than the same product *"the screen sends you there, because that is a screen you already have"* — true of the old three-state swap page, and a lie about the counter that replaced it. A guide that describes a screen the shop has not got is worse than no guide, because it is believed.

So it is `goods-coming-back` now, **Anything coming back**, rewritten for the screen that exists: find the item; pick the paper it is on, and why the screen has to ask; the three answers and which one leaves the invoice alone; the quantity on every one of them and the three different caps; the settlement on an exchange; faulty as a tick rather than a fourth answer; what is shown greyed and why; and what a swap actually costs.

⚠️ **A screen three jobs can open earns its button on any of the three.** The topic names `swaps.create`, `sale_returns.create` and `purchase_returns.create`, and `guide/show` now asks `Navigation::allows()` rather than `hasPermission()` directly — the menu already knew how to read a list of keys as OR, and asking the same question twice in two ways is how a guide comes to offer a button the menu does not. The guard test accepts a list too, and still requires every key named to be a permission that exists.

⚠️ **The two neighbouring topics were made true rather than left alone.** *A customer brings something back* opens "start from the invoice, not from the product" — which is now only one of two ways in — so it says when to use each: the counter when you have the item, the invoice screen when somebody brings several different things back on one receipt, because that takes them all on one document. *Sending something back to a supplier* gained the same pointer.

⚠️ **A held cart comes back without the lock.** `HeldCartController::linesFor()` is shared with the purchase cart and does not carry piece lists, so a restored cart says nothing about bundles and pieces until something is scanned afresh. Nothing is written wrongly — the rebuild still runs on save, and a cart holding both a bundle and its piece is refused for want of stock with the whole transaction rolled back. The shopkeeper simply hears it a minute later than they would have.

⚠️ **Selling, not editing.** A new sale puts things back together; **editing an existing one does not**, and will still refuse a bundle it has no stock for. An edit unwinds its old lines and re-applies them, so the shelf reads one thing before that unwind and another after, and a shortfall worked out at the wrong moment is a shortfall worked out wrongly — in the one calculation that decides how much stock a shop thinks it has. The till is where a customer is waiting; the edit screen is not, and there the Build page does it in a document of its own.

⚠️ **The search only answers this when the till asks.** `rebuildable=1` is one extra pair of queries per product on the list, and every other search in the shop — the purchase screen, the find box, the label printer — has no use for the answer. A dropdown row that can be made carries its count (*"+1 if put back together"*); a row with none on the shelf and none to build stays red, as it always was.

#### One design for all three ways something comes back — Soran, 2026-09-25

*"make all three purchase-returns, sale-returns, swaps have same designs or same like one and make better ui and data statics"*.

⚠️ **They were built at three different times and it showed.** One counter starts all three documents now, so a reader arriving from it met three screens that did not look related: both return lists had a filter row and the swap list had none; both returns printed and a swap did not; both returns carried a history card and a swap said nothing about itself; and not one of the three answered the question a shopkeeper actually opens these lists with — *how much came back this month, and what did it cost me?*

**The rule this writes down: the three are one family with three vocabularies.** Same skeleton, same components, same order on the page. Only the words change, because a customer is refunded, a supplier credits, and a swap costs.

**Every list page, in this order:** the lens note · the archived notice · **four figures** · the filter row · the table · pagination. Every document page: the number, date and party in the heading · **Print** and **Delete** as the actions · the lines table with its total on the left · **two cards on the right, the money and where it went** · the reason or note · the history.

**The four figures, one shape in three vocabularies.** Each list answers the same four questions in its own words, and each figure is **of the filtered range, not of all time** — the tile says so under itself. That sentence is there because it is exactly the confusion that produced *"in services total show 290,000 … in reports show 231,000"*: a figure with no scope written next to it is read as a figure about everything.

| | Sale returns | Purchase returns | Swaps |
|---|---|---|---|
| **How many** | returns | returns | swaps |
| **How much stock** | units back on the shelf | units sent back | units handed over again |
| **The money** | refunded | credited | what it cost the shop |
| **The split** | cash out of the till, vs against what they owed | cash back, vs off what you owed | billed to a supplier, vs the shop carried it |

⚠️ **The third swap figure is the only one that is not a column sum.** A sale return's money is `total_amount`; a swap's is `Swap::cost()` — the replacement's cost less what came back for the faulty one — because **the invoice is untouched by a swap, so a swap has no total**. A tile reading the swap's sale price would be the same mistake the P&L made before `TradeProfit` learned about swaps: money the shop never made.

**What each of the three gained.**

- **Swaps** gained the filter row, the archived notice, a print view (`SWP` on paper, the same layout as `SRT` and `PRT`), a history card, and the four figures.
- **Sale and purchase returns** gained the four figures, and lost their two hand-copied filter rows to one component.
- All three gained a `Print` action on the document page and the same two-card right column.

⚠️ **The filter row is now one component, not three copies.** `<x-doc-filter>` takes the route to clear to and the document prefix for its placeholder. Three copies of a filter row is how the swap list came to have none: nobody noticed it was missing, because there was nothing it was visibly different from.

⚠️ **Archiving had to be made true before the notice could be shown.** `<x-archived-notice>` on the swap list would have read zero forever, because `Swap` did not use `HidesArchivedPeriod` — and simply adding the trait would have been worse than leaving it off: the list would hide rows that the period export had never written to a file, which is the one thing archiving must never do. So `swaps` is a sheet in `PeriodArchiveService` as well, carrying the document, the date, the invoice it is against, the product, how many, and what it cost.

⚠️ **A swap is observed now, and the reason is this week's other change.** `ActivityObserver` deliberately holds only the models worth reading back, and a swap was written once and never edited — so a history card would have read "nothing recorded yet" forever, which says the opposite of the truth. Since a swap's quantity can be **corrected**, there is now something to record: who changed it from one to two, and when. `replacement_cost`, `faulty_cost` and `purchase_return_id` are noise columns for this model, exactly as `products.quantity` is — `apply()` writes them on the same save every time, and without that they would post an "update" entry a millisecond after every "create".

**Not done, and deliberately.** Section 9 asks for an **Export CSV** on every list and these three still have none — but neither does any other transactional list in the shop, so it is a decision about all of them rather than about these, and doing it for three would make the family *less* like the rest. The period export already writes all three to CSV.

### The two sheets that answer "is this right?" — Soran, 2026-09-25

*"lyes make fifo audit, and other report just show fully where profit are come in to shop, not problem if need more A4 pages"*.

The summary sheet answers **how much**. These two answer **from what** and **can I trust it**, and they exist because the week before, a figure that was right looked wrong and a figure that was wrong would have looked right.

#### Where the profit came from — `reports.profit`

Six sections, several pages, nothing summarised away:

1. **The chain**, in the order the arithmetic runs — sales, returns, revenue, cost of sales, gross, discounts, write-offs, faulty replaced, expenses, net.
2. **The three trades** — stock, second-hand, services, with their margins side by side.
3. **Every category.**
4. **Every product that sold**, richest first, with the share of the month's profit each one carried.
5. **Every invoice line in the period** — date, document, customer, product, quantity, price, revenue, FIFO cost, profit. Suppressed with `?lines=0` for a shop with a very long month.
6. **What came off the profit**, itemised: each write-off, each swap, each expense.

⚠️ **EVERY LEVEL ADDS UP TO THE ONE ABOVE IT, AND A TEST HOLDS IT THERE.** A breakdown that does not sum to its own headline is worse than no breakdown: it hands a shopkeeper two figures for one month and no way to choose between them — which is precisely the trouble that started this work. `ProfitBreakdownTest` sums the products against the whole shop, the categories against the products, and the individual invoice lines against both.

⚠️ **The swap is the one figure that belongs to no line**, and the sheet says so in words at the foot of section 5. The invoice was never touched, so no line can carry it — the shop-wide cost is the lines plus the swap, and that sentence is the whole reconciliation between the deepest level of the sheet and its top.

⚠️ **One query per figure, never one per product.** A shop with two thousand products asking `TradeProfit` two thousand times would time out before it printed anything.

⚠️ **It could not be printed for any month with an expense — found 2026-12-15, fixed 2026-12-18** (Soran: *"Start problem 2"*). Section 6 read `$expense->note`; the column is `notes`, and the model is strict, so every period with an expense ended in an error page. On Soran's own backup that was every month from August to November. It had been so since the sheet was built on 2026-09-25: its tests only ever opened periods with no expenses. Each expense now shows as it does on the expense list: its **title**, what the money went on, with the notes under it when there are any. A test prints a period with an expense in it.

#### The FIFO audit — `reports.fifo`

⚠️ **This is the audit for a fault that leaves every screen agreeing.** When MySQL was rewriting `received_at`, FIFO became "least recently touched first" and sales took the wrong layer — and afterwards *nothing disagrees*. The movement says what it cost, the report sums the movements, the product page reads the same rows. `AccountingAgreesTest` cannot see it, because there is no disagreement to see. Only replaying the history in date order can.

So `FifoAudit` walks every movement the shop has recorded, holding what each layer had left, and lists any outbound line that took a layer while an older one still had stock **on the same shelf**. The sheet gives the document, the product, the layer taken and the layer that should have been taken with their dates and costs, and what the difference did to reported profit.

⚠️ **It changes nothing, and the sheet says so.** Re-costing a sale that has already been reported would move profit between months that have been read and perhaps closed — history rewritten to make a report tidier. This shop's rule everywhere else is that a correction is a new forward document, never an edit to what happened. The audit reports; the shopkeeper decides.

Four things it deliberately does not call a fault, each written on the sheet itself:

- **A supplier return.** It comes off the batch that purchase created, by name and on purpose — those goods go back to that supplier, not the oldest ones the shop happens to hold. Auditing it against FIFO would flag every single one.
- **A layer in another room.** The till sells one room, so stock in the back was never a choice it had. Replaying across rooms would report a finding on every shop with a second store.
- **The shelf.** The same units left the shop either way; what differs is which layer each sale was charged to.
- **Paperwork caught up late.** Read in date order, a sale entered a week afterwards can show as skipping a layer that had not yet been entered.

⚠️ **Replayed in the order things HAPPENED, never by row id**, and a test exists that can tell the two apart — a fixture where the later-dated sale is typed first, so an id-ordered replay reports the wrong line. The first version of that test could not: every fixture had ids ascending with time, and a sabotage swapping the ordering passed. The same sabotage now fails.

#### A name on a walk-in sale — Soran, 2026-09-27

*"in sale i need type name person -> just for cash customer -> click on check box show input customer name … this is not stored customers -> just like an note for invoices"*.

⚠️ **It is a note, not a customer, and the difference is the whole feature.** A walk-in who gives a name is not an account: no balance, no history, nothing to owe. Creating a `customers` row for every one of them would fill the customer list with people who bought a cable once, and each would carry a balance the shop then has to reconcile forever.

So it is one nullable column on the sale — `walk_in_name` — written on the invoice and nowhere else.

⚠️ **Only on a Cash Customer sale, and the server enforces it.** A named customer already has a name; a second one on the same document is two answers to one question. The checkbox is hidden for anybody else, and `SaleService` drops the value rather than trusting the form — a hidden field is a suggestion, never a rule.

⚠️ **It is opt-in behind a tick, because the till is a hundred-times-a-day screen.** A permanent extra box is a permanent extra thing to tab past for the shopkeeper who does not want it, and the overwhelming majority of walk-ins have no name worth writing.

**Where it appears:** the invoice's own page and its printed sheet, beside *Cash Customer* rather than instead of it — the sale really was to the walk-in account, and a document that hides that would misrepresent whose balance it touched. The sales list shows it the same way, and the list's search matches it, because *"who bought one of these"* is the question that search exists to answer.

⚠️ **Re-read on every edit, or it would outlive the sale it belonged to.** Left out of `update()`'s signature the name would survive a change of customer, and an invoice moved onto a named account would keep a stranger's name printed on it. Moving a sale off the Cash Customer clears it.

⚠️ **The box is emptied when it is hidden, not merely hidden.** A name typed for a walk-in and then orphaned by a change of customer would post anyway — the server drops it, but the shopkeeper would never have seen it go. It is cleared where they can watch it happen.

**Driven in a browser, because the showing and hiding is JavaScript:** the tick appears for the Cash Customer with its box closed · ticking opens the box · choosing a named customer hides the block and empties the field · and a sale saved with a name reads *"Cash Customer · Ahmed the plumber"* on the document.

#### Shop health: one page that checks the whole machine — Soran, 2026-09-27

*"can add diagnostic section to full check system health -> Accounting, Licence, Storage, Codebase, numbers..... full check"*.

⚠️ **Half the shop's diagnostics existed and he could never see them.** `Settings → Data check` put seventeen accounting checks on a web page. Everything else — the licence, the folders, the compiled assets, the database driver, the recent errors — lived only in `php artisan shop:doctor`, **a terminal command, on cPanel shared hosting, for a shopkeeper**. It may as well not have existed.

So the page becomes **Shop health**, in sections:

| Section | What it answers |
|---|---|
| **Accounting** | the existing seventeen, untouched — do the records still agree with one another |
| **Licence** | is one required, is it valid, how long is left, does it name this host |
| **Storage** | is there disk left, can the shop write, when did a backup last run, how big is the log |
| **Codebase** | is every migration run, are the compiled assets present AND current, what PHP is this, are the caches sane |
| **Numbers** | how big the shop actually is — products, documents, movements, batches — which is the first thing anybody asks when something is slow |

⚠️ **`ShopHealth` is where the checks live, and `ShopDoctor` reads it.** The command keeps its terminal output and stops holding its own copy of the answers. **One implementation, two ways to read it** — the same rule `DocumentProfit` was extracted under an hour earlier, and the rule this shop keeps learning: a second copy is how two screens come to disagree.

⚠️ **The same check shape as the accounting checks, so the page renders one thing.** Every check returns a key, a label, a severity, the sentence that says why it matters, and its examples — and `attempt()`'s promise is kept: **a check that throws costs you that check, not the page.** A diagnostics page is the last page in the shop allowed to answer with a stack trace.

⚠️ **Numbers is not pass-or-fail and is not pretended to be.** A shop with two hundred thousand movements is not *wrong*; it is large, and that is the answer to "why has this got slow". It renders as a plain table, with no tick beside it.

⚠️ **Read-only, like the page it grew from.** It reports and does not touch. Where a safe repair already exists — *Recheck stock*, *Run a backup now* — the finding links to it rather than doing it, because the difference between a cache to rebuild and two records that cannot both be right is the judgement a person has to make.

#### Profit, per invoice and in total — Soran, 2026-09-27

*"can explane this profit tile before create"* … *"ok, and have profit in sales/70 or sale history page, profit per inv"*.

Explained first, then built: a **Profit** tile over the sales list, a **Profit column on every row**, and a **What this invoice earned** card on the invoice's own page. All three read one calculation.

⚠️ **`DocumentProfit` is an EXTRACTION, not a new sum.** `ReportController` held `costPerDocument()` and `costReturnedPerSale()` privately and the sales report has used them since it was built. They moved to `App\Support\DocumentProfit` and the report now calls the same code. **A second implementation of profit is how this shop came to have two clocks**, and the answer to "put profit somewhere new" is always to extract, never to write it again.

⚠️ **This is the cohort clock and the label says so.** *"Profit on these invoices — after FIFO cost, including anything returned against them since."* Over a window holding both a sale and its return it agrees with the reports page exactly; on a single day it need not. Measured on the dev shop: all time **20,300** both ways, 25/9 alone **14,300** here against **24,800** there. Both right, answering different questions — and an unlabelled scope is the fault that cost this shop two days.

⚠️ **THE SAME BUG, A FOURTH TIME, CAUGHT BECAUSE HE ASKED TO SEE IT FIRST.** The first tile read **43,300** on a shop that had made **20,300**. It subtracted what a return **credited to a balance** — and that return was refunded in **cash**, which credits no balance at all, so 23,000 of returned goods never came off. Revenue is the invoices less the **returns' own totals**, which is what the sales report's foot has always printed. The balance credit is still right for *Still due*, because a cash refund genuinely does not reduce what somebody owes: two figures, two purposes, and they are not interchangeable.

⚠️ **The rows add up to the tile, and a test holds them there** — with a return in the fixture, because without one the tile and the rows agree however either is written and the sabotage walks through.

⚠️ **Four queries a page, never four a row.** `perSale()` gathers the whole page at once, the same rule `ProfitBreakdown` follows.

⚠️ **Masked outright, never marked up.** `cost_seen()` inflates a cost by the reader's percentage — right for one price on a product page, wrong here, because a marked-up cost makes a **plausible profit that is not the shop's**. Anyone who is not on `COST_REAL` sees `*****` on the tile, on every row and on the invoice page. A figure that is quietly false is worse than one visibly withheld.

**Purchases keep their four.** Nothing is earned by buying, so there is no profit to show — the two lists stop being identical, and that is the honest answer rather than a tile invented to match.

#### The sales and purchase lists got the four figures too — Soran, 2026-09-26

*"and for sales, purchases"*.

Both already had a primary button and a filter row richer than the goods-back lists' — a customer or a supplier, a status — so **the filter row stays as it is**. The family is about the ORDER of the page and the figures over it, not about every list asking the same questions. What they were missing was the strip.

| | Sales history | Purchase history |
|---|---|---|
| **How many** | Invoices | Purchases |
| **The money** | Sold (`total_amount`) | Bought (`grand_total`) |
| **Settled** | Paid | Paid |
| **Outstanding** | Still due | Still owed |

⚠️ **`grand_total` on purchases, not `total_amount`.** The discount comes off the invoice and the list's own column reads the grand total; a tile on the other field would sum to more than the rows beneath it.

⚠️ **There is no `amount_paid` column, and a first version summed one** — every Paid tile read a confident zero. What has been paid is the payments **netted**: money the other way is money handed back across the counter.

⚠️ **`payable_type` holds the morph alias, not the class name** — the same trap the sale-return list fell into the day before, walked into again one day later. It is the single most repeatable mistake in this codebase: `getMorphClass()`, never `::class`.

⚠️ **A return credits a document as surely as a payment settles it.** `Sale::amountDue()` subtracts both, so the strip does too — a tile that forgot the credit would print a bigger figure than the Due column directly underneath it, with nothing on the page saying which to believe. That is the shape of every accounting fault found this week, and it has its own test: an invoice part-paid and part-returned, with the tile required to equal the sum of the rows.

**No profit tile, and that is on purpose.** Profit needs the FIFO cost of these particular documents, and the shop already holds that arithmetic in two places — `TradeProfit` for a period, the sales report for a set of invoices. ⚠️ A third copy on a list screen is exactly how the shop came to have two clocks. If these lists should carry profit, the existing calculation gets **extracted**, not written again.

⚠️ **One sabotage survived and taught something.** Dropping `customer_id` from `isFiltered()` changed nothing about the figures — they follow the query whatever that method thinks — so the test passed. It only changed the **sentence**, from *"only what the filter below is showing"* to *"everything on this list"*. A strip counting one customer while claiming to count everything is the unlabelled-scope fault that started this week, so the test reads the sentence now as well as the numbers.

#### The two return lists got the way in they were missing — Soran, 2026-09-26

*"make purchase-returns and sale-returns like swaps ui page, have statics and have button like Swap faulty item in both"*.

The figures and the filter row arrived the day before. What was still missing was the **way in**: both return lists had an empty `@section('actions')` while the swaps list carried a primary button, so the two of them read as history you could look at but not add to. Their empty states said *"No returns yet. Start one from a document"* — which names neither the document nor where to find it.

| | button | icon |
|---|---|---|
| Sale returns | **Take an item back** | `arrow-return-left` |
| Purchase returns | **Send an item back** | `arrow-return-right` |
| Swaps | *Swap a faulty item* (already there) | `arrow-left-right` |

Each icon is the one that list already wears in the menu, and each label is the counter's own sentence for that answer — *"Swap it, take it back from the customer, or send it back to the supplier."*

⚠️ **All three go to the counter, not to a form of their own.** `goods-back` asks the one question for all three documents, and the create pages still answer at their old addresses for anything bookmarked. A second way in would be a second screen to teach, translate and keep true — the reason the old swap screen was removed in the first place.

⚠️ **The empty state offers it too**, and only to somebody who may actually create one: the button is gated on `sale_returns.create` / `purchase_returns.create`, not on the `view` key that got the reader onto the page.

⚠️ **Two of the three tests written for this passed their own sabotages, and the reason is worth keeping.** The menu links to the counter from *every* screen in the shop, so `assertSee(route('goods-back.index'))` is true of a page with no button at all — hiding the button with `d-none` walked straight through it. And asserting the label is "somewhere on the page" cannot tell the heading's button from the empty state's, so emptying the middle of the screen also passed. The tests count **primary anchors to the counter carrying that label**: exactly one on a list with rows, exactly two on an empty one.

#### ⚠️ "i fell profit is wrong" — Soran, 2026-09-26, and the profit was right

He sent four sheets for **2026-09-01 → 2026-09-26** and said the profit felt wrong. It was not. Every figure on every sheet reconciles, and the audit below is written down so the next doubt starts from a checked baseline instead of from nothing.

| | |
|---|---|
| Sales | 3,246,750 |
| Sale returns | −289,000 |
| **Revenue** | **2,957,750** |
| Cost of goods sold | −1,824,774 |
| **Gross profit** | **1,132,976** |
| Expenses | −95,000 |
| **Net profit** | **1,037,976** |

What was checked, and agreed to the dinar: the summary sheet, the profit sheet and the reports page tiles print the same four figures; the sales sheet's own foot (41 sales, 3,246,750 / 2,926,750 paid / 320,000 owed / 1,132,976) matches the chain; the three trades sum to revenue, cost and gross; the six categories sum to the same; the product list sums to the same; `Products 104` equals the four stock categories' 64 + 29 + 8 + 3.

**Two things on the sheets that look like faults and are not.**

- **`Car Holder Sikenai XO-65 — sold 1, revenue 0, cost 5,000, profit −5,000`.** On `INV-00026` the line really is `1 pcs × 0`. He gave it away with the sale, and the sheet is telling him a freebie still costs 5,000. ⚠️ Worth keeping exactly as it is: the alternative is a giveaway that costs nothing on paper, which is how a shop loses money it never sees.
- **`Faulty goods replaced — 0`.** There is no `SWP` anywhere in the period. The line is right, and the swap work of 2026-09-25 is not implicated in anything here.

#### ⚠️ The shop had two clocks, and three reports were reading both at once — Soran, 2026-09-26

*"before push i let you my fell, 24/9 to 24/9 and 25/9 to 25/9 and both"*. He read one shop three ways. **The two days added up. Neither day agreed with itself.** He was right, and this is the most serious accounting fault found so far — more serious than the one that started the week, because nothing disagreed at the level anybody normally looks.

**There are two legitimate clocks, and both are worth having.**

- **The period clock** asks *what happened between these dates*. A sale on the 24th is the 24th's revenue; its return on the 25th is the 25th's refund. `ReportController::profit()` — the chain in section 1 and the four tiles on the reports page — has always been on this clock, on both sides of the subtraction.
- **The cohort clock** asks *how did the sales made between these dates turn out*. The return comes off the 24th whenever it was written. The sales report is on this clock and says so in its own subtitle.

⚠️ **`TradeProfit` was on neither.** Its revenue subtracted `sale_items.quantity_returned` — **a current-state column with no date on it** — while its cost subtracted only the return movements whose `occurred_at` fell inside the window. One half of the subtraction landed and the other did not. On his 24th that produced revenue already net of a refund that had not happened yet, against a cost that had not been credited: a figure belonging to no clock at all.

His 24th, three ways: the tiles said **24,800**, the sales report said **14,300**, and sections 2–5 of the profit sheet would have said **1,800** — a sheet contradicting its own headline three lines down.

⚠️ **It hid because every total was right.** The two days still summed to the two days together; the month still summed to the month. Only a window with a sale on one side and its return on the other was wrong, and then only when read alone. **Every figure ever checked here had been checked over a window holding both documents** — including the whole-September audit done the same morning, which is why that one came back clean and was clean.

**Four places carried it**, not one:

| | what it feeds | what it did |
|---|---|---|
| `TradeProfit::between()` | section 2, the services and second-hand pages | revenue undated, cost dated |
| `ProfitBreakdown::byProduct()` | sections 3 and 4 | same |
| `ProfitBreakdown::lines()` | section 5 | same, per line |
| `DailyTotals::forProduct()` | a product's own chart | same — and there it bent the **shape of the week**, not a total: a unit sold Monday and returned Friday vanished from Monday's bar, so a busy Monday read quiet |

All four are on the **period clock** now: returns subtracted by the **return document's own date**, matching what section 1 has always done.

⚠️ **Section 5 gained rows it did not have.** A refund against a sale from before the window has no line in "every line sold in the period" — so the deepest level stopped adding up to the top, which is the one thing that sheet promises. Those refunds now appear as their own rows, marked *"returned this period, sold before it"*, because an invoice dated before the sheet with no explanation reads as a fault.

⚠️ **Two report feet were mislabelled and are fixed with it.** The sales and purchases sheets footed their returns as *"Returned in this period"* while showing everything returned against those documents **since** — so his 24th showed 23,000 "returned in this period" for a return written on the 25th. They say *"Returned against them since"* now, which is what the subtitle above them already promised.

⚠️ **`topProducts` on the summary is on the same clock too.** It is a ranking rather than a reconciled total, so it was not wrong in the same way — but two lists of the same ten products ranked on two different clocks, with nothing saying why, is how this whole week started.

⚠️ **And one figure on the same page was arithmetic on a loss.** Section 4's *Share* column divided by `max(1, total profit)`. A day holding nothing but a refund has a negative total, so it divided by 1 and printed **−1,050,000%**. A share of a loss is not a share: the column prints `—` when the period did not make a profit to take a share of. It was found by looking at the fixed page rather than by a test, which is the argument for always opening the thing.

**The two clocks still differ on purpose, and that is not a bug.** The sales report and the profit report can print different profit for one day, because they answer different questions. Over any window holding both a sale and its return they agree exactly.

**His own two days, before and after:**

| | tiles (always right) | sections 2–5, before | sections 2–5, after |
|---|---|---|---|
| 24/9 alone | 54,000 · 29,200 · **24,800** | 31,000 · 29,200 · **1,800** | 54,000 · 29,200 · **24,800** |
| 25/9 alone | 32,000 · 5,500 · **26,500** | — | 32,000 · 5,500 · **26,500** |
| both | 86,000 · 34,700 · **51,300** | 86,000 · 34,700 · **51,300** | unchanged |

Reproduced in the container on his exact shape before anything was changed: **1,800 against a headline of 24,800, on the same sheet.**

#### ⚠️ The FIFO audit was double-counting a shared older layer

Found while checking the sheets above, and it is a real fault in a report he reads.

His audit listed four lines and headlined **6,650**. Two of those lines — `INV-00027` and `INV-00036`, same product, same day — each said they should have taken batch **#232**, and each said **"1 left"**. One unit cannot be the layer two sales should both have taken: had the first taken it, the second would have found it empty and taken exactly what it took. Dropping the duplicated 3,000 brings it to **at most 3,650**, and possibly lower — ⚠️ the exact figure cannot be worked out by hand from the sheet, because the second ledger also spends on his *correct* sales, and one of those may already have taken #232's last unit in the FIFO world. The page computes it; arithmetic on the printed rows cannot, which is the whole reason the fault existed.

⚠️ **The cause is that the audit had only one ledger.** `replay()` held what each layer actually had left, and asked at each outbound line "was there an older layer with stock". Every row it produced was true. But the layer it named was never *spent* — nothing in the replay represented the world where FIFO had been followed — so the same last unit was offered to every sale that passed it, and the money total added each one.

**The fix is a second ledger.** `$ideal` starts identical, and every outbound FIFO line consumes from it oldest-first, whether or not that line is a finding. What it would have cost is compared with what was charged, and that difference (`countable`) is what the headline sums.

⚠️ **It spends on the lines that were RIGHT as well**, and that is the part a first attempt gets wrong. A ledger that only moves when the audit complains is not an alternative history, it is the same history with holes in it — still holding units a correct sale had already sold, and so forgiving a later line that really did cost money. A sabotage that skipped the correct lines passed the first version of the test; the fixture now sells one unit correctly before the dates break.

⚠️ **The per-line column is unchanged and still does not add to the headline**, because every row in it is true and dropping rows would hide real findings. So the sheet says it in words when the two differ — *"Adding the column below comes to 6,650, which is more than the shop lost"* — and the table's foot prints the **column's** own sum, so a reader who adds the rows lands on the figure printed under them. Three numbers with a sentence joining them beats two numbers and a reader guessing.

⚠️ **None of this changed his profit.** The FIFO audit reports and alters nothing, by design — so the 1,037,976 above stood before the fix and stands after it. What was wrong was the size of a scar, not the books.

### ⚠️ "I detect some wrong Accounting" — Soran, 2026-09-25

*"in services total show 290,000, in find show wrong data !!!, in reports show 231,000 service !! that is wrong, i have afraid for all another Accounting that i depend it"*.

**Every figure was right. Not one dinar was wrong, anywhere.** What was wrong is that three screens answered three different questions and none of them said which — and from the outside that is indistinguishable from a broken till. It is worse than being wrong: a wrong number can be corrected, a mistrusted one cannot, and the whole reason this system exists is that its owner checks it weekly.

| Screen | What it was counting | What it said it was counting |
|---|---|---|
| **Services** | every service ever sold | *Sold · Earned* |
| **Profit report** | this month to today | *Sold · Revenue* |
| **Find → product** | all time above; **the last 8 invoices** in the table below | nothing at all |

So "37 sold, 290,000" and "28 sold, 231,000" were both true, of different months, and the 9 units and 59,000 between them were August. And a product page reading *"Sold, all time: 11"* over eight rows invited exactly one conclusion: three sales have gone missing.

#### What was checked before anything was changed

The accusation was taken at face value and the arithmetic audited end to end, on a shop built with every awkward shape in it — two months of trade, two FIFO layers, a return, a swap, a service with no cost. Every figure was asked down every route the shop offers:

- the Services page's own SQL, `TradeProfit`, and raw joined SQL — **identical**, all time and per service
- every cached customer and supplier balance against the ledger rows that made it — **identical**
- every product's cached quantity against its own movements; the batches against the movements, in units and in value — **identical**
- the profit report's three kinds against the whole shop, and each row's own `revenue − cost = profit` — **identical**
- every invoice's total against the lines it is made of — **identical**

**Nothing was wrong with the books.** The fix is in what the pages say about themselves.

#### What changed

**The Services page takes a period**, defaulting to this month, with the dates printed above the table in words — the same two boxes and the same default the second-hand book and the profit report already had. It was the only money screen in the shop without one. *All time* is a link beside it rather than the silent default it used to be.

**The profit report's card carries its own dates**, not only the page header, because that table is read against other screens and a figure compared with another figure has to say what it is counting.

**The Find page says when a list is not the whole list** — *"the last 8 of 12"* — so a short table can never again read as a complete history sitting under an all-time total.

#### ⚠️ `AccountingAgreesTest`, which is the real answer

A page that says what it counts can drift again tomorrow. So the audit is now a test, and it is the one to read first when any figure is ever doubted again: it builds the shop with the history, asks the same question down every route, and fails if any two routes disagree by a single dinar. **Where two screens answer the same question they must give the same number; where they answer different questions, the difference must be the period and nothing else** — all time minus this month has to equal exactly what went before, with nothing leaking in.

⚠️ **A failure in that file is never cosmetic.** It means two screens are telling a shopkeeper different things about the same money.

⚠️ **One of its guards was written wrong first, and the sabotage found it.** The swap test summed the swap's own movements and compared them with the swap document — two readings of the same two rows, which agree whatever the profit report does with them. Deleting the swap term from `TradeProfit` walked straight through it. It now rebuilds the cost of sales *without* the swap and requires the report's own figure to be exactly that much higher, and the same sabotage fails it.

### One counter for everything that comes back — Soran, 2026-09-25

*"i want one page for all but at deferent document number PRT, SRT, SWP or any ... open page -> select item (by smart search) -> show swap because faulty, return from customer, return to supplier"*.

Three screens existed and each was correct on its own. The problem was never the mechanisms; it was that a shopkeeper with a customer in front of them had to decide **which of three menu entries this afternoon belongs to** before they could start. **Goods coming back** is the one door: find the item, pick the paper it is on, say what the customer wants.

⚠️ **THE PAGE HAS NO DOCUMENT NUMBER OF ITS OWN.** It issues `SWP`, `SRT`, `PRT` — or the pair the answer needs — from the counters that already exist. No new table, no new kind of record, and the three services are called exactly as they were. Nothing is written until a button is held, so all three answers can be looked at and walked away from.

#### Why there is a middle step

A product on its own cannot be acted on. A sale return gives back **that invoice line's** price and puts stock into **that line's** batches; a purchase return comes off **that purchase's own** batch. So the search finds the product and the page then shows both lists at once — invoice lines that still have something to come back, and purchase lines whose units are still in their batch. Which list the row came from decides which answers exist.

⚠️ **The suggestion answers the question before it is chosen.** Each row carries what is actually possible — *"3 sold can come back · 40 bought can go back"* — so somebody who scans the wrong thing learns it from the list rather than two clicks further in.

⚠️ **Two caps on a supplier return, and the smaller one wins.** A purchase line counts what has been sent back; the batch counts what is physically left. A line that bought ten and sold ten still reads ten unreturned on its own record while its batch is empty — so the row carries both, offers the smaller, and says which one bit. Shown and refused, never hidden: the reason is the thing that tells the shopkeeper what to do instead.

#### The three answers, and what each does to the invoice

| What the customer wants | Document | The invoice |
|---|---|---|
| **The same thing again** | `SWP` | **not touched** |
| **A different product** | `SRT` + a new `INV` | line drops, new invoice |
| **His money back** | `SRT`, and `PRT` when faulty | line drops |

⚠️ **Only the first can leave the invoice alone, and the reason is arithmetic rather than taste.** A same-product swap is still true word for word: he bought a charger and owns a charger. The moment he walks out with something else it is not — and the damage is not cosmetic. `TradeProfit` reads revenue off the sale lines **product by product**, so a charger line left at 18,000 would keep money that actually bought a power bank. Wrong in the one calculation the shop is judged by, and invisible, because both products still add up to the right total.

So an exchange changes the lines: `ExchangeService` writes a sale return for what came back and a **new invoice** for what went out, in one transaction, both or neither. Soran chose a new invoice over a line added to the old one: a September invoice growing a line in October moves money into a month it was not earned in and can reopen a closed period.

⚠️ **THE NEW SALE IS WRITTEN FIRST, AND THAT ORDER IS THE WHOLE SETTLEMENT.** A sale return posts its refund against what the customer owes and hands back only what will not fit — `LedgerService::post` returns the rest as `unapplied`. With the new sale already on the account, the credit for the old item lands on the new charge and the customer settles the difference, which is what an exchange **is**. Written the other way round the refund walks out of the till as cash and the same customer hands it straight back: two movements for a trade in which money may never have changed hands at all. A sabotage reversing the order leaves 18,000 sitting on an account that should be square, and the cheaper-product test catches it.

⚠️ **A walk-in is two movements, and has to be.** Section 4 refuses a system customer who has not paid in full, so the till takes the new price in and gives the old one back. It nets to exactly the difference the screen showed — the drawer is right, the books are right, and Soran only ever types one figure.

⚠️ **The same product is refused here.** That is a swap, and routing it through an exchange would change an invoice that had no reason to change, and tell a different story about the same afternoon on two documents instead of one. The search excludes it and the service refuses it, because a URL can be typed.

#### Quantity on everything

*"should have qty to both PRT and SRT, i sale 3 charger then customer return 1 because dont need this 1"*.

Three sold and one coming back is the ordinary case, not the rare one. Every action takes a quantity, and the cap is a different question each time: what is still returnable on the line, what is on the shelf to hand over, what is still in the batch. The figure at the foot of each card follows the box as it is typed — quantity times price, which the server recomputes and re-checks on arrival. The screen keeping up with the keystrokes, not a second opinion about money.

⚠️ **Faulty is a tick, not a separate answer.** *"He just did not need it"* is a plain `SRT` that goes nowhere near a supplier. Ticking **faulty** writes the `PRT` in the same transaction, at the price that supplier was paid. Both the money-back card and the exchange card carry it, because an exchanged item can be faulty too.

#### What it replaces, and what it does not

New swap, new sale return and new purchase return all lead here; the three lists stay in the menu as history with their documents, delete and edit untouched. Their own create pages still answer at their old addresses so nothing bookmarked breaks.

⚠️ **One product at a time, by construction.** Searching by item finds one line, so a customer bringing back three different things from one receipt would make three documents. The invoice's own return screen still does whole invoices in one go, and the card links to it by name when the invoice has more than one line. Shown only where it helps: a one-line invoice has no other lines to offer.

⚠️ **No services** — Soran, 2026-09-25: *"no service"*. A repair or a fitting fee has no stock to move, so two of the three answers could never apply and the third is the sale return screen's own job.

⚠️ **`SwapService::canSwap()` was extracted for this page and is asked twice on purpose.** The screen asks before it draws the button; `create()` asks again inside the transaction. Between the page loading and the button being held somebody else may have sold the last one, so the reason is computed twice and never cached — the same shape `canBeDeleted()` already uses.

**The door opens on any of the three keys.** `EnsurePermission` already treated several keys as OR; `Navigation::allows()` now does too, for a list rather than a string. A shopkeeper who may only send goods back to a supplier still needs the door, and must not be shown the two cards they could never press — written as a list rather than an invented `goods_back.view` that nothing would ever check.

### ⚠️ MySQL was rewriting the FIFO order — Soran, 2026-09-24

**Found in his own shop, from the screen.** He swapped a cable and the replacement came off the **newer** batch while 29 units sat in the older one: *"this Sale INV-00054 #345 line must user old batch are 128 ... because have 29 remaining on old batch"*. Then the sentence that solved it: *"and this 2026-09-24 10:26 date times is wrong!!"* — both batches were showing the same timestamp, minutes old, while their own movements still read 2026-08-24 and 2026-09-06, and the adjustment documents behind them read August too.

⚠️ **The first `TIMESTAMP` column in a MySQL or MariaDB table that is NOT NULL and carries no explicit default is silently given `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`.** The rule is decades old and on by default in MariaDB. `$table->timestamp('received_at', 6)` emits exactly such a column — checked by compiling the blueprint against the MySQL grammar rather than assumed:

```
create table `stock_batches` (… `received_at` timestamp(6) not null, `created_at` timestamp null, …)
```

So **every sale, return, swap and adjustment that changed a batch's `quantity_remaining` also reset its `received_at` to that moment.** `StockBatch::scopeFifoOrder` sorts by that column. FIFO had quietly become **"least recently touched first"** instead of "oldest first" — the wrong cost on the wrong sale, in the one calculation the shop is judged by, and the one thing Section 5 exists to get right.

It is exactly reproducible from his data: batch #128 was last sold from on 14 September, so its date became the 14th; batch #345 arrived on the 6th and had not been touched since. On the 23rd, `6 Sep < 14 Sep`, so the till reached past 29 older units for the dearer layer.

⚠️ **Not one test could see it, on either driver.** The suite runs on SQLite, where `timestamp` is a column like any other. The CI matrix *does* run MariaDB — and passed, because nothing had ever asked whether a date survives an update to its row.

**The fix is the column type.** `DATETIME` has no auto-update behaviour, no timezone conversion in or out, and no 2038 limit; it is what a business date should always have been. All eight of the shop's business dates change, not only the one that bit — `repairs.received_at` is rewritten by every status change, `swaps.swapped_at` by the service's own second save, `payments.paid_at` and `stock_adjustments.adjusted_at` by any edit.

**And the FIFO order is repaired on deploy.** The truth was never lost, only misfiled: a batch is created with a movement in the same breath and from the same value, and movements are inserted and deleted but never updated, so the auto-update never touched them. The migration reads each batch's creating movement and puts the date back, counting them out loud as it goes. ⚠️ **Transferred batches are left alone** — `TransferService` deliberately carries the source's `received_at` so moved stock keeps its age, and repairing those from their own inbound movement would make old stock look new, which is this same bug pointing the other way. ⚠️ **`repairs.received_at` cannot be repaired**: nothing else recorded it, so a job edited since it was taken in has lost its true take-in time. Adjustments and payments were spared in practice, because nothing updates those rows in the course of trading.

**A past sale is not repaired, and must not be.** `INV-00054` will say batch #345 forever, because that is what the till really consumed and what was really costed — 2,500 rather than 2,475, twenty-five dinars on one cable. Rewriting a movement would falsify the audit trail to hide a bug, and the money was counted into that day's profit already. **The dates are the setting; the movements are the history.** The repair touches only the setting.

**`stock:repair-batch-dates` is a command, not only a migration step.** A migration runs once and is never looked at again; this runs on a shop whose FIFO order is already wrong, so it has to be re-runnable, readable with `--pretend`, and — the part that matters — testable. It is safe to run twice: a batch already carrying its movement's date is left alone.

⚠️ **It reads the movement that CREATED the batch, not the latest one.** A batch gathers more positive movements over its life — every sale return puts units back into the batch they came from — and reading the newest would age the batch forward to the last time something came back into it: the same bug, rebuilt by the thing meant to cure it. A test with one movement per batch cannot see the difference, and the first three walked through that sabotage.

⚠️ **And the migration calls it SILENTLY.** The first version handed it a real console and printed what it had repaired, which read well by hand and **broke six tests**: `shop:update` runs migrations and prints JSON, and a migration writing to stdout corrupts it. The shopkeeper's own update would have failed on the very deploy this migration exists for.

**Two guards, because one was not enough.** A schema test asserts every one of the eight columns is `datetime`, and skips on SQLite where the question is meaningless. A behavioural test sells twice from a two-batch product and asserts the older batch is drawn on both times — the exact shape of what Soran saw. ⚠️ That one was **verified to discriminate rather than assumed to**: this container cannot run MariaDB, so the auto-update was reproduced with a throwaway SQLite trigger, under which the test fails on its first assertion.

### Undoing a swap, and a faulty unit with nowhere to go — Soran, 2026-09-24

*"add delete or edit options for swaps"*.

**Delete undoes the whole thing, backwards through what making one did.** The supplier is un-billed, which puts the faulty unit back into its batch; then both swap movements come off, which takes that unit out again and puts the replacement back on the shelf; then the invoice line may be returned again.

⚠️ **The order is the whole of it.** The movement removed second is the one that put the faulty unit into its batch, and it cannot come off a batch that has not got it — so the purchase return has to go first. Reversed, it refuses with "not enough in the batch" on a swap that is perfectly undoable, **but only when that batch has been emptied**, which is why an ordinary fixture cannot see the difference: the first sabotage of this passed and proved nothing. The test that guards it makes the faulty unit the last of its own batch and takes the replacement off another one.

⚠️ **`swaps.edit` is the NOTE and nothing else.** A swap is a fact about a physical handover: a different quantity, or a different line, is a different swap, and pretending otherwise behind an Edit button would leave the stock saying one thing and the document another. Correcting what somebody typed is worth a key; rewriting what happened is delete and do it again.

⚠️ **`swaps.delete` un-bills the supplier under its own key.** Making a swap bills one under `swaps.create` without anybody holding `purchase_returns.create`; undoing it un-bills them by the same rule. `PurchaseReturnService::delete()` gained `alreadyAuthorised` for that one caller — it narrows nothing else, and the batch and closed-period checks still run, twice.

**A swap deleted is a swap that never happened, on the books.** The customer keeps whatever they walked out with; this is for a swap recorded in error. What comes back is the shelf, the supplier's balance, and the invoice line's right to be returned.

#### And the bug the delete test found

⚠️ **A faulty unit with nobody to send it to was being put back on the shelf and left there** — two days after swaps shipped, found by a fixture written for the delete button, not by reading the code.

The restore exists so a purchase return has something to take. With no purchase behind the unit there is no return, so it stayed: **the shelf counted a broken power bank as sellable, and the document said the swap had cost nothing while the shop had given away a good one.** This paragraph previously claimed "the shop simply carries the cost, which the document then shows" — it did not.

Now it is not restored at all. The sale already costed it, so the shelf stays right, `faulty_cost` stays zero, and `cost()` reads the whole replacement — which is the truth of what the shop is out of pocket. The P&L feels it through the same "Faulty goods replaced" line.

⚠️ **And a line drawn from two kinds of stock is refused.** The purchased units must go back into their batch so the return can take them, and the rest must not. Restoring a chosen subset would need FIFO to put back particular units rather than a count of them — surgery on the one class in this system that must never be wrong — so a mixed line says so and points at the return screen instead. It needs one invoice line whose units came partly from a purchase and partly from opening stock or another room, which is rare enough to be worth a sentence rather than a second mechanism.

### Find anything — Soran, 2026-09-24

*"create an new page are user just can search, and search by all data type like name, sku, barcode, prices, qty, phone, address, balance, inv, pur, srt, prt, pay… all of data have automated read Arabic or Persian numbers to English… for example I searched PD-17-UK auto show invoices, purchases, statistics, best supplier buy from and customer, and actions like sale or purchase or return"*.

⚠️ **This is neither the product page nor the search dropdown, and the difference is the whole design.** The product page is the *record* — batches, movements, ninety days of trend. The dropdown is a *jump* — type a number, land on the document. `find` answers the question actually asked at the counter, with somebody standing there holding a thing: **what do I know about this, and what can I do about it right now.** Hence the statistics, the two people the shop deals with most over it, the invoices that sold it, and a row of buttons.

**What the box understands.** A product by name, SKU or barcode; a person by name, phone or address; any document by its number, including the two the dropdown does not carry — repairs and swaps.

| the reader gets | when |
|---|---|
| **the dossier**, straight away | exactly one product matches — a scanned barcode, a code only one product has |
| **a list of candidates** | more than one thing matches, grouped as products, people and documents |
| **"nothing matches"** | nothing they are allowed to see matches |

⚠️ **The sale price is matched and the purchase price is not.** The ask says *"prices"*, and one of those two prices is what the shop paid: a box answering *"which of these did I pay 40,000 for"* has handed the cost to anybody who can type a number. The price a customer is charged is on the shelf edge already. **Quantity and balance are not matched either** — a bare number matches far too many rows to be an answer, and a phone number is how anybody actually looks up a person.

⚠️ **Eastern digits are translated before anything is matched.** `app.js` already does it as they land in a number field; `Digits::english()` is the same rule for text that reaches the server, because `INV-٠٠٠٠٥` typed on a Kurdish keyboard is a `LIKE` that matches nothing at all. `Totp` had its own private copy of the table and now calls this one. Digits only — the letters on those layouts are a different problem, and a shopkeeper typing a Kurdish name means the Kurdish name.

⚠️ **`INV-5` finds `INV-00005`.** Numbers are zero-padded to five on the paper and nobody types the zeros; a plain `LIKE '%INV-5%'` matches nothing, which reads as *"the system has lost my invoice"* rather than *"type it the long way"*.

**Every panel is behind the permission of the screen it summarises.** A reader without `purchases.view` gets no purchases, no best supplier and no spend — a page that says *"you bought 40 of these for 1,600,000"* has told them exactly what the purchases screen was keeping from them. ⚠️ **The route itself has no permission**: the page reveals nothing on its own, and guarding it would mean inventing a key for *"may look things up"*, which is every job in the shop.

#### Suggestions while you type — Soran, 2026-09-24

*"while type before click search sugest some result may i dont now full name or sku, and barcode shuld fully typed then search, every after click search or scaned barcode serach input ready for new search"*.

⚠️ **One type-ahead, two boxes.** The topbar's box already had a good one — debounced, grouped, keyboard-first, with a stale answer never allowed to replace a newer one. It was bound to two element ids. It is now `attachSuggest(input, panel, options)`, and the find page's box is its second caller. Written twice, the day the two disagreed about what Enter does would be the day somebody at the till lost a scan.

**What differs between them is passed in, and it is Enter.** The topbar has no form behind it, so Enter opens the first suggestion — the best guess at what was meant. The find page has a form, and Enter must run the search: **a scanner ends every read with Enter, milliseconds after the code lands and long before the suggestion request comes back.** A highlighted row still wins on both.

⚠️ **A barcode is suggested only when it is whole.** A barcode is never half-known — it is scanned, and it arrives complete — so every prefix of one would drag unrelated products into a list somebody is reading mid-type. Name and SKU are matched on a part, because those are exactly what a shopkeeper half-remembers. **A search the reader has actually asked for stays generous** and still matches part of a barcode: that is a decision they made, not a guess made for them.

⚠️ **This is deliberately not what the till does.** The till's product search matches part of a barcode, because Soran asked for that on 2026-09-12 — *"typing `BT208` out of `GD-BT208` returned nothing and the box looked broken"*. That is a submitted search, not a suggestion drawn while a scanner is still typing, so `SearchController` is untouched and the two boxes differ on purpose.

**A product suggestion leads to this page's dossier, not to the product's record.** The reader is standing in the find page asking what they can *do* about the thing; landing them on the batch list answers a question they did not ask. People and documents have no dossier here, so those lead to their own screens.

**The box comes back ready.** After a search the term is left in the box and **selected**, with the caret in it — the same idiom the product form already uses for a rescan, so the next scan replaces the old code rather than being typed onto the end of it. ⚠️ **Focused only where the pointer is fine.** `autofocus` on a phone throws the on-screen keyboard up over the results the reader just asked for, every single time; a scanner is a keyboard, and a keyboard means a pointer that is not a fingertip.

**And the hint under the box hides itself on the first keystroke.** It explains what may be typed, which stops being useful the moment somebody types — and the suggestions open on top of it, so its lines showed around the panel like a page printed twice.

**The best supplier is by units, not by money.** The supplier worth knowing is the one who keeps the shelf full; ranked by spend, a single expensive order would beat a year of steady ones.

**And the faulty tab is on each invoice line.** *"I tab to return faulty item then system search all invoice are I sale this product and after select one open it"* — each line that still has one to come back carries a button straight to the swap page on that line, with the shelf already read.

⚠️ **Dates on this page are in `.app-code`, not interpolated into a sentence.** A bare `2026-09-04` dropped into right-to-left text is reordered by the bidi algorithm into `04-09-2026` — the right characters, the wrong date. Found by rendering the page in Kurdish and looking at it, which is the only way this is ever found. ⚠️ And the test that guards it had to be **anchored to its label**: the plain string is on the page anyway, in every row of both tables, so the first version passed with the two cards printing their dates bare. It failed a sabotage, and that is how it was caught.

### Help for the bench and the swap screen — Soran, 2026-09-24

Both modules shipped without either half of the help, which was noticed and left. *"ow make guide and help for repairs and swaps"*.

**Three screens got a `?`,** chosen the way the first six were — where people get stuck, not where the code is complicated: **`repairs.create`** (taking a device in), **`repairs.show`** (the job itself) and **`swaps.create`** (the decision). The repair and swap lists did not: a list is not where anybody is stuck, and a button that opens a paragraph of nothing teaches the reader the `?` is not worth pressing.

**Four guide topics, and a sixth heading.** Repairs is its own group — *the person reading it has a screwdriver in their hand and never opens the till* — holding "Somebody brings in a broken device", "Doing the job, and getting paid for it" and "A device you fixed comes back". The swap topic sits under **Selling**, beside the customer-return topic it is a cousin of.

**And three "what's new" entries**, dated when each shipped: repairs, swaps, and the find page. That list had stopped at 2026-09-08 while three modules arrived.

⚠️ **The help is written from the code, not from memory.** Every claim in it was read out of the model or the service first — that a job holds parts but moves no stock until collection, that the warranty counts from collection and not from when the work finished, that collecting is a sale and so needs `sales.create`, that a part added after acceptance sends the job back to waiting. Help that is confidently wrong is worse than no help, because it is believed once and then never again.

⚠️ **A close button that sat on top of its own title, in three languages out of four.** Found by opening the new swap help in Sorani and looking at it. Bootstrap pushes `.offcanvas-header .btn-close` to the end with a physical `margin-right: -0.5rem` and `margin-left: auto`; flipped, that shoves it INTO the title rather than away from it. Measured at 390px: the button's right edge sat **8px inside** the title's left edge. It had been wrong for every help panel since the day the panel shipped, and only a long title made it visible. The fix is the logical pair, which is what the physical one meant all along — the same lesson as `.offcanvas-end` one line above it in the stylesheet. Guarded twice, in the source and in the **compiled** stylesheet, because a build that predates the rule passes the source test and is still wrong in the browser.

### Aged debt — Soran, 2026-09-20

**Asked for as "Advanced Accounting".** Of the two halves, the **Profit & Loss already exists** and is not being rebuilt: the reports page renders Sales − returns = Revenue − FIFO cost + cost reversed = Gross profit + discounts received − stock written off − expenses = Net, costed from the movements rather than from an average. What was missing is the other question a shop actually asks: *who owes me, and how long have they owed it.*

⚠️ **A BALANCE CANNOT BE AGED.** `customers.balance` is a running total — the latest `balance_after` — and a running total has no dates in it. There is no way to ask it how old the money is. So ageing is built from **documents**: each sale that is not settled carries its own `sale_date`, and its own `amountDue()`, and that is what goes in a bucket. Buckets are counted from the document's date, not from the last payment against it, because the question is how long the shop has been waiting.

**`amountDue()` is reused, never re-expressed in SQL.** It is `total_amount − amountPaid() − creditedByReturns()`, and the third term is the *applied* credit rather than the return's total — a distinction Soran found a bug in once already. Re-deriving that in a raw aggregate would be a second implementation of the subtlest arithmetic in the system, free to drift from the first. The report therefore works over open documents only, which is a small set by nature: an open document is one somebody is chasing.

⚠️ **The buckets need not add up to the balance, and the report must say so rather than hide it.** A customer's balance also carries `opening_balance` entries, which belong to no document and so cannot be aged. Showing only buckets would quietly under-report what is owed. The report shows the balance, the buckets, and the difference as its own line — which makes it a ledger check as well as a debt report: any *other* difference means the documents and the ledger disagree, and that is worth knowing on its own.

**Both directions, one mechanism.** Receivable is customers and sales; payable is suppliers and purchases. Same buckets, same reconciling line.

### ⚠️ A cart is not left by accident — Soran, 2026-09-26

*"when counter or user on page sale/purchase and already added item to cart -> should not go another where or page until complete or show warning message to close or stay"*.

Eight things scanned, the customer waiting, and somebody's thumb finds **Sales history** in the menu. The cart was gone, silently, with nothing asked — and the shop scans it all again with a queue forming.

**The rule: leaving a cart screen with work in it asks first.** Not a lock — a shopkeeper who really means to leave must be able to — but never a silent loss.

⚠️ **The guard is "has it CHANGED", not "has it got lines".** The edit screen *is* the create screen with the document's lines preloaded, so "any lines" would nag on every visit to an invoice somebody only opened to read. A snapshot is taken once the cart has been drawn, and the guard compares against it — so on a new sale any line trips it, on an edit only a real change does, and a **held cart restored** does not (it is already saved). One rule, both screens, and it is the correct one in each.

⚠️ **Quantity and price edits count.** The snapshot holds the product, the quantity and the price of every line, so changing a number is as much unsaved work as adding a line — which it is.

**Two exits, because a browser has two kinds of leaving.**

- **Inside the shop** — the menu, the back link, any link on the page: intercepted, and the shop's own modal asks, in the reader's language. *Stay* is the primary button; *Leave and lose it* is the danger one. The text names the way out the shop already has: **hold the cart** and pick it up later.
- **Out of the browser** — closing the tab, reloading, typing an address: `beforeunload`, which shows the browser's own wording and cannot be styled. Worth having anyway: it is the only thing that catches a closed tab.

⚠️ **Saving and holding must not trip it.** The guard releases on the guarded form's own `submit`, and the Hold button releases before it navigates. A guard that asks "are you sure?" when the shopkeeper pressed **Save** is worse than no guard, because it trains them to dismiss it without reading.

⚠️ **Links that do not navigate are left alone**: an anchor to `#`, anything opening a new tab, a `data-bs-toggle` that opens a modal, and the number-pad's own buttons. A guard that fires on the keypad would make the cart unusable.

⚠️ **THE TRAP, AND ONLY A BROWSER SHOWED IT.** The first version had each cart page call `window.appLeaveGuard?.watch(...)`. `app.js` is a **module**, so the browser defers it — and a page's own inline `<script>` runs while the document is still parsing, which is *before* that line has executed. `window.appLeaveGuard` did not exist yet, the optional chaining swallowed the call without a murmur, and the guard watched nothing. Every test would have passed; the shop would have had a modal nobody could make appear. So the page **assigns** `window.appUnsavedWork` and the guard looks that global up each time it asks: there is no order left to get wrong.

**What was driven in a browser, because none of it is provable from the markup:** an empty cart navigates freely · one line makes the menu ask · *Stay* keeps the cart and the lines · *Leave and lose it* goes · **Save** completes and never asks · **Hold this cart** holds and never asks · the number pad still opens · and on the **edit** screen an untouched cart is silent while a changed quantity asks.

⚠️ **The feature test holds the wiring, not the behaviour** — the modal is on the page, the predicate is assigned rather than handed over, Hold releases before it navigates, the guard is in the **compiled bundle** (`app.js` being right is not the same as the build being current, the same reason `CartRowTest` reads the compiled stylesheet), and no screen without a cart carries it.

### Cart behaviour (Purchase and Sale — one shared component)

| | Purchase cart | Sale cart |
|---|---|---|
| Default price | last purchase price | product's `sale_price` |
| Manual price | price input on select | price input on select |
| Quantity | defaults to 1, typeable | same |
| In cart | edit price, edit qty, delete | same |

- **Barcode scanning** adds the product straight to the cart — search `barcode`, then `sku`, then name.
- Totals recalculate live on every change.
- Adding a product already in the cart **updates that line** — it does not create a second one. (Two lines for one product at different prices is entered deliberately.)
- First-time purchase of a product has no previous price, so manual entry is required.
- **Below-cost warning (sale cart):** if a manual price is below the cost of the batch that would be consumed, show a non-blocking warning — *"Below cost: this unit cost 200,000."* Soran may still sell below cost deliberately (clearance, damaged goods), so it warns rather than blocks.

### Help with the name of a product — Soran, 2026-09-27

*"i need Grammar check and spell corrector -> just have in product add end edit first"*, then, after trying four of them on a live page: ***"ok 2,3 and 4 if need 1 i let you after"***.

**The problem is not spelling. It is the same product entered twice.** A shop selling Chinese accessories in Iraq types `cable sikenai 30w c to ltg  y2` on Monday and `Cable Sikanai 30w C to LTG Y2` on Thursday, and now there are two products, two stocks, two costs and two lines in every report — and neither one is wrong enough for anybody to notice.

**Four helps, on the product add and edit forms only.** The first three are `app/Support/ProductName.php`; the fourth is the browser's own and was added a few hours after the others, once he had the rest working.

**1. The name is tidied on save.** `cable sikenai 30w c to ltg  y2` is stored as `Cable Sikenai 30W C to LTG Y2`.

⚠️ **THE SHOP'S OWN CATALOGUE IS THE AUTHORITY ON HOW A WORD IS WRITTEN — Soran, 2026-09-27, after testing the first version: *"2, 3 and 4 on the product form still not work good"*.**

The first version had a hard-coded list of ten words to capitalise, and on his real catalogue it got his own names wrong: `msi` came out `Msi`, `ps4` came out `Ps4`, `4g` came out `4g`, and `type-c` was left alone — while his products say `MSI`, `PS4`, `4G` and `Type-C`. A fixed list cannot know a shop it has never seen.

So a word is written **the way this shop already writes it**. `msi` → `MSI` because *Monitor MSI GF244* is on the shelf. `type-c` → `Type-C`, `b450m-kii+r5` → `B450M-KII+R5`, `smarttag` → `SmartTag`. It is the same decision as help 3, applied to casing instead of spelling, and it means the tidy gets better every time a product is added.

⚠️ **The typed word wins when it is already one of the ways the shop writes it**, so two legitimate spellings never flip-flop; otherwise the commonest form wins, ties going to the one with more capitals and then alphabetically, so the answer is the same every time.

**Only when the shop has never seen the word** do the built-in rules apply, which is what a brand-new shop has: double spaces collapse, `30w` becomes `30W` and `128gb` becomes `128GB` (also `V`, `A`, `mAh`, `Hz`, `TB`), `usb`/`ltg`/`pd`/`nc`/`lte`/`ssd`/`hdd`/`rgb`/`led`/`hdmi` go to capitals, and each remaining word gets a capital first letter.

⚠️ **A word is left exactly as typed if it already carries a capital, or any punctuation.** `B450M-KII+R5`, `PD-17-UK` and `i5-10th` are part numbers, and putting a capital on the front of one corrupts it. The hyphen is what tells them apart from `y2`, which is a plain word with a digit in it and does want its capital.

⚠️ **Joining words keep their small letter unless they start the name** — `C to LTG`, not `C To LTG`. The list is *to, and, or, for, with, in, of, by, on, the*; every one of them is too short and too common to be a part number.

⚠️ **On save, never while typing.** A field that rewrites itself under the cursor is a field nobody can type in. It runs in `ProductRequest::prepareForValidation()`, so the create form, the edit form and the length rule all see the same stored name.

**2. A warning when it is nearly a product he already sells.** As the name is typed, the form asks the server for look-alikes and shows at most three, with their SKU and a link that opens each in a new tab:

⚠️ **A VARIANT IS NOT A DUPLICATE, AND THE FIRST VERSION COULD NOT TELL THEM APART — Soran, 2026-09-27: *"still not work good"*.**

It scored two names by how many characters they had in common, and in a phone-accessory shop almost every new product is a variant of one already on the shelf. So it said **"you almost certainly already sell this"** about *Earphone Anker Soundcore R50i NC **Blue*** against the **Black**, about *Charger Sikenai **45W*** against the **30W**, and about *Mouse Rapoo Wireless **M20*** against the **M10** — three real, different products out of seven tried. A warning that fires on nearly every save is one nobody reads.

**So the two names are compared word by word, not letter by letter**, and each word that is not in both is put in one of three boxes:

- **a different number, same letters** — `30W` against `45W`, `M20` against `M10`, `256GB` against `128GB`: a **variant**. Never a duplicate.
- **nearly the same word** — `Sikanai` against `Sikenai`, `Rapo` against `Rapoo`, `Blck` against `Black`: within two letters, four letters or longer, no digits: a **misspelling**.
- **anything else** — `Blue` against `Black`, `LTG` against `C`: simply a **different word**.

Then:

- **"You almost certainly already sell this"** — *only* when every difference is a misspelling. That is the one case where two names really are one product, and it is the case this feature was built for.
- **"Worth a look before you save"** — when the names plainly overlap: **the words they share must outnumber the words they do not by two to one**. This is where every colour, capacity and wattage variant lands, and it is useful there — it shows the siblings and their SKUs — as long as it does not shout.
- **Nothing at all** below that. *Router Olax Battery* and *Router Olax 4 Port Ethernet 4G LTE* share two words out of seven and are not each other.

One card carries all three hits, and it takes the stronger heading as soon as one of them is certain — the shopkeeper needs to know the strongest thing the system has to say, not read three of them.

⚠️ **It advises and never blocks.** Two products can be genuinely different — a 20W and a 30W of the same cable differ by one character — so the shopkeeper standing at the counter must always be able to say *yes, I mean it*. There is no override button because there is nothing to override.

**The order the hits come in** is by how much of the name the two share, so the closest is first. ⚠️ `levenshtein()` counts **bytes**, so the word-against-word comparison walks a non-ASCII word — Kurdish, Arabic — by character instead, rather than scoring it on its UTF-8 encoding.

**3. ⚠️ THE DICTIONARY IS HIS CATALOGUE, NOT ENGLISH.** This is the decision the whole feature rests on. A word is only ever questioned when it is nearly a word **his own products already use**, so:

- `Wirless` is corrected to `Wireless`, because *Wireless* is in the products he sells.
- *Sikenai*, *Mcdodo*, *Joyroom*, *Ldnio* are never questioned, because they are in the products he sells.

It is also why this one is the help that *corrects*, and the browser's own (below) only underlines: a dictionary that has never heard of *Sikenai* cannot be told about it.

⚠️ **A word must appear in at least TWO products before it is offered as a correction.** One product is not a vocabulary: a brand entered once, with its own typo, would otherwise become the spelling every future product is corrected *to* — the fault teaching itself.

⚠️ **Words shorter than five letters, and any word containing a digit, are never corrected.** `PD` and `30W` are not misspellings of anything, and at four letters or fewer nearly every word is two edits from another.

**When editing, the product being edited is left out of both** — its own name is neither a look-alike of itself nor the dictionary entry that confirms its own typo.

**The advice is one endpoint**, `GET products/name-advice`, behind `products.create` or `products.edit`, debounced, and it returns both the look-alikes and the spellings. ⚠️ **It never blocks a save** and the form works with JavaScript off — the tidy is the only part that changes what is stored, and that happens on the server.

**4. ⚠️ THE BROWSER'S OWN SPELLCHECKER, OFF EVERYWHERE AND ON IN ONE PLACE** — Soran, 2026-09-27, asking for the option he had held back: *"Option 1"*.

The reason it was held back is real and has not gone away: this shop's catalogue is full of words no dictionary has — *Sikenai*, *Mcdodo*, *Joyroom*, *Ldnio* — and the browser underlines every one of them. What makes it worth having anyway is doing the other half of the job, which nobody does: **turning it off where it is only noise**.

- **`spellcheck="false"` on `<body>`**, so the whole shop starts silent. Every screen here is full of SKUs, barcodes, IMEIs, document numbers, phone numbers and people's names, and a red line under all of them teaches the reader to ignore red lines.
- **`spellcheck="true"` on the product name, and nowhere else.** It is the one field in the shop holding a sentence of ordinary words that somebody typed by hand and that a hundred later screens will repeat.

⚠️ **The dictionary is the browser's, and it follows the shop's own language** — nothing sets `lang` on the field. A language the reader's browser has no dictionary for simply gets no underlines; that is the browser being honest, not the shop being broken.

⚠️ **This is the only one of the four that the shop cannot teach.** A browser spellchecker has no API to add a word to, so *Sikenai* will keep its red line forever. That is exactly why help 3 exists and is the one that corrects: **the shop's catalogue is the dictionary that knows this shop.** This fourth one is the dictionary that knows English, offered on top of it rather than instead of it.

### Finishing the word as you type — Soran, 2026-09-27

*"how add words sugetions for ex i type "monit" auto show "Monitor" click or tab to replase it , this is very importnat"*.

He tried it on a page before any of it was built and chose: **the letters inside the box and the row of words underneath, both**; **the word only, not the whole product name**; and **on the other name boxes too**.

`moni` → **Monitor** → Tab → `ms` → **MSI** → Tab → `gf` → **GF244** → Tab → `180` → **180Hz** → Tab. Eleven keystrokes for a name of twenty-four characters, and every word lands with the shop's own capitals.

⚠️ **THE WORD LIST GOES TO THE BROWSER ONCE, WITH THE PAGE.** Not a request per keystroke. A shop counts at a counter with a customer waiting and a connection that is sometimes a phone's; a suggestion that arrives after the next letter has been typed is worse than none. His catalogue is 94 words; a three-thousand-product shop is under 40 KB, and the list is capped at the 2,000 commonest words so it cannot grow without limit.

**Where each box's words come from** — its own column, never mixed:

| box | words from |
|---|---|
| Product name | `products.name` |
| Customer name | `customers.name` |
| Supplier name | `suppliers.name` |
| Repair — device | `repairs.device` |
| Expense title | `expenses.title` |

**Ranked the way the shop uses them**: commonest first, then shortest, then alphabetical — so the same three letters always offer the same word, and the answer never wobbles between two page loads.

**The keys.** Tab or → takes the word and adds a space · ↓ ↑ step through the other matches · Esc puts back exactly what was typed · Backspace drops a suggestion rather than nibbling at it · on a phone you tap one of the words underneath.

⚠️ **THE READER'S OWN LETTERS ARE KEPT SEPARATELY FROM THE BOX, and a browser showed why.** A completion re-writes what is on screen into the shop's casing, so reading the word back out of the box returns the shop's letters rather than the ones pressed. Typing `play` where the shop writes `PLUS` went `PL` → `PLay` — a capital in the middle of a word that the feature itself invented, and that the tidy then kept because it carries a capital. So what was actually pressed is tracked alongside, and the box is put back to it the moment nothing matches, on Esc, on Backspace and on leaving the field.

⚠️ **ENTER NEVER TAKES A SUGGESTION.** A barcode scanner types the code and then presses Enter, which is why saving anything in this shop needs a press and hold. Enter here dismisses the suggestion and does nothing else.

⚠️ **TAB MUST STILL LEAVE THE FIELD.** With nothing on offer every key behaves exactly as it did before — otherwise the one shortcut every form user has in their fingers is gone.

⚠️ **It never types for anybody.** The box changes on Tab, → or a tap, and on nothing else. Two letters before it says anything, at most three words offered, and typing straight on simply replaces what was suggested.

⚠️ **Deleting must not bring it straight back**, or a suggested word could not be erased. The completion is only offered after an *insertion*, and only when the cursor is at the end — never mid-string, where re-writing the text under the cursor would be unusable.

⚠️ **The letters already typed are re-written to the shop's casing** — `ms` becomes `MSI`, not `msI`. That is the point of the feature and it means the tidy on save has less to correct.

⚠️ **Nothing half-chosen is ever left behind.** Leaving the field puts back exactly what was typed, so a selected completion nobody accepted cannot be saved by accident.

**It is `resources/js/app.js`, not a page script** — five boxes across five screens use it, and each page emits only its word list and one attribute on the input. The list is rendered as `<script type="application/json">` by `<x-word-help>`, and `app.js` reads it at `DOMContentLoaded`, which is after the markup exists. ⚠️ **Deliberately not the other way round**: the cart leave-guard was written as a page calling into `app.js` and silently did nothing for a week, because `app.js` is a deferred module and a page's inline script runs first.

**No new permission.** The words are taken from names the reader is already looking at on a screen they already opened.

**⚠️ EACH LIST IS SCOPED THE WAY ITS SCREEN IS — found by the suite, 2026-09-29.** The supplier list read every supplier, and a walk-in seller is a supplier row. So the names of people who sold the shop a second-hand phone were handed to the supplier screen, which exists precisely not to show them. A word list is not a private thing, and it inherits the scope of the page it is printed on, never the whole table.

**Fuller, and cleverer about what it offers — Soran, 2026-09-29: *"make Full of words Dictionary to more smartest"*.**

Three things on top of the shop's own words:

**1. More of the shop's own writing.** The product box also learns from **category names**, because *Cables* and *Accessories* are words this shop uses about its products and were sitting unused one table away.

**2. A starter list, so day one is not empty.** A shop that has just been set up has no words at all, and the box can do nothing until somebody has typed for a week — which is exactly when they need it most. So the trade's own vocabulary ships with the system: about 250 words of phone-and-computer shop for the product box, device names for the repair bench, and the running costs a shop actually pays for the expense box.

⚠️ **THE STARTER LIST OFFERS AND NEVER CORRECTS.** It finishes a word somebody is typing; it is never consulted by the tidy on save and never by the spelling advice. Section 9's rule stands untouched: **the shop's catalogue is the only authority on what a word IS**. This one only saves typing.

⚠️ **The shop always outranks it.** A word the shop has written comes first, in the shop's own casing; the starter word for it is dropped, not shown twice. And the ranking puts everything the shop has written above everything it has not, so a starter word is only ever the last thing offered.

**No starter list for customers or suppliers.** There is no such thing as a common person's name, and guessing at one would be both useless and rude.

**3. It knows which words follow which.** After `Cable `, typing `sik` puts **Sikenai** first, because *Cable Sikenai* is a pair the shop has written before. Only pairs used at least twice are kept, and at most 3,000 of them, so the page does not grow a tail of one-off model codes.

**4. A near miss still finds the word.** Type `sikn` and nothing starts with it — but *Sikenai* is one letter away, so it is offered. ⚠️ **Only when nothing matches properly**, only from four letters, only one letter out, and at most two of them: a wrong suggestion is worse than none, and this is the one rule here that can produce one.

**It keeps itself, while the shop works — Soran, 2026-09-29: *"while users work in system automatically updated dictionary to more comprehensive and clean"*.**

**Nothing is ever typed into a dictionary.** It is worked out from what the shop has already saved, so the moment a product, a customer, a repair or an expense is written, its words are in the box on the very next screen. There is no list to maintain and nothing to go out of date: a product removed from the catalogue takes its words with it.

⚠️ **A word used ONCE, one letter from a word the shop uses OFTEN, is a slip and is not offered.** His own catalogue has *Wirless* — typed once, in *Earphone Joyroom True Wirless JR-T03S Pro* — beside *Wireless* in two other products. Offering both is how a dictionary built from real typing goes bad: the slip gets completed, saved again, and becomes a word in its own right. So it is dropped from what the box offers.

The bar is deliberately high, because refusing to offer a word somebody meant is the worse mistake:

- the suspect word must be used **exactly once** — twice is a habit, not a slip;
- the word it loses to must be used **at least twice**, or be one of the starter words, which are curated;
- both must be **five letters or longer and all letters** — `PD`, `30W` and `GF244` are codes, and a code is never a misspelling of another code;
- they must be **one letter apart** — not two.

⚠️ **Cleaning changes nothing that is stored.** *Wirless* stays exactly as it is on that product, on its invoices and in every report. The only thing that changes is whether the box offers to type it for you again. Nothing in this system quietly rewrites a name somebody saved.

⚠️ **And the near miss picks it up anyway**: typing `wirl` now finds *Wireless*, because nothing starts with those letters and *Wireless* is one letter away. So the slip is not merely hidden — the right word takes its place.

**Where each box gets its words, in full:**

| box | learns from |
|---|---|
| Product name | `products.name`, `categories.name` |
| Customer name | `customers.name` |
| Supplier name | `suppliers.name` — companies only, never a walk-in seller |
| Repair — device | `repairs.device` |
| Expense title | `expenses.title`, `expense_categories.name` |

**Built once and kept until something changes.** The list is cached against a fingerprint of the table — how many rows and when the last one was touched — so a shop with three thousand products pays for the work on the first screen after a change and on no screen after that. ⚠️ **The fingerprint is the guard against staleness**: a saved product moves it, so the next page rebuilds. The edit screens, which leave the row being edited out of its own words, are not cached at all — one screen is not worth a second cache key.



### Finding a walk-in sale by the name on it — Soran, 2026-09-27

*"system can search for walk-in names"*.

A name written on a walk-in sale is the only handle the shop has on that customer — there is no account, no phone number, nothing else to look them up by. So it is searchable from **both** boxes:

- **The sales list's own search** already matched it (Section 9, the walk-in name).
- **The one box at the top of every screen** did not: it matched documents by their number alone. It now matches a sale by the name written on it too, and the row says who it was — the account and the name, exactly as the invoice does.

⚠️ **Only sales, because only sales carry one.** A sale return has no walk-in name of its own; it inherits its customer from the sale it returns, and the name lives on that document.

⚠️ **Behind `sales.view` like every other document group**, and the name is shown only in the note of a row the reader may already open.

---

## 9b. Page & Modal Design

### The shell

Fixed **left sidebar** (right in RTL) with grouped navigation, plus a slim topbar holding: global search, language switch, theme toggle, user menu. Only show nav items the user has permission for — never show a link that leads to "access denied".

**The shell has three shapes, and only the widest two were ever looked at:**

| | sidebar | topbar |
|---|---|---|
| **phone** (< 768px) | a drawer, opened by a hamburger, **with the labels** | sticky, so the menu survives a long list |
| **tablet** (768–991) | the icon rail | scrolls with the page |
| **laptop** (≥ 992) | the full sidebar | scrolls with the page |

The icon rail used to start at 992 and run all the way down, so a 390px phone spent an eighth of its screen on fourteen unlabelled icons it could not dismiss. It now stops where the iPad does.

⚠️ **`min-w-0` on the column beside the sidebar is load-bearing.** A flex item's `min-width` defaults to `auto` — never narrower than its content — so a wide table does not scroll inside its `.table-responsive`; it pushes the column, the topbar and the whole shell past the edge of the screen. That column carried `min-vw-0`, which is not a Bootstrap class and was defined nowhere, so the rule was never made: on a phone the products list measured **784px on a 390px screen**, sales 763, payments 738, each dragged bodily sideways to read the second half of a row. Nothing failed, because a class that matches no rule is silent. `LayoutClassTest` now reads the literal class names out of `layouts/` and fails on any that resolve to nothing — no CSS rule, no mention in the scripts.

**The shop installs to a home screen.** A manifest, an icon and a service worker, all three served by `InstallController` and all three outside the auth group — a phone fetches them while the login page is on screen. ⚠️ **None of it can be a static file**: one codebase serves many shops (Section 8d), each with its own name, colour and logo, and a `public/manifest.json` would put the same name on every customer's phone. `scope` and `start_url` are the install's own folder, never `/`, or one customer's installed app claims another's shop on the same domain. The icon is drawn — the shop's logo composited on its brand colour, inside the middle 60% so a maskable crop cannot cut it — cached under a hash of the logo and the colour so a change reaches a phone that already installed the old one; without GD it falls back to a plain square in the shop's colour, written byte by byte.

⚠️ **The service worker caches the hashed build assets and nothing else — never a page, never a figure.** The obvious thing to do with a service worker is make the shop work offline. Do not: a till showing yesterday's stock out of a cache is worse than a till showing an error, because the error is obvious and the stale number is not, and the shop already says plainly when it has lost the server. The worker exists because a browser will not offer "install" without one. `InstallTest` asserts the build-path gate comes *before* `respondWith`, and that the worker names no precache and no navigation handler.

⚠️ **`theme-color` goes through `brand_palette()`, not `setting('primary_color')`.** The first version echoed the raw setting into the head — and `AppearanceTest` caught it, because `primary_color` is typed by a person and that test exists for somebody typing `red; } body { display: none` into it. One validator, one place to be right.

**A list is a card on a phone, not a sideways table.** A table is a grid because the eye compares down a column, and a phone has no column to compare down. Below `sm`, `.table-cards` turns each row into a bordered card: the tick and the document number share the first line, the row's actions sit in the corner, and every other cell becomes a labelled line — the label on the reading side, the figure opposite it, which puts each on the correct side in all four languages without a rule per direction. The same table serves both shapes; `thead` is simply clipped away (clipped, not removed, so a screen reader still walks the table) and each cell carries the word its header would have said as `data-label`.

⚠️ **The label has to be on the cell.** CSS cannot reach across a table to find the matching `th`, and doing it in JavaScript would leave the first paint showing bare figures with nothing saying which is the total and which is still owed. The eleven lists a shopkeeper opens on a phone carry them: sales, purchases, both returns, products, payments, expenses, customers, suppliers, stock adjustments, second-hand. `ListCardTest` checks every cell of every such list has a label or one of the three roles that deliberately has none, **and that the row has exactly as many cells as the header has columns** — the labels are matched by position, so one cell out of step names every figure after it wrongly. The tables on `show` pages keep scrolling; a batch ledger is not browsed on a phone.

⚠️ **A list that already fits does not become cards.** Second-hand was measured at **591px inside a 356px window** — 235px of a row dragged sideways to be read, which is what the rule above exists to stop. Its Sellers list was measured on the same phone with a 26-character name and came to 356px in 356px: it fits, so it stays a table. Cards cost height (72px on three rows), and paying that for a list that already reads is the wrong trade. **Measure before converting.** The question is never "is this a list" but "does this list overflow".

⚠️ **The bold in a card's title cell belongs to the name, not to everything under it.** `.list-card-title` is the row's name *plus what belongs to it* — a stock code, a barcode, a condition — and `font-weight: 600` on the cell was inherited by all of it, so the products list rendered `P-1001 · 6009880012` exactly as loud as the product. The secondary line is `.small` at every call site, and that is where the weight is put back to 400.

**The cart row.** The lists became cards by stacking each cell as a labelled line; a cart cannot, because quantity and price are boxes somebody types in one after the other and stacking puts the two numbers being compared on different lines. Below `sm` each row is a small grid instead — the name and the row's buttons on the first line, the code and what is on the shelf under it, then how many, at what each and what that comes to, side by side. ⚠️ **Both flexible tracks are `minmax(0, …)`:** a track sized `auto` takes its content's max-content width, and a number input asks for about twenty characters, so the quantity box took the row and the price was squeezed to two digits of a five-digit price. The controls here are `-sm`, which is a 32px square on a phone — a third under what a fingertip covers — so on a narrow screen the two boxes and the two buttons are given 2.75rem, the same square `pointer: coarse` already gives the row actions on the lists. ⚠️ **This is the one piece of layout in the shop assembled in JavaScript**: the row is a template string in `render()`, the grid places its children by name, and a cell that loses its class lands wherever auto-placement puts it — on phones only, while the laptop stays perfect. `CartRowTest` checks both halves: every part is named in the row the server sends, and every name has a rule in the **compiled** stylesheet, because the Sass being right is not the same as the build being current.

**The till bar.** On a laptop the totals panel stands beside the cart and the running total is never out of sight; on a phone it stacks underneath, so with four lines scanned Save sat about fourteen hundred pixels below the scanner. Below `md` both cart screens carry a fixed bar with the live total and Save. ⚠️ **It lives inside the `<form>`** — `app.js` gives every save button its hold-for-two-seconds guard by walking `form.querySelectorAll`, so a button attached from outside with `form="…"` would submit perfectly well and be the one Save in the shop that fires on a single tap. `TillBarTest` walks the rendered page as a tree and asserts the bar's ancestor is that form. The panel's own `position-sticky` block stops sticking below `md`, where it used to paint Save and Hold this cart straight over the Date field.

⚠️ **And the other way round: a button INSIDE the form that belongs to a different one.** A form cannot be nested in a form, so a button that must post elsewhere names its form by id — `form="room-5-delete"` — while still sitting in the footer of the modal it is drawn in. HTML honours that attribute. The `form.querySelectorAll` above does not, because it walks the DOM: the button is handed the form it *sits inside*, and `hold()` then demotes it with `button.type = 'button'`, severing the attribute the browser would have used to put it right. It submits whatever form it was given.

**Soran, 2026-09-20: *"i want delete an room but not deleted however show delete room success"*.** Remove submitted the modal's `PUT` instead of its own `DELETE`, so the room was *saved* — and the controller flashed **"Stock room saved"**, which reads as success. The room was never deleted and the page said it was.

⚠️ **`Back up now` in Settings was the same shape and is the worse of the two:** `form="backup-now"` inside the settings form, so pressing it saved the settings and took **no backup at all**, while reporting success. The answer to *"is my shop backed up"* was yes, and it was wrong.

The fix is one read: `hold(button.form ?? form, button)`. **`button.form` is the form owner the HTML spec defines** — the attribute where there is one, the ancestor where there is not — so it is right in both directions and there is no case left to remember. `FormOwnerTest` holds three things: that the **compiled** bundle reads it (the build is committed and travels to shops with no Node, so a correct `app.js` beside a stale `public/build` is a shop that still has the bug), that a button naming a form names one that is actually in the same view, and that the set of buttons relying on this is still the two it was — because the next one added will look fine in the markup and post to the wrong place.

Two more rules that a phone makes matter, both written as the pattern rather than per screen: the page-header action row **wraps** (a product page's lens plus three buttons measured 546px), and a `.money.fs-4` headline inside a card **steps down a size** below 576px, because `.money` is deliberately `nowrap` and "92,366,109 IQD" does not fit half a phone.

**The menu keeps its place — Soran, 2026-10-30:** *"left slide after reload browser scroll position if forgetn not stay show scrolled before reload"*. The sidebar scrolls on its own, and every page load — a reload, or a click on an item near its bottom — put it back at the top, so Services or Settings went out of sight the moment they were chosen. It now keeps its position for the tab (`sessionStorage`), put back by a script in the sidebar itself, before the first paint, so it does not visibly jump. A reload, or Back, puts it exactly where it was. Arriving by a link, when the kept position would hide the current page's own item — a page reached from the search box — the menu moves just enough to show it; ⚠️ only then, because the first version nudged on a reload too and so moved the menu the reader had just placed. Driven in Chromium: a reload kept 496 of 500 px (the 4 px is the menu's own text settling), a click kept its place, and with the restore removed a reload went to 0.

⚠️ **The script's one word broke a test.** `StorageQuotaTest` asserted the Settings page never says *Storage* — and every page now says `sessionStorage`. The test was reading the page, not the element: it checks the meter's own heading now, and its positive twin, which `sessionStorage` would have satisfied with the meter gone, does too.

### The filter row — Soran, 2026-09-19

**A filter row needs a phone breakpoint, not only `col-md-*`.** A row written as `col-md-3 · col-md-2 · col-md-2 · col-md-2 · col-md-2` is one tidy line on a laptop and **five stacked full-width lines on a phone** — a date box 358px wide to hold ten digits, which is what "the combos are the wrong size" looks like from the counter. Each column carries the width it should have on a phone as well: the search box takes the line, and everything narrower pairs.

**Two boxes that are one control stay on one line.** A date range is one thing in two boxes, so `From` and `To` are `col-6` together and are never split across rows — which means the markup is ordered by how it must fall on a phone (search, from, to, status, buttons), not by how it reads on a laptop.

**Size a control to what it holds.** A name or a category is words and keeps the line; a unit, a date, a phone number is a token and takes half. On the second-hand entry form that is `col-12 col-sm-4` for Category and `col-6 col-sm-4` for Unit and Date, and `col-6` — at every width, not only from `sm` — for Name and Phone, which are read as one fact about one person. It took **151px** off that form on a phone.

**A column with nothing in it is not a column.** The Sellers list carried an `Actions` header over an empty `<td>` on every row: invisible on a laptop, a blank labelled line on every card on a phone.

**A date is one token.** Squeezed between an item and its figures, the second-hand History column was breaking `2026-09-19` after the month. Any cell that puts a date beside something else gives it `text-nowrap` and lets the row wrap instead.

### Modal or full page? — one rule

> **Modal for a single short form. Full page for anything with a table inside it.**

| Modal | Full page |
|---|---|
| Add/edit category | Sale · Purchase |
| Add/edit customer, supplier | Returns |
| Record a payment | Product create/edit (has image, opening stock) |
| Stock adjustment | All list pages |
| Confirm a delete | Document detail |
| Quick "add product" from inside the sale cart | Settings |

**Never put the sale or purchase screen in a modal.** It has a table, a running total, a barcode scanner, and keyboard navigation — all of which fight a modal's focus trap and cramped height.

Modal rules: one job each, no nested modals, no tabs inside, `Esc` closes, focus lands on the first field, and closing a dirty form asks before discarding.

### The sale/purchase screen — the most important page

Soran uses this a hundred times a day. Every other page can be ordinary; this one has to be fast.

**Layout:** product search on top, cart table in the middle, totals panel on the right (left in RTL), action buttons fixed at the bottom so they never scroll away.

**Keyboard-first — a barcode scanner is a keyboard.**
- Focus sits in the search box **by default and returns there after every add**. A scan then just works, with no clicking.
- Scan or type → matches `barcode`, then `sku`, then name.
- ~~Exact barcode match adds straight to the cart at qty 1; a partial name match shows a dropdown.~~ ⚠️ **Typing never adds** (Soran, 2026-11-02 — below).
- `Enter` adds · `↑ ↓` move rows · `Esc` clears search · `F2` (or similar) saves.
- Qty and price are inline editable in the row — no modal to change a number.
- Scanning the same product again increments its line rather than adding a second one.

**Adding to the cart — Soran, 2026-11-02.** *"when i search for an sku don`t add automaticlly to cart some time have SS12 and SS123 and i want add SS123 but system auto add SS12 to cart!! … Every product before add to cart show cacullator to confirm price or change then confirm."*

- ⚠️ **Typing only searches.** The search ran each time typing paused for 0.15 seconds, and an exact code then went straight into the cart — so typing *SS12*, pausing, then *3* added SS12. Now typing shows the matches and nothing else; a product goes in when it is **clicked**, or picked with ↑ ↓ and Enter (*"when type show results and i click on one of shows me"*).
- **Enter on an exact code is a scan.** A scanner types the code and presses Enter; Enter with nothing highlighted and a code that is exactly one product's barcode or SKU takes that product, as a scan always has.
- **The add box** opens before the product goes in, on the sale screen and the purchase screen: the product, its **price** (the sale price on a sale, the last cost on a purchase, in the screen's currency), the **quantity**, the **line total** as it is typed, and a **keypad with + − × ÷** to work a price out (*25 × 1,460*). Enter adds, Esc puts it back. Every rule the cart already has — the bundle question, a piece of a bundle, the below-cost warning — applies to what the box adds.
- **When it opens is a setting** (Settings → *Before a product goes into the cart*): **every product, scans too** (the default), **only one picked from the list** — a scan goes straight in — or **never**, everything straight in. One setting for both screens.

**Built 2026-11-02**: `partials/cart-add-box` (the box, its keypad and a small calculator that reads + − × ÷ in order without `eval`), wired into both screens; the `cart_add_box` setting. `CartAddBoxTest`, five guards sabotaged and caught. Driven in Chromium: *SS12*, a pause, then *3* lists SS123 and adds nothing; a click opens the box; *25 × 1000* with quantity 2 shows 50,000, Enter works the sum out, a second Enter adds; Esc adds nothing and gives the caret back to the scan box; both other settings behave as written.

- ⚠️ **An untouched price keeps its exact figure.** In dollars the box shows the sale price as *$11.36*; 11.36 × 1,320 is 14,995, not the 15,000 on the product. A price left as it was therefore goes in as the product's own dinars, on a sale and on a purchase (where the line also keeps no typed dollar figure); only a price somebody changed is converted.
- **A scan into the box is not a price.** A burst of keys faster than anybody types, ended by Enter, is the next product's barcode landing in the price: the price is put back and the box says to press Enter for this product first.
- **Found in the browser:** a scanner's Enter can arrive while the box is still opening, and Bootstrap ignores a close asked for then — the box stayed open over a cart that had already taken the product. A close that comes early now waits for the box to finish opening.

**Its look — Soran, 2026-11-02**, with a picture of the box he wanted: *"make calculator design like this"*.

- The product in the top line beside a round blue badge, its code and stock under it. A service shows a spanner in the badge; anything else, a box. No product has a picture to show there (see the open question on product images).
- **Price** and **Quantity** each under a small icon, in large figures; the screen's currency sits inside the price field, at its end.
- **Line total** on its own line between two rules, its figure large and bold.
- The keys: figures white with a soft edge, **÷ × − +** tinted blue, **=** solid blue and two rows tall, **00 0 .** on the bottom row.
- **Cancel** beside a wide blue **Add to cart** with a cart on it. The page behind is blurred while the box is open.
- The keypad a price field opens (Section 9b) gets the same keys, so the shop has one calculator, not two that look different.
- ⚠️ **Not taken from the picture: the arrow beside the currency.** In the picture the currency looks like a list to choose from. Here it is not a choice: the box always shows the price in the screen's own currency. A different currency on one line would be a new feature, so the field shows the currency without the arrow.
- ⚠️ **Found in the browser: the brand drew the four sums.** The dev shop's brand is yellow, and ÷ × − + came out yellow on white, which nobody can read. The symbols now use the brand made readable: `--app-primary-ink`, written by `partials/brand` from `brand_palette`'s `on_light` and `on_dark`, the same colours the outline buttons use. The tint behind them, the badge, **=** and **Add to cart** stay the brand itself, with the ink that reads on it.

**Built 2026-11-02**: `partials/cart-add-box` restyled, and the shared `.number-key` / `.number-key-op` keys in `app.scss`, which `components/number-pad` wears too; two new icons (`tag`, `box`) in the subset. `CartAddBoxTest` gained two tests: both keypads carry the same keys, and the sums are readable on a pale brand on both themes. Six guards sabotaged and caught, the built stylesheet among them. Looked at in Chromium in the default blue and the dev shop's yellow; light and dark; English and Sorani right-to-left; on a 1366 × 657 screen, where the box fits with **Add to cart** showing; and at phone width. Suite: 1,736 tests, 3 skipped as before.

**The customer and the supplier are searched, not scrolled** (Soran, 2026-11-02: *"add search for Customer&Supplier like "Scan or type…" input type to search and show all at empty or click on it"*). The box reads like the product search: click it or leave it empty and every customer (or supplier) is listed; type and the list narrows by name or phone, in any of the shop's digits. The choice is still the same field underneath, so the walk-in default, *New customer* and everything that reacts to the customer go on working.

**Show the running total large and always visible.** It is the number Soran reads out to the customer.

**Warn without blocking:** below-cost price, low stock, customer over their usual balance. Inline, quiet, non-modal.

### List pages — one pattern everywhere

Filters row (date range, status, category, search) · results table · pagination using the user's `items_per_page`.

- **Sort the newest first** on every transactional list. The thing you need is almost always the thing you just made.
- Show **status badges** (`partly returned`, `returned`, `unpaid`, `partly paid`) so the list answers questions without opening rows.
- Right-align every money column and use `number_format`. Misaligned digits are genuinely harder to read.
- Row actions: **View** always; **Edit/Delete only when unlocked** — otherwise render them disabled with the lock reason as a tooltip. Never hide them, or Soran will think the feature is missing.
- Keep a **Print** and an **Export CSV** on every list.

### Document detail page

Header (number, date, party, status badge) · lines table · totals · payments · **timeline** (created → payment → return → payment) · actions.

If the document is locked, show a **single quiet banner** stating the reason and what would unlock it — *"Locked: 3 units already sold. Delete those sales first."* Not a red alert; it is normal, not an error.

**Previous and next — Soran, 2026-10-30:** *"add go next and go previus button in some pages are need like this second image — for ex i am in INV-00110 and i want go to after this or before this, if tab next go INV-00111 if have and back to INV-00109. this feature for INV,PUR,PRT,SRT,ADJ,PAY,EXP and other page can add this."* The image was the list pages' pagination.

- **Every numbered document's page** carries the pair beside its number, drawn as that same pagination: *‹ INV-00109* and *INV-00111 ›*, each naming where it goes. INV, PUR, SRT, PRT, PAY, EXP, ADJ, and the others with a number of their own — TRF, REP, SWP, ASM.
- **Next is the next number, not the next row.** INV-00111 follows INV-00110 whatever their dates. The numbers are zero-padded to five and run past it (Section 7b), so they are ordered by length and then by text: INV-100000 comes after INV-99999, where text alone would put it first.
- **A deleted document is stepped over.** Its number stays used (Section 8b), but its page does not open, and a link to it would be a 404. So after INV-00110, with 00111 deleted, next is INV-00112. At either end the arrow is there, greyed, rather than gone, so the pair does not move under the reader's hand.
- The ‹ and › are the characters the list pagination uses; both are mirrored by the browser in Kurdish, Arabic and Persian, so *previous* points the way a right-to-left reader goes back.

**Built 2026-10-30**: `App\Support\DocumentSteps`, `<x-document-steps>`, a `steps` place beside the number in the page header, on all eleven pages. `DocumentStepsTest`, seven guards sabotaged and caught; clicked through in Chromium in English and in Sorani. ⚠️ **Found by looking at it in Sorani:** the two halves were rounded where they meet and square at the ends — Bootstrap's pagination rounds its outer corners with physical properties, and this app flips the LTR build with `dir="rtl"`, the same fault already put right for button and input groups. `app.scss` now does the same for `.pagination`, so every list's page numbers are drawn right in a right-to-left language too.

### Destructive actions

Confirm dialogs must state the **consequence**, not ask a generic question.

> ✅ "Delete purchase PUR-54513? Stock will drop by 14 units and the supplier balance will decrease by 950,000 IQD."
> ❌ "Are you sure?"

Type-to-confirm (typing the document number) only for deleting a document that moved stock. Everything else, a plain confirm.

### Feedback

- **Toasts** for success — brief, top-right (top-left in RTL), auto-dismiss.
- **Inline field errors** for validation; never a toast for a form error, because it vanishes before it can be fixed.
- **Disable the save button while submitting.** Double-clicking Save on a sale is the classic way to create a duplicate document.
- Long actions (backup, recheck stock) show progress, not a frozen screen.

### RTL

- Use Bootstrap's **logical properties** (`ms-*`, `me-*`), never `ml-*` / `mr-*`, so one stylesheet serves both directions.
- Icons with direction — arrows, chevrons, back buttons — must **mirror**. Clocks, logos, and product images must not.
- **Numbers and currency stay left-to-right** even inside RTL text.
- Test every screen in Sorani before calling it finished; RTL bugs are invisible in English.

### ⚠️ Blade traps that fail in silence

Three now, all in the same family, all found the hard way. None throws where the mistake is; two throw nowhere at all.

1. **`@php(...)` with a nested expression.** The shorthand cannot cope with the parentheses of an arrow function or a nested call: it compiles to an unterminated `<?php`, swallows the rest of the file, and reports the error at the **last line** — where it reads as an unclosed `@if`. Use `@php … @endphp`.
2. **`@json(...)` with a nested `[`** inside an arrow function breaks the same way. Compute into a variable in a `@php` block first.
3. **A Blade COMMENT that names `@php`.** Blade pairs the `@php` inside the comment with the real `@endphp` below it and stores the span as a raw block — which eats the comment's own `--}}`. The comment then runs on to the *next* `--}}` in the file, deleting every line between. ⚠️ **The page renders empty and throws nothing.** Escape it as `@@php` when writing about it.

⚠️ **`php artisan view:cache` does not catch any of them.** It compiles without running, so a view that will fall over — or silently render nothing — caches "successfully".

⚠️ **Nor does inspecting `Blade::compileString()`.** Blade restores a stored raw block into the compiled output, so every string is still present, merely in the wrong place. Only **rendering the page in a test** tells the difference: `$page->assertOk()` answers 500, or the `assertSee` finds nothing. Every screen in this system should be opened by at least one test for exactly this reason — the one that is not is the one that breaks.

### Print views

A separate minimal Blade layout: no sidebar, no buttons, black on white, logo and shop info from Settings. Use `@media print` and test in a real browser — screen-perfect tables often break across printed pages. Keep the customer's copy to one page where possible.

### A sale's receipt on an 80mm roll — Soran, 2026-12-19

The pre-sale review found that a sale printed only on A4 (and on A5 for a government customer), while most shops here print on a thermal roll. Repair tickets already printed on one (`layouts.roll`, 2026-09-21). Asked how a sale should choose, Soran:

> *"لە ڕێکخستن دیاری بکرێت کامیان بەردەوام بیکات و لە فرۆشتنیش بتوانیت تەنها بۆ ئەو فرۆشتنە بیگۆڕیت"*
>
> — Settings says which one it always prints on, and on a sale you can change it for that sale only.

Asked whether a saved sale should open its receipt for printing straight away: *"لە ڕێکخستنەکان دیاری بکریت"* — Settings decides.

1. **Settings → Receipt paper**: *80mm roll* or *A4*. It is stored as `sale_receipt_paper` (`roll` / `a4`), and **A4 when it was never set**, so a shop that does nothing prints exactly what it printed before.
2. **Settings → Print the receipt as soon as a sale is saved**: `print_after_sale`, **off when it was never set**.
3. **One sale, the other paper.**
   - On the sale's page, Print prints on the shop's paper, and beside it is the other one.
   - On the new-sale screen, while printing on save is on, a choice beside Save says which paper this sale's receipt goes on, starting at the shop's.
   - Neither changes the setting, and nothing is stored on the sale: a reprint starts at the shop's paper again.
4. **A government customer keeps the A5 legal invoice** (Section 9, 2026-10-20) whatever the setting says. The A4 and roll prints stay a click away, by `?paper=`.
5. **Printing on save without a hidden frame.** Every page refuses to be framed (`frame-ancestors 'none'`, `X-Frame-Options: DENY`), and that stays. A saved sale goes to its receipt with `?autoprint=1`. The receipt opens the print window itself, and when printing ends it goes back to the sale's page. The address it returns to is worked out on the server from the sale, never read from the query.
6. **What is on the roll** is the A4 invoice's content in a column 72mm wide:
   - the shop's name, phone and address;
   - the invoice number as a barcode, so a scanner finds the sale again for a return;
   - the date, the customer, and the lines;
   - the total, what was paid and what is left;
   - the amount in words, who served, and the invoice footer.
   One currency, as on the A4 (Soran, 2026-09-19).

**Built 2026-12-19**:
- `App\Support\ReceiptPaper` holds the rules: the shop's paper, the other paper, and whether a sale prints on save.
- **Printing**:
  - `PrintController::sale` picks the paper (`?paper=`, then the government A5, then the shop's).
  - `print/sale-roll` is the receipt, on `layouts.roll`.
  - `print/partials/autoprint` is the print-on-save script, in every layout a sale prints with.
- **Settings**: the paper and the switch are on Settings. The sale page has Print and *Print on* the other paper. The new-sale screen offers the other paper beside Save, while printing on save is on.
- **Line amounts**: they sit on the receipt's outer edge in both directions. In Kurdish they sat one column in at first; measured in the browser, they are 15px from the edge, as the total is.
- `SaleReceiptPaperTest`, 13 tests. 15 guards were sabotaged and all were caught. At first the A4 and A5 printing themselves on save were not, until the tests read those pages too.
- **Driven in Chromium, in Kurdish and English**:
  - the roll is 302px wide, 80mm, with no overflow;
  - a real print window in headless Chromium comes back to the sale;
  - a sale saved from the new-sale screen goes to its receipt, prints, and lands on its page with "Sale saved".
  No console errors.
- Suite: 1,811 tests, 3 skipped as before. The asset build is unchanged.

### Empty states and copy

An empty table is an instruction, not a blank space: *"No sales yet. Create your first sale."* with the button right there.

Follow the interface's own vocabulary consistently — a button that says **Save purchase** produces a toast that says **Purchase saved**. Name things by what Soran controls, never by how the system is built: *"Stock adjustment"*, not *"Create stock_movement record"*.

### Devices

Desktop first — this is a shop counter. But make list pages and the sale screen usable on a **tablet**, since stock counting happens on the shelves, not at the desk.

---

## 10. Worked Example — verify the build against this

**Purchase 1** — Bazaar Mobile · A: 4 @ 200,000 = 800,000 · B: 10 @ 20,000 = 200,000 · subtotal 1,000,000 · **discount 50,000** · grand total **950,000** · paid 600,000 → **owed 350,000**
Batches: **A1** 4 @ 200,000 · **B1** 10 @ 20,000 *(as typed — discount ignored)*

**Purchase 2** — Zagros · A: 6 @ 210,000 = **1,260,000** · unpaid → **owed 1,260,000**
Batch **A2** 6 @ 210,000

**Sale 1** — Rebin, on loan

| Line | Qty | Unit price | Total |
|---|---|---|---|
| A | 3 | 260,000 *(default)* | 780,000 |
| A | 2 | 250,000 *(manual)* | 500,000 |
| **Total** | | | **1,280,000** |

FIFO: line 1 → 3 × A1; line 2 → 1 × A1 + 1 × A2 → **COGS 1,010,000**
A1 → **0/4** · A2 → **5/6** · 🔒 Purchase 1 locked

**Sale return** — 2 units from line 2 → refund 2 × 250,000 = **500,000**
Back in reverse order: A2 gets 1 first, then A1 → A1 **1/4**, A2 **6/6** · COGS reversal **410,000** · Rebin owes **780,000**

**Purchase return** — 3 units to Zagros → credit 3 × 210,000 = **630,000** · A2 → **3/6** · Zagros owed **630,000**

**Purchase return** — 1 unit to Bazaar → credit **200,000** *(default: full unit price, discount share not applied)* · A1 → **0/4** · Bazaar owed **150,000**

### Final position

| Batch | Qty | Cost | Value |
|---|---|---|---|
| A2 | 3 | 210,000 | 630,000 |
| B1 | 10 | 20,000 | 200,000 |
| | | | **830,000** |

**Unit check (A):** 10 in − 5 sold + 2 returned − 4 to suppliers = **3** ✓

| Balance | |
|---|---|
| Bazaar Mobile | 150,000 |
| Zagros Trading | 630,000 |
| Rebin Karim | 780,000 |

| Profit | IQD |
|---|---|
| Revenue 1,280,000 − 500,000 | 780,000 |
| COGS 1,010,000 − 410,000 | −600,000 |
| Gross profit | 180,000 |
| Discounts received (50,000 − 0 applied) | +50,000 |
| **Net** | **230,000** |

Verify: 3 units net sold, all from A1 @ 200,000 = 600,000 ✓ · revenue 3 @ 260,000 = 780,000 ✓

---

## 10b. Acceptance Test — run this before go-live

Section 10 is the readable example. **This is the test.** Every value below is an assertion. Build it as an automated test suite, not a manual click-through, so it can be re-run after every change.

**Fixture:** Product **P**, sale price 30,000 · Supplier **A** · Supplier **B** · Customer **C**

---

### T1 — Purchase, same product twice, with discount

**PUR-1** (Supplier A), unpaid:

| Line | Qty | Unit | Total |
|---|---|---|---|
| 1 | 3 | 10,000 | 30,000 |
| 2 | 2 | 12,000 | 24,000 |
| Subtotal | | | 54,000 |
| Discount | | | −4,000 |
| **Grand total** | | | **50,000** |

- ✅ **B1** = 3 @ **10,000** and **B2** = 2 @ **12,000** — costs exactly as typed, discount not applied to either
- ✅ Supplier A balance = **50,000**
- ✅ `B1.sequence < B2.sequence` (same timestamp — this is what makes FIFO order deterministic)
- ✅ Two `stock_movements` rows, `reference_type = 'purchase'`, quantity +3 and +2

### T2 — Second purchase, paid in full

**PUR-2** (Supplier B): 4 @ 15,000 = **60,000**, paid in full
- ✅ **B3** = 4 @ 15,000 · ✅ Supplier B balance = **0** · ✅ Stock = **9**

---

### T3 — Sale spanning two batches

**INV-1**: 4 units @ 30,000 = **120,000**. Customer pays **100,000**.

- ✅ FIFO takes 3 × B1 @ 10,000 + 1 × B2 @ 12,000 → **COGS = 42,000**
- ✅ **Two** movement rows: `m1` (B1, −3) and `m2` (B2, −1), both with `reference_item_id` set
- ✅ B1 **0/3** · B2 **1/2** · B3 **4/4** · Stock **5**
- ✅ Customer C balance = **20,000**

---

### T4 — 🔴 THE CRITICAL TEST: three separate single-unit returns

Return 1 unit, three times, as three separate documents.

| Return | Batch restored | Cost reversed | State after |
|---|---|---|---|
| #1 | **B2** | 12,000 | B2 **2/2** |
| #2 | **B1** ← moves on | 10,000 | B1 **1/3** |
| #3 | **B1** | 10,000 | B1 **2/3** |

- ✅ Stock = **8**
- ✅ Every return movement has `reverses_movement_id` pointing at `m1` or `m2`
- ✅ **`quantity_remaining` never exceeds `quantity_in` on any batch** — assert this globally after every test

> **This step is where a wrong implementation reveals itself.** Re-deriving "reverse order" from scratch each time sends all three units to B2, giving `quantity_remaining = 4` on a batch whose `quantity_in` is 2, while B1 stays empty forever. Stock totals still look right, so nothing appears broken — but every later sale draws the wrong cost.

**Balance effects** — customer owed 20,000, each refund is 30,000:

| Return | Applied to balance | Paid out in cash |
|---|---|---|
| #1 | 20,000 → balance **0** | 10,000 |
| #2 | 0 | 30,000 |
| #3 | 0 | 30,000 |

- ✅ Balance floors at **0** and never goes negative
- ✅ Three `payments` rows with `direction = out`
- ✅ Sale status = `partly_returned` (3 of 4 units back)

---

### T5 — Delete return #3

- ✅ B1 back to **1/3** · ✅ Stock **7** · ✅ its movement row gone
- ✅ **30,000 cash back in**
- ✅ B1 matches its T4-step-2 state **exactly** — this proves `reverses_movement_id` reverses cleanly

### T6 — Purchase return against a fully-paid purchase

Return 2 units to **PUR-2** → credit 2 × 15,000 = **30,000**

- ✅ **B3** is deducted → **2/4** *(its own batch — NOT the oldest)*
- ✅ Supplier B balance stays **0**, never negative
- ✅ **30,000 recorded as cash in** from the supplier
- ✅ Stock **5**

### T7 — Stock adjustment out (damage)

1 unit, reason `damage`
- ✅ FIFO picks **B1** (oldest with stock) → **0/3**
- ✅ Written off at **10,000**, the true FIFO cost
- ✅ **No balance changes** — stock moves, money does not
- ✅ Stock **4**

### T8 — Oversell is blocked

Attempt a sale of 6 units
- ✅ Rejected with *"Not enough stock: 4 available"*
- ✅ **Nothing written** — no movements, no partial sale, no document number consumed

---

### Final assertions

| Batch | Remaining | Cost | Value |
|---|---|---|---|
| B1 | 0 / 3 | 10,000 | 0 |
| B2 | 2 / 2 | 12,000 | 24,000 |
| B3 | 2 / 4 | 15,000 | 30,000 |
| | **4 units** | | **54,000** |

| Balance | Expected |
|---|---|
| Customer C | **0** |
| Supplier A | **50,000** |
| Supplier B | **0** |

**Integrity check:** `SUM(stock_movements.quantity)` for P = +9 − 4 + 1 + 1 − 2 − 1 = **4** ✅ equals `products.quantity` and `SUM(quantity_remaining)`

**Profit:**

| | IQD |
|---|---|
| Revenue 120,000 − 60,000 returned | 60,000 |
| COGS 42,000 − 22,000 reversed | −20,000 |
| Gross profit | 40,000 |
| Discounts received | +4,000 |
| Damage write-off | −10,000 |
| **Net** | **34,000** |

Cross-check: 2 units net sold, both from B1 @ 10,000 = 20,000 ✓ · revenue 2 × 30,000 = 60,000 ✓

---

### Assertions to run globally, after every test

1. No batch has `quantity_remaining > quantity_in`, and none is negative
2. `products.quantity` == `SUM(stock_batches.quantity_remaining)` == `SUM(stock_movements.quantity)`
3. No customer or supplier balance is negative
4. Every balance equals the latest `account_transactions.balance_after`
5. Every `stock_movements` row for a sale or return has `reference_item_id` set
6. No `document_no` appears twice

### The same assertions, against the real shop — Settings → Data check

The six above guard the engine against the developer. `DataIntegrityService`
asks them of live data instead, where the risk is not a bug in the FIFO code but
a power cut mid-sale, a backup restored from the wrong hour, or a row edited
straight in phpMyAdmin. Seventeen checks in four groups, each one set-based SQL
rather than a loop, so five years of trading still answers in under a second.

Every finding is one of two kinds, and the page sorts by it:

- **Can be rebuilt** — a cache drifted. `products.quantity`, a balance, a
  document status: all derived, so the truth survives and the figure can be
  recomputed. Recheck stock is linked from the finding.
- **Needs a person** — two records that cannot both be right, and nothing else
  can say which. A batch against its own movements, a ledger that stops adding
  up, an invoice that disagrees with its lines.

Beyond the doc's six it also checks: each batch against its own movements *one
by one* (two batches wrong in opposite directions cancel in a total); the ledger
as a **running chain** rather than only its last line (a balance cache written
from a broken chain matches its final row perfectly, so the simpler check passes
with an entry missing from the middle); document and return totals against their
lines; `grand_total = total − discount`; nothing overpaid; nothing returned more
than sold; derived statuses; the Cash Customer at zero; services holding no
stock; counters ahead of every number used; and every polymorphic link this
section marks "no database FK, enforce in code".

Two rules the checks follow, both learned from false alarms:

- **Live documents only** for the totals and status checks. Reversing a sale
  removes its lines (`reverseStock()` ends with `items()->delete()`), so a
  deleted invoice keeps a total with nothing behind it — by design, since the
  lines it had are in the activity log's snapshot. Reported as damage it would
  cry wolf on every delete the shop makes.
- **A soft-deleted parent is not an orphan.** A movement belonging to a deleted
  sale is how a reversal is recorded. Only a parent gone from the table entirely
  counts.

The page is read-only, deliberately: a contradiction is evidence, and repairing
it before it has been read destroys the only record of what went wrong.

---

## 11. Build Order

1. Laravel install, Breeze auth, roles + permissions, localization, timezone, settings
2. Migrations for **all** tables, with indexes and soft deletes from the start
3. Master data CRUD — categories, products, suppliers, customers, users
4. **Purchase + `stock_batches`** — the foundation
5. **Sale + FIFO consumption + `stock_movements`** — reproduce Section 10 exactly before going further
6. Payments + `account_transactions` + balances
7. Returns (both kinds)
8. Lock rules + editing + deleting
9. Stock adjustments, expenses
10. Statistics, activity log, printable invoices
11. Backups configured and a restore tested — before go-live, not after

> **Do not build editing before create works.** Get Section 10b's acceptance test passing first — editing is a layer on top of correct create logic, and building both at once means debugging two hard things simultaneously.

**Unit-test these:** FIFO spanning multiple batches · **repeated partial returns on one line that spanned two batches** (return 1, then 1, then 1 — the third must land in the first batch, not the second) · deleting a return and confirming batches match their pre-return state exactly · cumulative `quantity_returned` · lock conditions · discount share on purchase returns · **two concurrent sales of the same product** (the locking test — run it with real parallel requests, not sequential calls).

---

## 12. Task Log

| Date | Done | Next |
|---|---|---|
| 2026-11-02 | **Two month-end dates** (Soran: *"fix both"*, after asking what they were). The archive screen suggests *the end of last month*, but on seven days a year (29–31 March, 31 May, July, October, December) one month back from today overflowed into this month — on 31 October it suggested 31 October, which the form and the server then refused, so the date had to be typed by hand; it now suggests the true end of last month. Nothing could be archived wrongly before: the server refuses any date from today on. And `licence:issue --months` counts calendar months (Section 8f). Both held by tests on their bad days. Then the whole suite was run as if it were seven risky days (`faketime`: the 1st of November, March and January, the 31st of October, January, March and December): only `ProfitBreakdownTest` and `TrendChartTest` failed, on every 1st — their trade sits at the start of this month or a few days back, and the report shows this month — so both clocks are pinned to 20 October 2026 like `AccountingAgreesTest`, and pass on all seven. | — |
| 2026-10-31 | **The one-pixel scrollbar on the dashboard and the product page** (Section 9, stock check). *"fix the dashboard and product page scrollbar too"*: all five table boxes on the two pages scroll sideways only (`overflow-y-hidden`), as the stock check's already do — none holds a dropdown that hiding the vertical overflow could cut off. Measured in Chromium with its scrollbars shown, before and after; `ScrollbarTest` holds every table box on both pages. | — |
| 2026-10-31 | **A stock check sent to someone** (Section 9). *"i want send stock check request to from admin to other users to start … results show by both user and admin"* — one person per round, told by the bell, the phone and a dashboard card; they count and the admin fixes from To fix; the figure shows after one count, as he chose, and the **first count is kept** for the report's *Counted again*. A count that agrees, typed into Wrong, now says *Confirm — the shelf agrees* in green (his question about typing 4). The scrollbar in his screenshot was one pixel of rounding; gone on the stock check's tables. Found on the way: **Start fresh** did not clear stock checks — it would have failed outright on a counted second-hand product, and numbered the next round CHK-00001 twice; fixed. A skipped product showed its figure in a blind round; fixed. 31 new strings. Twenty-six guards sabotaged and caught. Suite: 1,686 tests; all pass on SQLite and MariaDB except two in `AccountingAgreesTest`, which fail on any 31st after a 30-day month (and 29–31 March): its "last month" is `now()->subMonth()`, which on 31 October is 1 October. Red on main as well. At Soran's word — *"yes fix next product and date test, then push"* — the test's clock is pinned to 20 October 2026: pinned to 31 October it fails twice and to 1 November four times, because days 3 to 8 of "this month" are in the future on the 1st to the 7th, a second trap the no-overflow date alone would have left. And **Next product** is drawn only once the product on screen has an answer. Suite after both: all pass on SQLite and MariaDB. | Soran: Start fresh does not clear transfers, repair jobs, swaps or assemblies either, which have numbers that go back to 1 too |
| 2026-10-30 | **Stock check** (Section 9). *"another thing is stock check manually, for ex in Stock Check show PD-17L-UK In stock, batches, movments... and Show Confirm …, Skip …, Wrong (mean need correction by ADJ or return)"* — and his four extras. Rounds numbered CHK-00001 over every product, one category or one stock room, in shelf order; each product shows its stock, rooms, open batches and last movements; **Confirm**, **Skip** (it comes back after the rest) or **Wrong** with the count typed, then the ADJ now on the main room or **To fix** with a note. The stock is read again on every answer, so a sale during the count refuses it. Blind count, scan to open, *last checked* on the product and a *not checked for 30 days* filter, and the report — on screen and printed — with values at cost for a reader who sees cost, the unadjusted ones marked *estimate*. `stock_checks.view` and `stock_checks.count`. 104 new strings in Sorani, Arabic and Persian. Nineteen guards sabotaged and caught, three after tightening the tests; CI on MariaDB found the adjustment's reason written outside its enum, which SQLite stores without a word. Suite: 1,676 tests on SQLite (3 skipped as before) and on MariaDB (2 skipped, as in CI). | Soran to run the update (migration 000062), give staff the two permissions, and count one shelf |
| 2026-10-30 | **Previous and next on every numbered document, and a menu that keeps its place** (Section 9b). *"if tab next go INV-00111 if have and back to INV-00109 … for INV,PUR,PRT,SRT,ADJ,PAY,EXP and other page"*: eleven pages carry *‹ INV-00109 · INV-00111 ›* beside the number, by number (length, then text, so past 99,999 too), deleted documents stepped over, greyed at the ends. *"left slide after reload … not stay show scrolled before reload"*: the sidebar's scroll is kept for the tab and put back before the first paint. Pagination's corners put right in right-to-left, which every list's page numbers had wrong. Five new strings. Seven guards sabotaged and caught, two more in the browser. Suite: 1,653 tests, 3 skipped as before. | — |
| 2026-10-20 | **What the invoice says, and how** (Section 9). *"set numbers language -> have curency Symbol or not -> text color -> INV-009 show as 009 or not -> … " - " or empty " " -> … "١ دانە" or just show " ١ ""*. Invoice options on the designer: 123 · ١٢٣ · ۱۲۳ for the figures, the currency symbol on the total, the invoice number as it is or the number only, a dash or nothing for an empty layer, the quantity with its unit or without, and the invoice's own word for each unit (pcs → دانە); a text colour on every layer. The designer shows each choice as it is made, and the browser was held to the print's own words. Kurdish hundreds are two words now — *شەش سەد* — everywhere, at his word. 14 new strings. Sixteen guards sabotaged and caught. Suite: 1,645 tests, 3 skipped as before. | Soran to choose his options |
| 2026-10-20 | **The invoice designer** (Section 9). *"should layers are changeable and sizes with fonts … product have more one line … use best tool to design invoice inside system"*. Settings → Invoice designer: his paper with every layer drawn on it, dragged and resized with interact.js, font size, bold and show per layer, the item lines' row height and column lines; his own font uploaded, checked by its first bytes; the item rows grow with their names and draw their line after, and the browser moves what does not fit on to more sheets. The paper upload moved here from Settings. 42 new strings in Sorani, Arabic and Persian. Sixteen guards sabotaged and caught; three faults found only by driving it. Suite: 1,625 tests, 3 skipped as before. | Soran to upload his cleaned paper and his font, and print one |
| 2026-10-20 | **The government invoice on Soran's own paper** (Section 9). He sent the book's design as a PDF — *"please use this without change any thing, and text need rtl if arabic and kurdish, and lrt if english"*. Settings takes a picture of the blank A5 sheet (`invoice_a5_paper`); with it, the page prints the sheet whole and writes only the sale on it, at places measured off his PDF in millimetres, eleven lines a sheet and more sheets for more. Every value reads in its own direction, on the paper and on the drawn page. Without a paper, the drawn page, as before. Two new strings in Sorani, Arabic and Persian. Nine guards sabotaged and caught; a test found the file response caching the paper publicly. Suite: 1,607 tests, 3 skipped as before. | Soran to upload his paper in Settings |
| 2026-10-20 | **Second-hand several at once, and government customers with an A5 invoice** (Section 9), both decided with Soran first. *How many* on the second-hand form makes that many one-unit items, each with its own barcode, on one purchase; paid now is checked against the whole deal. `customers.type` (normal / government) gives Customers two lists; a government customer's sale invoice prints on A5 portrait, laid out as his own legal invoice book, nothing added to the book — a receiver's line and a stamp box were tried and taken out at his word, because the book has the room — the amount in words in Kurdish after تەنها in the total band, and `invoice_tagline` for its banner. Twelve new strings in Sorani, Arabic and Persian. Ten guards sabotaged and caught; a browser found the tagline cutting the letter م in two. Suite: 1,599 tests, 3 skipped as before. | Soran to set the tagline and mark his government customers |
| 2026-10-20 | **Sections: the shop's half, built** (Section 8h). The 2026-10-19 row below waited for a panel that had been running since September — read off this repository's stale copy of `PANEL_DOC.md`; corrected in 8h. Mapped first, which found five places one permission check does not reach — buying second-hand opens with `purchases.create`, currencies have no key, a half-drawn currency box would reset a setting on save, the users editor's `sync()` would drop hidden keys, and the purchase room box — and each was built for. A browser found a sixth: the users form's menu preview. `SectionsTest` 28 tests, seventeen guards sabotaged and caught, the accounting tests green with all six off, and Hamza's three driven in Chromium. Suite: 1,578 tests, 3 skipped as before. | The panel's Sections card, in its own repository |
| 2026-10-19 | **Sections a shop can do without** (Section 8h), decided with Soran and written down; **nothing built yet**, by his choice. Halabja-phone needs no stock rooms, second-hand or repairs, and he wants to try a new page on one shop before every shop has it. Six sections are switchable — stock rooms, second-hand, repairs, take apart & build, swaps, currencies — by `SHOP_SECTIONS_OFF` and `SHOP_SECTIONS_ON` in the shop's `.env`, which the panel owns. Not priced, so not in the licence. Off is a permission nobody holds, the admin included; nothing is deleted and the books never move; stock in a back room or an open repair job refuses the switch. The panel's half is `PANEL_DOC.md` Section 6b. | Build it with the panel |
| 2026-09-11 | **The suite runs on MariaDB now, and CI runs it there on every pull request.** This is the root cause of both outages this week, not a nicety: SQLite cannot see a MySQL fault, so `as lines` and the 1690 overflow were each green across 767 tests while the shop was down. A first honest run gave **540 passed, 230 failed** — and reading all 230 rather than the first few is what made this tractable, because **227 of them were one cascade and only three were real**. The cascade: four test classes genuinely destroy the database they run against, and they are right to — restoring a backup means dropping every table, proving the batch lock means committing what a rollback would hide, and one test drops `migrations` on purpose to see what the banner does when it cannot ask. On SQLite that costs nothing, because `:memory:` is a private throwaway. **On MySQL, DDL commits**, taking the transaction `RefreshDatabase` was relying on and the shared schema with it — so one such test near the front left every later test failing with *"table doesn't exist"*, pointing nowhere near the culprit. `tests/UsesItsOwnDatabase.php` gives each of those four a scratch database to wreck and drops it afterwards; the run now leaks nothing. **The three real faults** were all in tests rather than in the shop, which is itself the finding: `DB::statement('drop index …')` is SQLite syntax and MySQL wants `ALTER TABLE`, so it goes through the schema builder; `assertSame(3, …->sum(…))` failed because **MySQL returns an aggregate as a string** where SQLite gives an int — every figure in the app already casts, the assertion had not; and two `install:sql` cases assert what happens on a driver that *cannot* be dumped, which on MySQL does not exist, so they skip rather than being reworded until they go green on both engines and test neither. Four other failures looked real and were not — each passed alone, and only the cascade made them look like bugs, which is the argument for isolating before diagnosing. Result: **MySQL 770 tests, 768 passing, 2 skipped; SQLite 770, 769 passing, 1 skipped**, and no change to SQLite's runtime. The workflow also gained `main` to its push branches — CI had never once fired on the default branch. Verified against MariaDB 10.11 by hand; MySQL 8 is untested, and the shops run MariaDB. | Panel: schema and migrations |
| 2026-09-12 | **"Customers owe the shop: 222,000" and half an empty card — Soran drew a question mark in the space, and he was right to.** A total cannot tell a shopkeeper the one thing that decides what to do about it: whether that is one customer who has not paid or twenty who each owe a little. The first is a phone call this afternoon; the second is how a shop works, and 222,000 looks identical either way. So the card now carries the total, **how many accounts it is spread across, and the three largest by name** — "ring Hawkar" is something a person can act on before lunch and a number is not. Three, because this sits in half a card beside a figure and a list long enough to scroll has stopped being a summary. **Two things the existing suite caught, both correctly.** The first version used `@continue` to drop the card for a reader without the permission, and `SecurityTest` failed with the rule written into it in words: *"a missing one says the shop has no such figure; a masked one says there is one and it is not theirs."* The card stays, masked, and only the NAMES are withheld. And a test manufacturing an overpaid supplier to prove a credit balance could not net off a real debt was stopped by the suite's own invariant check — Section 4 forbids a negative balance outright, so that guard was defending against an impossible state; the filter's real job is keeping SETTLED accounts out of the count, and the comment claiming otherwise was corrected rather than left to be believed. Suite: 803 tests, 801 passing. | Soran's list is done |
| 2026-09-12 | **The row buttons were 32×38 and the category filter was the wrong control entirely — both measured rather than eyeballed.** Soran circled the action buttons and wrote *"fix his input sizes"*, and opening the rendered page with a ruler is what turned two matters of taste into two defects. **The buttons were 32 wide by 38 tall**: not square, and narrower than a thumb. This shop is run from an iPad behind a counter and 32px is under every touch-target guideline there is — they felt wrong because they were being missed. Now 38×38, and **44×44 under `pointer: coarse`**, which asks the real question rather than guessing from screen width: a small laptop with a trackpad wants the compact row. **The category filter was `<select multiple size="1">`, and the size was the symptom.** A multiple select is a LIST BOX and no browser will render one as a dropdown however small you ask — Chrome gave it 40px beside 31px fields, and iOS Safari collapsed it to a box reading **"0 Items"**, the operating system's own wording, saying nothing about categories at all. Replaced by a dropdown of checkboxes: same field name, same values, nothing behind the screen knows the difference, and it says "All categories" or "Mobile accessories" or "3 chosen" in the shop's own language. Every control on that row now measures 31px, and a checkbox is a far bigger thing to hit with a thumb than a row in a native list box. Verified by measuring again afterwards, and under both pointer types. Suite: 799 tests, 797 passing. | The last of Soran's list: the customer/supplier owes-cards |
| 2026-09-12 | **The trend chart reads over four weeks, this month or three months.** The last of Soran's chart notes. Named windows in the query string rather than a pair of dates — this is a switch beside a chart, not a filter, and "from 2026-08-16 to 2026-09-12" is a thing to type rather than a thing to press; the lists have real date fields for that job. An unknown name falls back to four weeks instead of throwing, because it arrives from a URL and a dashboard is not the place to argue with one. **The heading changes with the switch, and the existing suite is what forced that:** the first version put the button's own short label in the heading, `TrendChartTest` went red on "The last four weeks", and following the failure rather than editing it out showed the real fault — a chart headed *The last four weeks* while showing this month is worse than one with no heading at all. So each window carries two labels: two words for the button, a sentence for the heading. **The switch is a slot on the chart component, not a feature of it.** The component is handed days and told to draw them; it has no idea whether its caller can offer other days, and a product's own page reads one window where the dashboard reads three. Suite: 795 tests, 793 passing. | Soran's list: action buttons, input sizes, the owes-cards |
| 2026-09-12 | **A sparkline behind every dashboard figure — and it is deliberately colourless.** Soran asked for *"a small one line chart"* in the tiles: a tile says what today was, and cannot say whether today was normal, which is the question somebody at the counter actually has. Four weeks of shape, no axis, no grid, no hover — a sparkline is a word in a sentence, not a chart, and anything inviting measurement belongs on the trend chart below, which exists and is better at it. **The colour decision is the part worth recording, because the obvious answer was wrong.** Painting each tile in its measure's colour from that chart — blue sales, orange purchases — links the two nicely, and three of the four tiles can do it. Expenses is not on that chart and there is no fifth tone: orange said it was purchases, and grey said it was the shelf's worth, because tone 0 already reads grey by design (`validate_palette.js` marks it below the chroma floor, correctly — it is the level band, set apart from the flows on purpose). **Two lines the same colour meaning two different things on one screen is a worse fault than no mapping at all**, and the mapping was never load-bearing: every tile is labelled, the chart has its own legend and end labels, and colour only does real work when several lines SHARE one plot. So the tiles say "shape" and the chart says "which", and identity stays in the words where a colourblind reader and a printed page can both reach it. **Each line is behind the same wall as the figure above it** — a chart is data too, and the shape of somebody's purchasing is worth withholding from a reader kept out of that screen. The shelf's line also goes through `cost_seen()`, all-or-nothing: a line drawn from nulls would be a picture made out of the very figures Section 2 is hiding. Verified by removing both guards — two tests go red. `DailyTotals::expenses()` is the one query that did not already exist; the other three come from the pass the trend chart already makes. Rendered light and dark. Suite: 793 tests, 791 passing. | Soran's list: the trend chart's period picker, action buttons, input sizes, the owes-cards |
| 2026-09-12 | **The row's own number opens it, the eye is gone, and every dated list has Today / This month.** Two more from Soran's list. **The document number is the link now** — `INV-`, `PUR-`, `SRT-`, `PRT-`, and the customer and supplier names beside them. The Products list already worked this way and every other list did not: they had only an eye button, in the last column, which is not where anybody looks first. Section 9b's *"View always … never hide them, or Soran will think the feature is missing"* was written when the eye was the ONLY way in; once the title opens the record, the eye is the crutch after the leg has healed. **What it did not do is use a new component.** `x-document-link` already existed, already handled the permission check and a deleted record, and its `label()` already fell back from `document_no` to `displayName()` to `name` — so it covers names as well as numbers. A `record-link` was written, then deleted unread, because two components doing one job is how they drift. **Its own docblock was wrong, and that is fixed too:** it claimed payments and adjustments have no detail page, while `DocumentLink::PAGES` lists both — a comment saying the opposite of the code is worse than no comment. **Removing the eye left an empty column with a heading over it**, which is a worse defect than the redundancy was, so Print went there instead: it is the one thing a shop does to a finished document from a list, and doing it without opening the record saves the trip. It opens in a new tab, or the printed sheet replaces the page and the shopkeeper's place in a filtered, paged list goes with it. **The date presets** carry the rest of the query with them — somebody who has narrowed to one customer and presses "This month" means *this month, for that customer* — and the one in force is marked. ⚠️ No "this week": the week starts on Saturday in Iraq and on Monday in Carbon's default, and a preset that means different days to the shopkeeper than to the code is worse than none. Suite: 790 tests, 788 passing. | Soran's list: tile sparklines, action buttons, input sizes, the owes-cards |
| 2026-09-12 | **The till's search found nothing for a SKU, and a code sat on the wrong side of every RTL screen.** Both from Soran using the real shop. **The search matched `name` only** on a partial term — a SKU or barcode was matched exactly, as a whole string, so typing `BT208` out of `GD-BT208` returned nothing and the box looked broken. At a till that is the wrong way round: the SKU is printed on the box in your hand, the name is whatever somebody typed months ago. Now all three match partially, with a code the term *starts* ranked above a name that merely contains it, and the whole-code scan still adds straight to the cart. ⚠️ The `orWhere`s are wrapped in a closure, because ungrouped they escape `active()` and `ofKind()` and the till would be offered a discontinued product to sell — there is a test for that alone. **The alignment is a rule of HTML rather than a mistake in the markup:** `dir="ltr"` on a BLOCK element sets its ALIGNMENT as well as its direction, so `GD-BT208 · 6972496470268` was correctly ordered and wrongly placed — hard against the left edge under a name on the right. Three of the four languages here are right-to-left, so it was wrong on three screens out of four, everywhere a code appeared. `.app-code` is an inline-block instead: LTR inside, one box the parent aligns from the outside. Applied to the SKU, barcode, document-number and date lines on eight screens; the trend chart and the printed layouts keep `dir="ltr"` on the block, because those want the alignment too. Rendered in Kurdish and looked at, not reasoned about. A test also fails if the SCSS is changed without `npm run build` — the fix would otherwise ship without its CSS. Suite: 786 tests, 784 passing, 2 skipped. | The rest of Soran's list: document numbers as links, quick date filters, tile sparklines, action buttons, input sizes |
| 2026-09-12 | **A refused sale threw the whole basket away.** Found by Soran at a real till: he rang up the Cash Customer without paying in full — Section 4 forbids that, correctly — and got the message back with an **empty cart**, every line to be scanned again to fix one field. At a till with a queue that is the difference between a correction and a disaster. **Nothing was ever lost.** `store()` has always answered with `withInput()`, so the lines were sitting in the session the whole time; nothing read them. The cart is seeded from `$cartLines`, and `create()` filled that in only when resuming a held cart, so a failed submit rebuilt the page from nothing while its own data went unused. Two halves each doing their job that had never been introduced — which is why no test caught it and why the bug is invisible in either half read alone. `HeldCartController::rebuild()` already produced exactly the right shape, currency and stock and below-cost and all, and the only thing tying it to a held cart was where the lines came from; split out as `linesFor()`, both screens now prefer old input over a held cart. Deliberately tolerant of half-typed lines: these come from a request that FAILED validation, so a missing quantity is the expected case, and refusing to render would lose the basket a second time for the same reason. Purchases had the identical hole and are fixed with it — and there the posted lines carry `entered_currency`, so Section 6b holds: a line typed in dollars comes back in dollars. Four tests, three of which go red against the old code; the fourth asserts a fresh screen is still empty, which is what stops the fix from over-correcting. Suite: 779 tests, 777 passing, 2 skipped. | — |
| 2026-09-12 | **`public/build.zip` deleted — 0.7 MB that nothing had ever read.** It blocked an update on Soran's server: he had removed it there, and the panel refused to pull over the deletion. Looked at rather than simply restored, and it turned out to deserve the deletion. It was committed on 2026-09-09, **one day after `public/build/` itself started being tracked**, so it was already redundant when it arrived — a leftover of the upload-a-zip deploy that committing the folder had just replaced. Nothing referenced it: not the code, not the docs, not CI, and `shop:provision` copies the folder and never the zip. What it was instead was a second copy of the assets that could silently fall out of step with the first, in every clone and every pull. Gone, and `.gitignore` now names it and `build.tar.gz` so neither can come back by hand. | — |
| 2026-09-12 | **Two people deleting the same invoice: one saw "deleted", the other saw a bare 404.** Found by Soran testing the real system with two users, which is the kind of fault no suite finds because **nothing was wrong with the data** — the invoice was deleted once, its stock was put back once, the locks held exactly as they should. What was wrong was the sentence. A shopkeeper shown *404 Not Found* does not conclude that a colleague got there first; they conclude the system is broken, and the true answer is something they actually need, because it tells them the record is gone rather than that their click failed. **The controller never got the chance to say it.** `destroy(Sale $sale)` is resolved by route model binding BEFORE the method runs, and that binding does not see soft-deleted rows: it throws, the framework turns it into a 404, and not one line of the controller is reached. So the same hole was in **all seventeen** `destroy` methods — sales, purchases, returns, payments, expenses, adjustments, products, customers, suppliers, users — for the same reason, and the answer belongs at the edge rather than seventeen times over. `App\Support\AlreadyDeleted` answers a delete that arrived second with the list it came from and a plain warning. **It only speaks when it is sure:** it looks the row up again `withTrashed()`, and an id that never existed still gets its ordinary 404, because "somebody else deleted this" would otherwise be an invented explanation offered to every mistyped URL — there is a test for that specifically, and it is the one that keeps the fix honest. Verified by removing the handler: two of the four tests go red. This is the same family as task #22 one step earlier — not *where do I land after deleting*, but *what if it was already gone*. Suite: 775 tests, 773 passing, 2 skipped. | — |
| 2026-09-11 | **The deadlock the earlier proof could not reach — found, measured and fixed.** Yesterday's row ends by saying a green run is evidence about overselling, numbering and balances *but not about lock ordering*, "because nothing reachable through a sale can test it". That was the honest limit of the proof, and it turned out to be hiding a real fault. **A sale takes the SALE document counter; a return takes SALE_RETURN — different rows.** So the serialisation that makes two tills safe does not apply between a sale and a return, and those two met on the same product locking its rows in opposite directions: `consume()` oldest batch first, `reverseMovements()` newest first, `restoreForSaleItem()` in whatever order the engine returned a `whereIn`. Racing six, **three were killed by MariaDB 10.11 to break the cycle**. Ordering the batch rows alone moved the cycle rather than closing it — the `products` row is a lock target in its own right, UPDATEd by `syncProductQuantity` and locked by the foreign key on every line insert — so a sale held products and wanted batches while a return held batches and wanted products, one table along. `FifoService::claim()` now takes both, products then batches, each ascending by `id`, and is called at the **top** of each transaction rather than inside `consume()`: a sale inserts its lines, and takes that foreign-key lock, before it ever reaches the stock. Ascending id rather than FIFO order, because FIFO sorts by `received_at` and a back-dated delivery puts a new row in the middle. **Measured both ways, same command, same load:** without the claim 7 of 12 killed, with it 0 of 12 over three runs. **Why it survived this long:** a deadlock corrupts nothing — InnoDB rolls the victim back whole — so every assertion about stock, numbering and balances stayed true, and what the shopkeeper got was a 500 on a sale that should have worked, at random, only when busy. `stock:prove-locking --mixed` races sales against returns and reports a deadlock as its own ending rather than folding it into "did not sell"; `ConcurrencyTest` gained the case, and it fails against the old code. **One thing the tool got wrong first:** the verdict subtracted no returns, so it reported a lost balance update that had not happened — corrected, because a tool that cries wolf about the ledger is worse than no tool. Suite: 770 tests, 769 passing on SQLite and 768 on MariaDB, 0 failing on either. MariaDB removed afterwards. | — |
| 2026-09-11 | **Concurrency proven on a real database, for the first time.** Soran asked the plain question a shopkeeper asks — what happens when two people sell at once, or use the system at once — and the honest answer until today was *nobody knows*. The suite runs on SQLite, where `lockForUpdate()` is a silent no-op, so `ConcurrencyTest` skips itself; `stock:prove-locking` existed to answer it properly and **had never once been run**. It did not work. Its racers took `Customer::firstOrFail()`, which in a seeded shop is the Cash Customer, then sold on loan — so every till was refused by the business rules before it reached a lock. Its own error handling is what saved it: it said *"the check could not run, this says nothing about the lock"* rather than reporting the silence as a pass. A second fault: it expected `intdiv(stock, want)` sales without capping at the number of tills, so eight tills filling eight of a possible ten slots were reported as a deadlock. Both fixed, then five runs on MariaDB 10.11, all green — 2 tills for 5 units, 6 for 10, 8 for 20, **10 fighting over a single unit**, 12 taking one each. Nothing oversold, every invoice number distinct, the balance exact to the dinar. **And it now checks all three things Section 5 names, not one.** Overselling is the loudest failure; two sales sharing an invoice number and a balance that lost an update are just as broken and completely silent, and the data to check them was already sitting in the run. **The finding worth keeping is why no deadlock could be produced.** `document_no` is taken *inside* the sale's transaction with `lockForUpdate()` on the counter row, so that row is held until commit and every sale in the shop serialises from its first statement. Proved rather than assumed: the multi-item race — eight tills, three items, half of them ringing the basket up backwards — was re-run with `SaleService`'s product-order sort commented out and passed identically. So the sort is defence in depth, not the thing holding the line, and **a green run is evidence about overselling, numbering and balances but not about the sort**, because nothing reachable through a sale can test it. Said plainly in the command's own docblock, so the next reader does not mistake the scope of the pass. The cost is throughput, not correctness: one sale at a time shop-wide, at a few tens of milliseconds each. The other multi-product consumers were read rather than raced — both return services sort by product before locking, and a purchase only inserts batches, so ordering cannot bite there. Suite: 770 tests, 769 passing, 1 skipped. MariaDB removed afterwards. | Panel: schema and migrations |
| 2026-09-11 | **The charts 500'd on MySQL, and every test was green.** `SQLSTATE[22003] 1690: BIGINT UNSIGNED value is out of range in 'quantity * unit_cost'`, on his local copy and on the server, the morning after the trend chart shipped. `stock_movements.quantity` is a **signed** integer — a movement out of the shop is negative — and `unit_cost` is an **UNSIGNED BIGINT**. MySQL promotes a signed-by-unsigned product to unsigned, so the instant a negative quantity meets a cost the expression wraps and the query dies. **SQLite has no unsigned types at all**, so the same SQL runs perfectly in all 767 tests. Two of my new queries did it: `stockValue()` summed `quantity * unit_cost` over *every* movement, incoming and outgoing; `flows()` summed `-quantity * unit_cost` over sales *and* sale returns, where a return's quantity is positive so negating it goes below zero. Every pre-existing query happened to be safe — each one filtered to rows whose sign it had already accounted for — which is exactly why nothing caught it: the codebase was correct by a series of local judgements, and I made two more without knowing that was the rule. **Reproduced before fixing**, on real MariaDB 10.11: the old expressions raise 1690 on three movement rows, the new ones return 282,000 on the shelf and 18,000 of cost. Then all four screens driven through the real router on MariaDB — dashboard, reports, reports over a whole year, a product's page — 200 with the chart drawn. The fix is not the cast, it is removing the judgement: `StockMovement::VALUE`, `StockBatch::VALUE` and `StockBatch::PAID` name the three expressions once, with the cast inside, and **all eleven call sites now use them** — including the ones that were already safe, because a rule that applies to some of the multiplications is a rule nobody can check. `UnsignedCostTest` tokenises `app/` and fails on any string literal that multiplies `unit_cost` without casting it; it found a twelfth site in `SecondHandController` that I had missed while writing it. **This is the second fault of this exact shape** — `as lines` was reserved in MariaDB and ordinary in SQLite — and both times the suite was green while the shop was down. The standing lesson is now explicit in Section 1: **a test suite on SQLite cannot see a MySQL fault, so anything touching raw SQL gets run against MariaDB before it ships.** Suite: 770 tests, 769 passing, 1 skipped. MariaDB removed from the container afterwards; it puts `mysqldump` on PATH, which two BackupTest cases exist to test the absence of. | Panel: schema and migrations |
| 2026-09-10 | **The trend chart Soran picked, on four screens.** He asked for several measures on one chart, and sent a reference that carries **two y-axes, one down each side**. That is the one thing this does not do: two scales on one drawing let whoever made it slide the lines until they cross wherever looks good, and the crossing means nothing. So four layouts were built against his own thirty days and put to him as a page he could hover — three flows on one scale; all four indexed to their own average; four small panels; and flows with the shelf as a band beneath. He chose the fourth. **The distinction the whole thing rests on is flow against level.** Sales, purchases and profit are money that moved that day and start at zero every morning, so they share one scale. Stock value is what the shelf was worth at closing, carries in from yesterday, and sits *thirty times* higher — 92M against a 3M day. On one axis the three that matter flatten into the baseline. It gets a band with its own window and its own label, because a reader told the axis starts at 86M is informed and one who is not told is misled. `App\Services\DailyTotals` answers all of it once for the four screens that ask — **the reports page** (flows plus the shelf, and the cash card is now the till day by day rather than three numbers, because a sale on credit is revenue today and cash next month), **the dashboard** (the last four weeks, every line behind the permission of the screen it summarises, and the card gone entirely for a reader who may see none of them), and **a product's own page** (ninety days of units, with takings as the band — six units and 180,000 dinars never share an axis). **Cost decides who sees what**: `flows()` hands back the cost rather than the profit, deliberately, because profit is a subtraction away from cost and a screen showing the true profit beside a marked-up cost gives the real figure back by arithmetic. **Six faults found by looking rather than reading.** The tooltip's three parts stood on top of one another because I named a class `.row` and Bootstrap's `.row > *` sets every child to full width. Three lines that all finish near zero were nudged apart downwards and then clamped back on top of each other, so the whole set lifts instead. A count axis of ten units across four gridlines labelled the line at 2.5 as "3", so a count now takes a band count that divides it. The band's label printed the data's range while the axis beside it printed the window — both true, and read as a contradiction. Legend chips printed as dark pills because the print block set `--bs-tertiary-bg-rgb` and not its named twin. And `money_short()` hid `:amount M` behind a variable, where `translations:check` cannot see it — the exact blind spot this doc already warns about, caught by the check reporting 2 missing instead of 4. The chart is **complete before any script runs** and was verified that way with JavaScript switched off: six lines drawn, no chip upgraded to a button, because a button that does nothing is a promise the printed page cannot keep. Verified in a real browser in English and Sorani, light and dark, at 400px, and as an actual print. 14 new English strings, 42 translations. Suite: 767 tests, 766 passing, 1 skipped. **A pull is the whole deploy** — no `npm run build` on the server, no migration. | Panel: schema and migrations |
| 2026-09-10 | **Charts on the reports page**, at Soran's request. Three of them, one series each, all drawn by the server as inline SVG and HTML: **sales day by day**, **best sellers** by what each brought in, and **where the money went**. No charting library — these installs sit on shared hosting behind a slow connection, the app self-hosts every font and icon rather than reaching for a CDN, and, the one that settles it, **this page gets printed**: a canvas chart prints as an empty box on half the browsers that will ever open it. The arithmetic is pure and lives in `App\Support\Chart`, away from the drawing, so it can be tested — a gridline landing on 47,300 instead of 50,000 looks like a rendering quirk and is really a sum. **Every day of the period gets a point, including the ones with nothing on them**, because skipping the quiet days draws a line straight from Thursday to Sunday and makes a closed weekend look like ordinary trade. Straight segments, never curves: a curve through daily takings bulges above the best day and dips below the worst, and a shopkeeper reading Tuesday off this should get Tuesday's number. The bars are laid out in HTML rather than SVG because their labels are real product names in four alphabets, and the browser wraps, truncates and mirrors text far better than a hand-placed `<text>`; the line stays left-to-right in every language, because a time axis is a number line and mirroring it puts last week to the right of this week. **Four faults found by looking at it rather than by reading it.** The dates under the line were spaced evenly while the readings above them were not, so on a ten-day chart every label sat a little to the left of its own day — each is now placed at the fraction of the plot it belongs above. At phone width the last two ran into each other and read as one wrong date, so the crowded neighbour steps aside for the final one. A Latin product name inside a Kurdish page was being cut at its *beginning* (`…g A55 charger cable`), which `dir="auto"` fixes. And four gridlines that stood for nothing are now anchored by the top one, labelled. **The fifth was not the charts at all: printing from dark mode gave a black page.** `body` was already forced white, but `.bg-body-tertiary` is one of Bootstrap's `!important` utilities and won, every card carries its own background besides, and `.text-body` is built from an rgb triple that was still the dark theme's near-white — so the figures were white on white. That had been true of every printed report since dark mode existed; the charts only made it obvious, by adding large filled areas that would have printed as ink. Fixed at the tokens rather than the elements, so pages written later inherit it. Verified in a real browser: English light, Sorani dark, 400px wide, and as an actual print. 8 new English strings, 24 translations. Suite: 746 tests, 745 passing, 1 skipped. **A pull is the whole deploy** — the compiled assets are committed, so no `npm run build` on the server; no migration needed. | Panel: schema and migrations |
| 2026-09-10 | **The 500 Soran chased for a week: `DecryptException: The MAC is invalid`.** His shop's `APP_KEY` changed at some point, so the authenticator secret in `users` could no longer be decrypted — and **Eloquent decrypts every cast attribute while working out what is dirty**, so saving a user for *any* reason threw. Changing the language. Changing the theme. Saving a preference. Logging out, because Laravel cycles the remember token on the way. Four unrelated screens, one cause, everything else in the shop perfectly healthy — which is exactly why he reported four separate faults and why every diagnosis of mine came back green. **A secret encrypted with a key nobody has is not a secret, it is bytes**: `App\Casts\Unreadable` reads it as absent rather than throwing, `hasAuthenticator()` now requires it to be *readable* (otherwise the sign-in screen demands a code that can never be right and locks the owner out of his own shop over it), and the recovery path asks before handing a null to `Totp::check`, which takes a string. Reproduced first against a real key rotation, then proved the tests fail against the old `encrypted` cast and pass with the new one. **The road there is the lesson.** Six rounds of remote diagnosis and three wrong answers of mine — the assets were untracked when they were deleted, the shared build was missing when it was present, the database was behind when it was not — because I inferred from fragments instead of building a way to see. `shop:doctor` came out of that and is the durable half of this entry: folders and where the public path came from, schema and any column the code writes that the database has not got, drivers and their tables, both manifest hashes and whether the stylesheet is really there, dependencies (`vendor/` is gitignored, so a pull never brings them), the licence, whether the command line and the browser even agree which shop they are talking about, and the errors — from all three places one can land, because Laravel's log is under the shop's own storage folder and nobody ever found it. What finally cracked it was none of that: `APP_DEBUG=true` for two minutes. **Ask the thing to tell you before deducing what it would have said.** Suite: 730 tests, 729 passing, 1 skipped. | Charts |
| 2026-09-08 | **Five RTL and localisation faults Soran found on his own till**, all invisible to a suite that reads the source in English. **The back arrow pointed the wrong way because it was fixed twice** — the stylesheet mirrors every directional icon under `[dir='rtl']` and the back link also chose its own with a `$isRtl ?`; each half correct alone, cancelling together. The stylesheet is the only mechanism now, and its mirror list gained the icons it missed. Rotation stays out of it, or undo comes out looking like redo. **The topbar's whole control group sat on the wrong side**: this app imports Bootstrap's LTR build, so `.ms-auto` is a physical `margin-left` — measured 254px from the left edge, 16px now. Only the auto margins are corrected; flipping the numbered ones would move something on every screen with nothing asking for it. **`@json()` printed its own quotes into the cart**, `5 "لە کۆگا"` on every line in all four languages, six of them. **The row itself**: the stock note under the quantity box pushed it ten pixels above the price box (390 against 400, now 397 against 397), so SKU and stock share a line under the name. **And the ×/+ pair read inside-out** — Bootstrap rounds a group's outer corners physically, so in RTL the DOM-first button sits right wearing left corners. Then two things asked for rather than broken: **the clock in the reader's own language** (چوارشەممە ٩ی ئەیلول, سەرلەبەیانی) with the names from `__()` rather than Intl — no browser has the Kurdish month names — and the whole date pattern translated, since Kurdish puts an izafe on the day and English wants a comma; plus two preferences, because dates-in-English and a 12-hour clock are separate questions from the interface language. **And the total written out in words** under the figure and on the invoice: the oldest anti-fraud device there is, and a check on the till besides — a cashier who typed 60,000 for 6,000 will read "شەست هەزار". Written twice on purpose (PHP prints, the browser keeps up with the keystrokes) but the vocabulary is shared, and the two were compared across 22 numbers with no mismatch. Three things only a language knows are translated rather than assembled: whether the leading one is spoken, Arabic's dual (ألفان, not اثنان ألف), and how two parts join — Arabic attaches its و, English hyphenates sixty-five. 69 new English strings, 207 translations. Suite: 704 tests, 703 passing, 1 skipped. Needs `php artisan migrate` on each shop — **not** `npm run build`: the compiled assets are committed now, so a pull carries them. That instruction was left over from before they were, and Soran hit it. | Panel: schema and migrations |
| 2026-09-08 | **`shop:update`, and the compiled assets committed** — the two halves of actually pushing an update to a customer, at Soran's request. `public/build` is no longer gitignored: these installs land on shared cPanel hosting with no terminal and no Node, so `npm run build` cannot run at the far end and the assets have to travel with the code. `git pull` is now a whole deploy rather than a pull plus an upload that is easy to forget. That adds one way to fail, so `AssetBuildTest` reads the **built output** rather than the source — a stale committed build serves last week's stylesheet against this week's markup while every other test passes, because every other test reads the source. Its icon check is the exact bug: the subset is regenerated from the templates, and if that ran and the build did not, the glyph has a rule in the source and none in the file the browser downloads. Proved by adding an icon without rebuilding. **And `shop:update`**, run through a shop's own artisan, which is the only thing that knows which shop it is: back up, migrate, clear that shop's compiled config/routes/views, copy the assets — files first and the manifest last, so no shop ever serves a manifest naming files that have not arrived. Idempotent, `--pretend` rehearses, JSON for the panel. This is what closes the hole PANEL_DOC Section 3 named and did not actually close: the shared folder does not prevent "a shop running old code against a migrated database", it **guarantees** it for the window between `git pull` and somebody remembering the customers. **Two real bugs found by the tests rather than by reading:** counting pending migrations by matching `migrate:status --pending` output reported a brand-new shop as *up to date*, because a database that has never been migrated prints "Migration table not found" — the exact inverse of the truth; it asks the migrator now. And the test itself was proving nothing: `phpunit.xml` exports `DB_DATABASE=:memory:`, Dotenv never overrides an existing environment variable, so the spawned shop ignored its own .env and ran against a throwaway database that died with the process. Verified by hand afterwards against a real shop folder: 35 tables created in its own SQLite file, 35 asset files copied, every file the manifest names present. Suite: 683 tests, 682 passing, 1 skipped. | Panel: schema and migrations |
| 2026-09-08 | **The Guide page**, the last of the three help features. Arranged **by task, not by menu** — a shopkeeper does not think "I need the sale-returns screen", they think "a customer brought something back", so the seventeen titles are the sentences people actually say: *The shelf does not match the screen*, *Who owes the shop money?*, *Why the same product has two costs*, *Nobody can sign in*. Five headings, a reading time on each, and **What's new** beside them written in the shop's words rather than ours — a release note saying "added SetupProgress" tells a shopkeeper nothing. **No permission on either route, deliberately**: the reader most likely to open a manual is the newest assistant holding the fewest permissions in the shop, and a test opens all seventeen topics as a user with none. That made the one link out of a topic the single place the question still has to be asked per reader — Section 9b's rule about never showing a link to "access denied" — so a cashier reading *Putting your shop on the invoice* is not offered the Settings button. `Navigation::allows()` gained a null permission for it, written as null rather than an invented `guide.view` that nothing would ever check, because a permission nobody can be refused is a lie in the permissions editor. **A real bug the tests caught rather than the browser:** two topics linked at `sale-returns.create`, which is `/sales/{sale}/return` — `route()` throws on a page with no sale in front of it, so the whole topic answered 500. Both now point at the index, and a test asserts every linked route takes no parameters. Searched in the browser over the whole of each topic rather than only the titles, so "barcode" finds the sale topic three screens in. Verified in a browser in English and Sorani, light and dark, and at 420px: the whole page mirrors, and the `?` panel now carries **Open the full guide** pinned to its bottom. 199 new English strings, 597 translations. Suite: 672 tests, 671 passing, 1 skipped. Needs `npm run build` on deploy — three new icons went into the subset. | Panel: schema and migrations |
| 2026-08-29 | **Delete permanently**, at Soran's request, on the deleted-products list and admin only — because a soft-deleted product goes on holding its SKU and its barcode, and a row typed in by mistake blocks those codes for good. Everything else this system calls delete can be undone from the screen it was done on; this one cannot, so it is hedged three ways: the seven `restrict` keys are asked *before* the button and the answer is shown on it (disabled, with the reason in a tooltip), a backup is taken first outside the transaction, and the press is held for two seconds and confirmed. The counts come from the query builder rather than from relations, because `stock_adjustments` is soft-deleted *and* carries the archived-period scope — counting it through Eloquent would report nothing while MySQL still refused, which is the exact gap between a sentence and a 500. The product's own log rows go with it and one `purge` entry replaces them. Needs `php artisan migrate`: `activity_logs.action` is an enum and gained a value. Suite: 464 tests, 463 passing, 1 skipped. | — |
| 2026-08-29 | **Data check** (Settings), at Soran's request after phpMyAdmin showed 169 adjustments where the screen showed 159 — which was ten soft-deleted rows, exactly as designed. Seventeen checks asking Section 10b's global assertions of the real shop instead of a test, split into what can be recalculated and what needs a person. The two that earn the page: each batch against its own movements one by one, because two batches wrong in opposite directions cancel in a total; and the ledger as a running chain, because a balance cache written from a broken chain matches its own final row perfectly — a test in `DataCheckTest` deletes an entry from the middle and asserts the simple check passes while the chain check fails. Every check is proved twice: silent on a shop that really traded, and naming the row when one is broken on purpose. Two false alarms found that way and fixed: a deleted sale keeps its total but loses its lines (`reverseStock()` deletes them, and nothing restores a sale), and a soft-deleted parent is not an orphan. Also: `translations:check` tokenises the source, so every status word and table name is written as a literal inside `__()` rather than as `__($variable)` — the same blind spot as the RecordHistory labels. Read-only by design. Suite: 491 tests, 490 passing, 1 skipped. | — |
| 2026-08-29 | **`as lines` broke the data check on the live shop.** LINES is reserved in MariaDB and ordinary in SQLite, so 494 tests passed and the page answered with a syntax error on data that was fine. Fixed twice over. Every alias the service invents now starts with `chk_`, which cannot collide with a reserved word in any engine present or future, and a test enforces that by tokenising the source — reading only the SQL strings, since `__('costed as if it were…')` is not an alias called `if`. And each check now runs inside `attempt()`: a check that throws costs that one check, not the page. It is shown as **Did not run** with the reason, never as "agrees", because a question that went unasked reported as a pass is worse than the crash it replaced. Verified the honest way this time — MariaDB 10.11 installed in the container, migrated, seeded and traded against: all 17 checks green on sound data and all 17 red on data broken on purpose, so every failure branch's SQL ran too (the window function in `ledger_chain` included). MariaDB removed afterwards; it puts `mysqldump` on PATH, which two BackupTest cases exist to test the absence of. Suite: 494 tests, 493 passing, 1 skipped. | — |
| 2026-08-29 | **Sold on a plan: storage and connection** (Section 8d). `STORAGE_LIMIT_MB` in .env and nowhere else — the buyer reads the meter, only the seller sets it. Counts the database, the backups and the uploads, since that is what the shop's use actually costs the seller. Amber at 80%, red at 95%, admin-only banner; at 100% nothing new can be saved, which Soran asked for explicitly. Everything about it is the blast radius rather than the block: reading, deleting, Settings and signing in all keep working, so a full shop can still trade on what it has, free space, and get back in. That last one was nearly a disaster — Breeze's login route has no name, my allowlist read names, and a full shop could not log in *at all*; `actingAs()` hid it from all 519 tests and a browser found it in one click. And a connection indicator, because `navigator.onLine` cannot tell a cut fibre from a working shop: a quiet dot that turns red and puts a bar across the page saying nothing typed now will be saved. Suite: 519 tests, 518 passing, 1 skipped. | — |
| 2026-08-29 | **The authenticator** (Section 8e), at Soran's request while preparing to sell: users forget passwords from a PC or an iPad, and this system sends no email — `MAIL_MAILER=log`, so the reset link has never left the building. An owner who forgot theirs had nobody to ask and their whole shop behind it. TOTP written out rather than pulled in, since these installs sit on shared hosting where every dependency can be missing; checked against all six of RFC 6238's published SHA-1 vectors rather than against itself. Enrolment writes nothing until a code comes back correct, the secret is encrypted at rest, and eight single-use recovery codes are shown once. Recovery is one screen with one refusal message for every way of being wrong, rate limited five tries per account *and* per machine. Three ways back, in order: the phone, an admin, then `php artisan user:password` for the morning nobody can sign in at all. Not required at sign-in — a till that asks for a phone every shift is a till the staff route around. Verified end to end in a browser: enrolled with a real code, forgot the password, recovered, signed in with the new one. Suite: 555 tests, 554 passing, 1 skipped. Needs `composer install` and `php artisan migrate`. | — |
| 2026-08-29 | **The licence** (Section 8f), the last thing needed to sell this monthly. RSA-signed, checked offline, pasted into .env: the shop can read it and cannot change a word, and it will not run on another domain. OpenSSL rather than sodium because Laravel already requires `ext-openssl`, so it is guaranteed wherever this app runs. Empty public key means no licensing at all, so nothing changes for installs that were never sold. Fourteen days of warning, then grace days, then read-only — and read-only keeps reading, printing, deleting, Settings, the authenticator and signing in, because a shop locked out of its own records never pays another invoice. Two real bugs found by driving it rather than testing it: a Carbon object in the cache came back from the file driver as an incomplete class and 500'd the settings page, invisible to a suite that runs on the array driver (there is now a test that uses a serialising one); and off the web Laravel invents a request saying `localhost`, so `licence:show` called every valid licence wrong-domain. Also a flaky test of my own: changing the last base64 character can decode to identical bytes, so the tamper test now flips a byte in the middle. Suite: 584 tests, 583 passing, 1 skipped. | — |
| 2026-08-29 | **`licence:keys` failed on Soran's own machine** with `OpenSSL would not make a key. error:80000003:system library::No such process` — OpenSSL's way of saying it cannot find openssl.cnf, which PHP for Windows ships without a path to and XAMPP ships twice without mentioning. The bug was really the message: nothing in it said what was missing or what to do. It now searches the usual places, honours `OPENSSL_CONF` when it points at a real file, takes `--config`, prints the whole error queue rather than its last line, names both XAMPP paths, and says that only making the pair needs the file — signing and checking do not, so no shop's server ever does. Suite: 595 tests, 594 passing, 1 skipped. | — |
| 2026-08-30 | **Setting the licence up locked the live shop out**, exactly as designed and not at all as wanted: putting `LICENCE_PUBLIC_KEY` in .env switches licensing on, and until a `LICENCE_KEY` follows it the state is `missing` and the shop is read-only. The order matters and nothing said so loudly enough. `licence:keys` now takes `--write=FOLDER`, saving both PEMs and printing the public one as a single .env-ready line with its newlines escaped — a nine-line PEM copied out of a Windows console into a one-line .env fails silently, and every licence then looks forged. Its closing advice now leads with "issue yourself a `--forever` licence BEFORE you do anything else". Verified the whole chain end to end against a real .env: own licence valid, customer's valid, customer's refused on another domain. Suite: 598 tests, 597 passing, 1 skipped. | — |
| 2026-09-08 | **Help for the screen you are on**, the second of the three. A guide page is the thing everybody builds and nobody opens — an assistant halfway through a sale does not leave the till to read a manual — so this is the part that reaches somebody while they are stuck: one `?` in the topbar opening the help for this route and no other. Keyed by route name, which is the only honest key, and a test asserts every key is a real route so help cannot end up attached to nothing. Six screens: new sale, new purchase, both returns, stock adjustments, reports. Each gets what it is for, the ordered steps, **the mistake people actually make there**, and what a reader would not discover alone. No permission of its own, deliberately: the reader most likely to need help is the new user holding the fewest permissions. No button where there is nothing to say, because one that opens an empty drawer teaches people to stop pressing it. **A real RTL bug found by opening it in Sorani rather than by reading the stylesheet:** this app imports Bootstrap's LTR build and flips it with `dir="rtl"`, which works for everything laid out logically — but `.offcanvas-end` is pinned with a physical `right: 0`, so the help slid in over the sidebar while the screen it was explaining stayed uncovered. Written out for that one component, and asserted against the stylesheet because a lost rule there is invisible: every test still passes and the panel is simply on the wrong side for three of the four languages. 77 new English strings, 231 translations. Suite: 637 tests, 636 passing, 1 skipped. | The Guide page |
| 2026-09-08 | **The first-week checklist** (dashboard), the first of three help features Soran asked for. Every shop this is sold to opens on a dashboard of zeros, and zeros tell a shopkeeper nothing about what to do next. Five steps in the order Soran specified, and the order IS the teaching: shop details, then a category *and* a product, then a supplier *and* a purchase, then a sale, then the printed invoice. The two pairs are pairs because the second form cannot be filled in without the first record — and the middle one is the thing this exists for: **stock exists only after a purchase**, so a shop that adds a product and goes straight to selling is told there is none and concludes the system is broken. Read from the shop's own data rather than remembered, because a checklist keeping its own record eventually disagrees with the shop and the shop is right. The one exception is printing, which leaves no trace of its own — the printable view records it, at most once ever. Admin only: three of the five need permissions an ordinary user does not have, and instructions somebody cannot follow are worse than none. Verified in a browser through the real hold-to-save on Settings, and in Sorani, where the whole card mirrors correctly. Needs `npm run build` on deploy — four new icons went into the subset. Suite: 629 tests, 628 passing, 1 skipped. | The ? screen-help panel, then the Guide page |
| 2026-09-05 | **Every shop opened under Soran's name**, found by him on the first customer the panel created. `SettingSeeder` hard-coded `shop_name` as 'Soran Store' — his own shop — so every install printed somebody else's name above its sales and on every invoice. It now reads `SHOP_NAME`, the same shape `ADMIN_PASSWORD` already used and for the same reason: the two things that must be this customer's rather than the default are their name and their password, and both are known when the install is made. `install:sql` uses the same lever instead of correcting the row afterwards, and the fallback is 'My Shop' — nobody's real shop. Deliberately not `APP_NAME`: that is Laravel's name for the application, while the shop's name is a setting the owner changes from Settings, and the two part company the first time they do. Three tests were pinning the old default; they now reference `SettingSeeder::DEFAULTS` so they test the behaviour rather than the name. **And a second bug found while reproducing the first, which is the worse of the two:** Laravel's default cache store is the database, so an install whose .env does not name one asked a `cache` table that does not exist until migrations create it — and `Setting::cached()` is reached from middleware on every page and from the seeders themselves, so the whole of `migrate --seed` died on it and left a shop with a half-built database and nothing on screen to say why. Reading a setting now survives every cache store being unreachable, exactly as it already survived the settings table being absent. Both reproduced against real MariaDB with a partial .env before either was fixed, then driven in a browser. Suite: 619 tests, 618 passing, 1 skipped. | — |
| 2026-08-30 | **A clean .sql template for a new customer** (Section 8g), at Soran's request: shared hosting has no terminal, so `migrate --seed` is not available where these installs land — phpMyAdmin and an Import button are. `install:sql` builds a fresh database in a scratch schema, dumps it and drops the scratch in a `finally`, so the shop's own data is never touched and nothing is left behind after a failure. Generated rather than committed, because a template kept in the repository quietly stops matching the migrations and the day that is noticed is the day a customer is missing a column. Two things of the seller's had to be taken out by hand, both found by importing the file and reading it rather than by trusting it: `SettingSeeder`'s default shop name is *his* shop, so an unnamed template says "My Shop"; and mysqldump's header names the schema it read, which is the random scratch name — its comments are off now and the command writes its own, saying what the file is and how to import it. `--no-create-db` means it names no database at all and goes wherever it is imported. Verified by importing into an empty database and driving it in a browser: signed in as the generated administrator, eleven screens, no errors, nothing of any other shop in it. The suite runs on SQLite and cannot make the file, so what it holds is that the command refuses cleanly and that the options the notes tell people to type all exist. Suite: 604 tests, 603 passing, 1 skipped. | — |
| 2026-08-19 | Design finalised — FIFO, pricing, returns, locking settled. Doc rewritten clean. | Scaffold Laravel, install Breeze, write migrations |
| 2026-08-19 | Added: per-user permissions, SKU/barcode rules, cash refunds, document numbering, USD entry helper | Same |
| 2026-08-19 | Review pass: batch locking (concurrency), `stock_adjustments` table, `document_no` everywhere, Cash Customer, timezone, soft deletes + bulk delete, indexes, backups, below-cost warning, stock-cache rule | — |
| 2026-08-19 | Expense categories table; sale/purchase `status`. **Design complete, no open questions.** | — |
| 2026-08-19 | Relationship audit: `reference_item_id`, `reverses_movement_id`, batch `source_type`, purchase movements, full FK reference. Added Section 10b acceptance test. | Scaffold Laravel and write migrations |
| 2026-08-20 | **Build steps 1–5 done.** Laravel 13 + Breeze scaffolded; all 25 migrations with indexes and soft deletes; all models; FIFO engine; purchase, sale, both returns, adjustments, payments and ledger services; permissions, settings, document numbering, SKU/barcode. **Section 10b acceptance test passes — 313 assertions.** Suite: 45 passing, 524 assertions. | Master data CRUD, Bootstrap 5 RTL shell, purchase/sale cart screens |
| 2026-08-20 | UI: Bootstrap 5 shell (sidebar, topbar, RTL, dark mode), master-data CRUD, dashboard, sale and purchase cart screens with barcode-first keyboard flow and the USD helper. Verified in a real browser. Suite: 50 passing, 562 assertions, 1 skipped. | Returns screens · payments · expenses · adjustments UI · reports · activity log · settings page · `lang/` files · print views |
| 2026-08-20 | **Section 9 page list complete.** Return screens (both kinds), payments, expenses and expense categories, stock adjustments, recheck stock, reports, activity logging, settings page, printable documents, and the interface translated into Sorani, Arabic and Persian at 100% coverage. Public registration removed. Suite: 73 passing, 751 assertions, 1 skipped. | Edit/delete flows (build step 8) · bulk delete · backups (step 11) · the concurrency test against real MySQL |
| 2026-08-22 | **Barcode labels.** Section 4 generates an internal EAN-13, so nothing is printed on the goods; "Print barcode" on a product page now opens a modal for the count, the label size and which fields appear, defaulting from Settings. The constraint that shaped it: a web page cannot choose a printer — `window.print()` hands the job to the OS. So the browser route (a page sized exactly to the stock, one page per copy) always works, and direct TSPL to a shared printer is the shortcut, possible only because the server runs on the same machine. Bars get 95/113 of the usable width so they keep the quiet zone EAN-13 needs; a label too narrow warns rather than refusing. The TSPL path itself is unverified here — this container has no printer. Suite: 233 passing, 2295 assertions, 1 skipped. | As below |
| 2026-08-22 | **A purchase return can be undone now**, which closes the last asymmetry in the build: a sale return could be deleted and its mirror image could not. It is the easier of the two, and the reason is worth keeping — a sale return puts units back on the shelf, so undoing it has to take them away again and somebody may already have bought them; a purchase return sends units away, so undoing it puts them back into the batch they left, which nobody else can have touched. What is left to guard is the closed period, the `purchase_returns.delete` permission, and the arithmetic: a batch may never end up holding more than it was bought with. Suite: 213 passing, 2132 assertions, 1 skipped. | As below |
| 2026-08-22 | The keypad became a **calculator**: `+ − × ÷ =` alongside the digits, because the sums done at a price field are real ones — taking a discount off (15000 − 500) or working back from a total a customer quotes (36000 ÷ 3). OK finishes a pending sum, so 20000 − 1500 then OK applies 18500 rather than 1500. A division that does not land whole shows its remainder and is rounded to whole dinars on apply. The grid is forced left-to-right: a keypad is not text, and without that it mirrored in Sorani to 9 8 7 with C on the wrong side — which the automated RTL check missed, because it was reading DOM order rather than where the keys actually sit. | As below |
| 2026-08-22 | **A price could never be more than one digit long.** Both carts called `render()` from their `input` handler, and `render()` replaces `cartBody.innerHTML` — so the focused field was destroyed after the first keystroke. Rows now update their derived figures in place. Added the keypad Soran asked for while reporting it: tapping a price or a quantity opens a modal with big buttons, and it takes the physical keyboard too — Enter applies, Escape cancels. F2 is ignored while it is open, or it would save the document from under a half-typed price. Suite: 199 passing, 2017 assertions, 1 skipped. | As below |
| 2026-08-22 | Two more at Soran's request. **Start fresh** (Settings → Danger zone) clears the testing period and keeps the catalogue: backup taken first, shop name typed to confirm, refused once `books_closed_before` is set. **Archive a period** exports it to a ZIP of spreadsheets and hides it from the lists — deleting nothing, because a months-old purchase can still own stock on the shelf, a sale's movements are the only record of its cost, and a balance is a running total of the ledger. Hiding is a local scope used only by the index screens, so reports and FIFO still see the whole history. Found and fixed a latent restore bug on the way: the SQLite dump wrote one table at a time, so `activity_logs` rows were inserted before the `users` table existed — every real restore would have failed. Suite: 194 passing, 1977 assertions, 1 skipped. | As below |
| 2026-08-21 | **Section 8c Layer 2 was saving but not applying** — three separate causes. The brand `<style>` block was emitted *before* the compiled stylesheet, so Bootstrap's own `:root` won on source order and neither the colour nor the font ever took effect. Bootstrap 5.3 compiles component colours from SCSS, so `.btn-primary` ignores `--bs-primary` regardless — the component variables are now set individually, with shades and a readable foreground derived from the chosen hex. The font stack was HTML-escaped by `{{ }}`, and a `<style>` block does not decode entities, so `&#039;Cairo&#039;` was invalid CSS; it is matched against the vetted list and printed raw. The four fonts were never bundled at all, so choosing one changed nothing even in principle — they are self-hosted now. And the logo was stored as a `/storage/…` URL that needs `storage:link`, which needs administrator rights on Windows; it is served from a route instead. Suite: 165 passing, 1744 assertions, 1 skipped. | As below |
| 2026-08-21 | Two additions beyond the doc, at Soran's request. **Backup configuration on the Settings page**: daily or weekly, at what time and on which day, both folders and both retention counts, with a folder checked for writability when it is saved rather than at 02:15 by a cron job nobody is watching. Settings beat `.env`, which stays the fallback. **Import & export** of master data — products, categories, suppliers, customers — as CSV with a UTF-8 BOM so Excel reads Kurdish names, with a preview before anything is written. It cannot write `quantity` or a balance: both are caches (Section 4), and a file that tries is reported rather than obeyed. Suite: 144 passing, 1598 assertions, 1 skipped. | As below |
| 2026-08-21 | **Build order complete.** Step 8: reverse-and-re-apply edit and delete for purchases and sales, with the cart screens reused as edit screens. Step 8b: bulk delete as a loop of the single-delete logic, skipping and reporting locked rows. Step 11: nightly backup, 30 daily / 12 monthly retention, an off-machine copy, a `backup:restore` command and `docs/BACKUP.md`. Three bugs found on the way: lock rule 3 compared microsecond `occurred_at` against second-precision `created_at` and locked untouched sales; the purchase lock reason said "1 units"; and the translation extractor read only the first literal of a concatenated message, so two plural branches had never been translated. Suite: 116 passing, 1394 assertions, 1 skipped. | The concurrency test and the `mysqldump` path, both against real MySQL · a restore drill on real data |

---

## 13. Open Questions

**Three small gaps found during the build.** None blocks progress; each was resolved the conservative way, and each is worth a decision when convenient.

**1. Opening stock has no `source_type` of its own.**
Section 5 requires a starting batch for products already in the shop, but Section 4 allows a batch to come only from a `purchase` or an `adjustment` — "never both, never neither." Opening stock is neither.
*Resolved as:* an `in` stock adjustment, which needs no schema change. Section 4's `reason` list has no `opening` value either, so it is recorded as `other` with the note "Opening stock".
*Worth deciding:* whether to add an `opening` reason so the adjustment report separates real corrections from initial setup. Adding one is a one-line enum change.

**2. `products` has no image column, but Section 9b implies one.**
Section 9b lists "Product create/edit (has image, opening stock)" as a full-page form, while the Section 4 schema has no image field.
*Resolved as:* no image. Section 4 wins; Section 9b's parenthesis should be corrected to say "opening stock" only.

**3. Deleting a return: how the refunded cash comes back.**
Section 10b T5 asserts "30,000 cash back in" when return #3 is deleted, without saying whether that is a new `direction = in` payment or the removal of the original `direction = out` one.
*Resolved as:* the original outbound payment is soft-deleted, per Section 8b's rule that a soft delete reverses the document's effects. The net till movement is identical, and no phantom inbound payment appears in the cash-in report. The acceptance test asserts the net change rather than a literal `in` row.

### Notes from the build — no decision needed

- **FIFO ordering needs sub-second timestamps.** `received_at` and `occurred_at` are `timestamp(6)`. Laravel formats a date binding as `Y-m-d H:i:s` at the connection, so two purchases entered in the same second tied on `received_at` and fell through to `sequence` — which is only meaningful *within* one purchase. With microseconds, Section 4's "order by `received_at`, `sequence`" rule holds exactly as written.
- **The permission catalogue was derived, not given.** Section 4 lists the default set and a few example keys but never the full list, so it is generated from the Section 9 page list: view/create/edit/delete per module, plus `settings.manage`, `stock.recheck`, `reports.view` and `activity_logs.view`. Reviewing it is worthwhile.
- **Concurrency is proven, on real MariaDB 10.11, 2026-09-11.** The suite runs
  on SQLite, where `lockForUpdate()` is a silent no-op, so `ConcurrencyTest`
  skips itself rather than report a meaningless pass. `stock:prove-locking`
  is the real proof: it starts separate PHP processes, hands them one instant
  to strike at, and rebuilds a scratch database of its own. Five runs, all
  green — 2 tills for 5 units, 6 for 10, 8 for 20, **10 fighting over a single
  unit**, and 12 taking 1 each. No overselling, every invoice number distinct,
  the customer balance exact to the dinar every time.
  ```
  php artisan stock:prove-locking --database=store_locktest
  ```
- **⚠️ A sale and a RETURN could deadlock, and did — fixed 2026-09-11.** The
  line below is true and was read too broadly. Two *sales* cannot deadlock; a
  sale and a return take different document counters, so nothing serialises
  them, and they locked the same product's rows in opposite directions. Seven
  of twelve transactions were killed in a measured run. Every path now calls
  `FifoService::claim()` at the top of its transaction — products then batches,
  both ascending by id — and the same run kills none.
  ```
  php artisan stock:prove-locking --database=store_locktest --mixed
  ```
- **Two tills cannot deadlock against each other, and the reason is worth
  knowing.** `document_no` is taken *inside* the sale's transaction with
  `lockForUpdate()` on the counter row, so that row is held until the sale
  commits — every sale in the shop serialises from its first statement. The
  product-order sort in `SaleService` is therefore defence in depth, not the
  thing holding the line: the multi-item race was re-run with that sort
  commented out and passed identically. **A green run is evidence about
  overselling, numbering and balances; it is not evidence that the sort works**,
  because nothing reachable through a sale can test it. The consequence is
  throughput rather than correctness — one sale at a time, shop-wide, at a few
  tens of milliseconds each.
- **The interface is translated, but a native speaker should review it.** All 542 strings are at 100% coverage in Sorani, Arabic and Persian, and `php artisan translations:check` keeps it that way — it fails when a new page adds an untranslated string, and `TranslationTest` runs it as an assertion. The accounting vocabulary is where a review matters most: *batch*, *FIFO cost*, *discount share*, *ledger* and *write-off* were each translated to be unambiguous rather than literal, and a shopkeeper's ear will judge them better than a dictionary.
- **Never pass a machine value to `__()`.** A bare key resolves to a translation *file*, so `__('auth')` returns Laravel's whole auth array rather than the word. Enum values and permission group names render through `Str::headline()` instead. This cost a broken page during the build.

### What Section 9 still needs

**Every page in the Section 9 list is built, and every step of the Section 11 build order is done.**

What remains needs a real server rather than more code:

- **The TSPL path of label printing**, for the same reason: this container has no printer. The browser route is fully verified — the sheet, the sizes, the quiet zone and the field toggles all checked in a real browser — but the bytes sent to a shared XPrinter have never left a machine. Print one label through the browser first, then try the direct route with a single copy before trusting it with a roll.
- **The `mysqldump` path of the backup**, for the same reason. The service, the schedule, the retention, the off-machine copy and the restore all run end to end and are covered by tests, but on the test database's driver — the `mysqldump`/`mysql` branch has never been executed here, because this container has no MySQL. Run `php artisan backup:run` once on the shop's server and read `docs/BACKUP.md` before go-live.
- **A restore drill on real data.** `docs/BACKUP.md` has the five-step procedure. Section 8b is right that an untested backup is not a backup, and a restore tested against a seeded test database is not the same as one tested against the shop's.

### Asked for during the build, decided against

- **Deleting old transactions when archiving** was proposed and not built. A purchase from eight months ago can still own a batch with stock on the shelf, so deleting it makes real units vanish from the system; every sale's movements name the batch they came from, which is the only record of what those units cost, so deleting them makes every profit figure before the cut-off unknowable; and a balance is a running total of `account_transactions`, so deleting old entries leaves a debt nobody can explain. Archiving therefore exports and hides, and `books_closed_before` freezes. If volume ever genuinely becomes a problem — five years of a busy shop is roughly 200,000 stock movements, which the existing indexes answer instantly — the only safe deletion would be documents that are before the closed-books date AND whose batches are fully consumed AND whose balances are settled.


- **Partial restore** (restoring only `products` and `suppliers` from a backup) was proposed and not built. It cannot be made safe: those tables are one interlocking ledger with `stock_batches`, `stock_movements` and `account_transactions`, so restoring a subset leaves `products.quantity` disagreeing with the batch sums and a balance disagreeing with the ledger — silently, with nothing in the system to notice. Master-data import/export covers what the request was actually for (price updates, stocktake lists, sharing a list with an accountant) and cannot corrupt anything, because it never writes a cached column.

### Two things worth deciding

- **The permission catalogue is derived, not specified.** Section 4 gives the default set and a few examples; the ~55 keys now in `PermissionSeeder::CATALOGUE` were generated from the Section 9 page list. Since it governs who can do what, it is worth reading once.
- **Public registration was removed.** Breeze ships a `/register` route; Section 9 makes user creation admin-only, so leaving it would have let anyone reaching the shop's URL create an account. New staff are added at `/users`. Password reset also needs a real mail driver configured before it works — until then, an admin resets a password from the Users screen.

Resolved during design: negative customer balance (not allowed → cash refund) · negative supplier balance (not allowed → cash back; **reversed 2026-12-18** — Section 7, *Money the supplier keeps*) · roles (admin + user with per-user permissions) · walk-ins (Cash Customer) · editing rights (permission-based) · cash/till tracking (not included) · expense categories (managed list) · full returns (status `returned`, never voided).

Add new questions here as they come up during the build.
