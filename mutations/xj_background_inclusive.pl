# XJ_background_inclusive: an export at the limit goes to the background.
BEGIN {
    $from = q~return $max > 0 && report_population::count($courseid, $groupid) > $max;~;
    $to = q~return $max > 0 && report_population::count($courseid, $groupid) >= $max;~;
}
s/\Q$from\E/$to/;
