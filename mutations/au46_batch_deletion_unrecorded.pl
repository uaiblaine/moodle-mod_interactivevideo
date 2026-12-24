# AU46_BATCH_DELETION_UNRECORDED: a batch deletion raises no event.
BEGIN {
    $from = q~            \mod_interactivevideo\event\progress_deleted::create([
                'objectid' => $recordid,
                'context' => $context,
                'relateduserid' => $owner,
            ])->trigger();
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
