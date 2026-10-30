# PU_SAVE_ANNOUNCES_NOTHING: a committed save no longer triggers progress_updated.
BEGIN {
    $from = q~        \mod_interactivevideo\event\progress_updated::create([
            'objectid' => (int) $record->id,
            'context' => $modulecontext,
            'relateduserid' => (int) $userid,
            'other' => ['itemid' => (int) $completion->id, 'xp' => (float) $record->xp],
        ])->trigger();
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
