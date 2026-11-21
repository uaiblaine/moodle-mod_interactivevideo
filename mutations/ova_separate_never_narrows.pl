# OVA_separate_groups_never_narrow: the group mode is not consulted.
BEGIN {
    $from = q~groups_get_activity_groupmode($this->cm) != SEPARATEGROUPS~;
    $to = q~true~;
}
s/\Q$from\E/$to/;
