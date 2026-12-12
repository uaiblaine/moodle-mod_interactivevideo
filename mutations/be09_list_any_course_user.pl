# be09_list_any_course_user: List the library for anybody the companion admits in a course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        } else if ($context->contextlevel == CONTEXT_COURSE) {
            coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');~;
    $to = q~        } else if ($context->contextlevel == CONTEXT_COURSE) {~;
}
s/\Q$from\E/$to/;
