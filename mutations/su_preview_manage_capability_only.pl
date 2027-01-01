# SU_preview_manage_capability_only: preview is granted on the course's manage capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            || \\mod_interactivevideo\\local\\coursestaff::is_staff($context->get_course_context(), 'mod/interactivevideo:manage');~;
    $to = q~            || has_capability('mod/interactivevideo:manage', $context->get_course_context());~;
}
s/\Q$from\E/$to/;
