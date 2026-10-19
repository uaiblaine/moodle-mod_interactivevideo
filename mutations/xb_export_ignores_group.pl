# XB_export_ignores_group: a group's export holds everyone.
BEGIN {
    $from = q~if ($this->groupid) {
            $where~;
    $to = q~if (false) {
            $where~;
}
s/\Q$from\E/$to/;
