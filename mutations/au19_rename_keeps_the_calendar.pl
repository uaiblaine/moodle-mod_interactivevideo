# AU19_RENAME_KEEPS_THE_CALENDAR: a rename leaves the calendar with the old name.
BEGIN {
    $from = q~            course_module_update_calendar_events('interactivevideo', $instance, $cm);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
