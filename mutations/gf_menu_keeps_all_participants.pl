# GF_menu_keeps_all_participants: the report menu still offers All participants.
BEGIN {
    $from = q~groups_print_activity_menu($cm, $PAGE->url, true, true);~;
    $to = q~groups_print_activity_menu($cm, $PAGE->url, true);~;
}
s/\Q$from\E/$to/;
