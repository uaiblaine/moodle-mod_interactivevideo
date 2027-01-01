# PB03_poster_open: The poster is served without a session.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            interactivevideo_require_poster_access($course, $cm, $context);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
