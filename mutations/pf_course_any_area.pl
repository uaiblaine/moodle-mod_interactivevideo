# PF_COURSE_ANY_AREA: at course level every area is served, the activity's and the log areas included.
BEGIN {
    $from = q~        if (!in_array($filearea, ['posterimage', 'endscreentext'], true)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
