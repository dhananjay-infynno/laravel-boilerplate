<?php

declare(strict_types=1);

return [

    'queued' => 'Your export is being prepared. We will let you know when it is ready.',
    'not_ready' => 'That export is not ready yet.',
    'expired' => 'That export has expired. Please request a new one.',
    'flushed' => 'Your entries have been cleared. Account balances have been carried forward.',

    'mail' => [
        'ready_subject' => 'Your FinTrack export is ready',
        'ready_line' => 'Your export is ready to download — :rows entries.',
        'expiry' => 'The download link is available for 7 days.',
        'action' => 'Download export',

        'failed_subject' => 'We could not prepare your FinTrack export',
        'failed_line' => 'Something went wrong while preparing your export, so it did not complete.',
        // Said explicitly: someone who exported in order to clear their ledger
        // needs to know nothing was deleted.
        'failed_reassurance' => 'Nothing has been changed or deleted. Please try again, and contact us if it keeps failing.',
    ],

    /*
     * Flush refusals.
     *
     * Each names the exact problem and the exact next step. "Flush not allowed"
     * on its own leaves someone stuck with no idea what to do, and this is the
     * one operation where being stuck is much better than guessing.
     */
    'refused' => [
        'export_not_found' => 'We could not find that export.',
        'export_incomplete' => 'That export has not finished yet. Wait for it to complete, download it, and then try again.',
        'export_file_missing' => 'That export file is no longer available. Please create a new export before clearing your entries.',
        'export_partial' => 'That export only covers part of your ledger. Clearing entries needs a full export — one with no date or account filter — so nothing is deleted that was never saved.',
        'entries_added_since_export' => 'You have added entries since that export was created, and they are not in the file. Please export again before clearing.',
    ],

];
