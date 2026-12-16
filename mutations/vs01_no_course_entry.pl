# VS01_no_course_entry: a source's playback door answers without entering the activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_login(get_course((int) $cm->course), false, $cm, false, true);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
