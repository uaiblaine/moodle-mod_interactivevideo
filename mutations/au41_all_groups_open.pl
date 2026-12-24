# AU41_ALL_GROUPS_OPEN: separate groups narrow nothing.
BEGIN {
    $from = q~groups_get_activity_groupmode($cm) != SEPARATEGROUPS~;
    $to = q~true~;
}
s/\Q$from\E/$to/;
