# OVD_counts_ignore_groups: the three counts read every enrolled user, not the viewer's groups.
BEGIN {
    $from = q~get_enrolled_sql($this->cm->context, '', $this->groupids)~;
    $to = q~get_enrolled_sql($this->cm->context)~;
}
s/\Q$from\E/$to/;
