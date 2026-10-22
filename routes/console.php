<?php

use Illuminate\Support\Facades\Schedule;

// A PENDING transfer left un-swept means the sender never learns their money
// was never committed. Ledger invariant 6 in docs/01-DATABASE-SCHEMA.md §8.
Schedule::command('transfers:expire-stale')->everyFifteenMinutes()->withoutOverlapping();

/*
 * The 24-hour warning before the above expires anything.
 *
 * Hourly, matching the one-hour window the command queries — running it more
 * often would just find the same rows, and `expiry_warned_at` would reject
 * them. `withoutOverlapping` because a slow run must not double up.
 */
Schedule::command('transfers:notify-expiring')->hourly()->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Billing
|--------------------------------------------------------------------------
|
| Times are IST (config/app.php timezone), chosen so the noisy jobs run when
| almost nobody is using the product.
|
| Every one of these is `withoutOverlapping()`. A reconcile sweep that takes
| longer than an hour would otherwise stack a second copy on top of the first
| and both would fight over the same rows.
*/

// Every ten minutes: webhooks that reached us and were stored but never
// applied — worker down, job killed by a deploy, five failed attempts. Razorpay
// will not resend these; from its side delivery succeeded.
Schedule::command('billing:replay-webhooks')
    ->everyTenMinutes()
    ->withoutOverlapping();

// Hourly: catch dropped renewal webhooks quickly. Narrow by default — only
// subscriptions whose period or next charge has passed, or that are past due.
// Recovers missed charges (payment, invoice, receipt) through the same
// engine as `billing:renew`, and never sends customers anything.
Schedule::command('billing:reconcile')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Nightly full sweep. Slower and broader; the hourly pass is the fast path and
// this is the one that actually guarantees nothing drifts indefinitely.
Schedule::command('billing:reconcile --all --limit=5000')
    ->dailyAt('03:30')
    ->withoutOverlapping();

// Once a day only. Dunning stages are derived from the grace window rather
// than a counter, so running more often would send the same email repeatedly.
// 10:00 IST because a payment reminder that lands at 3am gets ignored.
Schedule::command('billing:dunning')->dailyAt('10:00')->withoutOverlapping();

// Trials have no gateway subscription, so nothing external ever tells us one
// ended — this command is the only thing that closes them.
Schedule::command('billing:expire-trials')->dailyAt('00:15')->withoutOverlapping();

// Expired export files deleted daily. An abandoned export is otherwise a
// permanent, downloadable copy of someone's complete finances sitting on disk.
Schedule::command('exports:purge-expired')->dailyAt('02:00')->withoutOverlapping();

Schedule::command('media:delete-temp-files')->daily();
Schedule::command('telescope:prune --hours=24')->daily();
Schedule::command('pulse:purge')->daily();

// To permanently delete soft-deleted records after X days
/*
 * The deletion promise.
 *
 * `AccountDeletionController` tells the customer their account is erased after
 * 30 days. This is what does it — and until it was scheduled, nothing did.
 *
 * 03:30, after the export purge and before the working day: it is a long
 * transaction per account and there is no reason for it to contend with real
 * traffic. `withoutOverlapping` because a slow night must not start a second
 * pass over the same accounts.
 */
Schedule::command('accounts:purge')->dailyAt('03:30')->withoutOverlapping();

/*
 * NOT scheduled, deliberately.
 *
 * `system:hard-delete-data` force-deletes every soft-deleted row of every
 * model past a retention window — including entries somebody corrected last
 * month, which are recoverable records rather than rubbish. It is a blunt
 * instrument kept for manual use; `accounts:purge` above is the targeted one.
 */
// Schedule::command('system:hard-delete-data')->daily();
