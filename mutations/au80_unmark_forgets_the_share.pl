# AU80_UNMARK_FORGETS_THE_SHARE: An un-mark forgets what share a teacher's XP was.
BEGIN {
    $from = q~'overriddenPercent' => $keptshare,~;
    $to = q~'overriddenPercent' => null,~;
}
s/\Q$from\E/$to/;
