# VS57_form_without_manageactivities: the form of a new activity asks :addinstance alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return has_capability('moodle/course:manageactivities', $context) ? $context : null;~;
    $to = q~return $context;~;
}
s/\Q$from\E/$to/;
