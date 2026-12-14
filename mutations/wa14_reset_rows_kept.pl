BEGIN {
    $from = q~\mod_interactivevideo\local\watch\recorder::course_cmids((int) $courseid)~;
    $to = q~[]~;
}
s/\Q$from\E/$to/;
