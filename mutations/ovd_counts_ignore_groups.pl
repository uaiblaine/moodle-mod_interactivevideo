# OVD_counts_ignore_groups: the three counts read the whole activity.
BEGIN {
    $from = q~if ($this->groupids !== null) {
            if (!$this->groupids) {~;
    $to = q~if (false) {
            if (!$this->groupids) {~;
}
s/\Q$from\E/$to/;
