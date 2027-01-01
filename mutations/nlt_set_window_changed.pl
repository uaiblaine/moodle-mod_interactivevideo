# NLT_set_window_changed: A viewer may change an end that is set.
# Two substitutions: the check and the condition of the write each refuse a set end, the second for two first viewers at once.
BEGIN {
    $from = q~            (float) $current->endtime > 0
            || ~;
    $to = q~            ~;
    $fromwrite = q~ WHERE id = :id AND (endtime IS NULL OR endtime = 0)'~;
    $towrite = q~ WHERE id = :id'~;
}
s/\Q$from\E/$to/;
s/\Q$fromwrite\E/$towrite/;
