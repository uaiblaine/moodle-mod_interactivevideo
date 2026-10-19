# GF_menu_keeps_all_participants: the report page never switches to server-side paging above the limit.
BEGIN {
    $from = q~$servermode = \mod_interactivevideo\local\report_population::too_large((int) $course->id, $group);~;
    $to = q~$servermode = false;~;
}
s/\Q$from\E/$to/;
