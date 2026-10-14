# E3_preview_without_manage: Refuse preview to a holder of only the manage capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            || has_capability('mod/interactivevideo:manage', $context->get_course_context());~;
    $to = q~            ;~;
}
s/\Q$from\E/$to/;
