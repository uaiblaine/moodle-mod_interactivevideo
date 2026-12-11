# bs09_never_attached: Save without recording the upload as used (and without the companion's course check).
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\local_bunnystream\\api::attach_upload($guid, \\context_course::instance($courseid), $userid);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
