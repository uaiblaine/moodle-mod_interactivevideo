# K22E_taught_without_capability: "courses I teach" lists every course of an active enrolment.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (has_capability($capability, \\context_course::instance((int) $course->id), $userid)) {~;
    $to = q~            if (true) {~;
}
s/\Q$from\E/$to/;
