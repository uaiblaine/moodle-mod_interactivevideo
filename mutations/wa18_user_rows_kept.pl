BEGIN {
    $from = q~'eventname' => '\core\event\user_deleted',~;
    $to = q~'eventname' => '\core\event\user_updated',~;
}
s/\Q$from\E/$to/;
