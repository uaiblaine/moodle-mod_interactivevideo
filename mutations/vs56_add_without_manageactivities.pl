# VS56_add_without_manageactivities: the door of a new activity asks :addinstance alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_capability('moodle/course:manageactivities', $context);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
