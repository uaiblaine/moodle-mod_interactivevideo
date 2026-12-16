# VS43_session_ungranted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!bunnystream::is_granted($stored, $activity->courseid)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
