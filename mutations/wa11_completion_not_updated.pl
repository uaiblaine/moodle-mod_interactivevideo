BEGIN {
    $from = q~        $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);~;
    $to = q~        unset($completion);~;
}
s/\Q$from\E/$to/;
