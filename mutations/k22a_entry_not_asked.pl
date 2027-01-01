# K22A_entry_not_asked: the course-level rule decides on the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_login($course, false, null, false, true);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
