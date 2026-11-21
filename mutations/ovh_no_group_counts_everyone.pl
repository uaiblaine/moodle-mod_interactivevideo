# OVH_no_group_counts_everyone: a viewer in no group reaches get_enrolled_sql() with an empty list, which means all groups.
BEGIN {
    $from = q~} else if (!$this->groupids) {~;
    $to = q~} else if (false) {~;
}
s/\Q$from\E/$to/;
