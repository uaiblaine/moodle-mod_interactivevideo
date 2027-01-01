# ST15_staff_needs_enrolment: viewing the course without an enrolment is no way in as staff.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return is_viewing($context) || is_enrolled($context, null, '', true);~;
    $to = q~return is_enrolled($context, null, '', true);~;
}
s/\Q$from\E/$to/;
