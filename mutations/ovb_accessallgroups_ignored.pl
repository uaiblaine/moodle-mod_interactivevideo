# OVB_accessallgroups_ignored: a viewer with accessallgroups is narrowed too.
BEGIN {
    $from = q~|| has_capability('moodle/site:accessallgroups', $cm->context)~;
    $to = q~|| false~;
}
s/\Q$from\E/$to/;
