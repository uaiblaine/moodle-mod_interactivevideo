# SL_course_link_capability_only: the course navigation offers the manage page by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    if (!\\mod_interactivevideo\\local\\coursestaff::is_staff($context, 'mod/interactivevideo:manage')) {~;
    $to = q~    if (!has_capability('mod/interactivevideo:manage', $context)) {~;
}
s/\Q$from\E/$to/;
