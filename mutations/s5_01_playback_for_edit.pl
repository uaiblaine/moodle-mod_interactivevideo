# S501_playback_for_edit.
BEGIN {
    $from = q~$activity = activity::require_edit($cmid);~;
    $to = q~$activity = activity::require_playback($cmid);~;
}
s/\Q$from\E/$to/;
