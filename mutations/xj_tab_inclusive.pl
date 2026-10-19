# XJ_tab_inclusive: an export at the limit is built in the tab rather than streamed.
BEGIN {
    $from = q~return $max > 0 && report_population::count($courseid, $groupid) > $max;~;
    $to = q~return $max > 0 && report_population::count($courseid, $groupid) >= $max;~;
}
s/\Q$from\E/$to/;
