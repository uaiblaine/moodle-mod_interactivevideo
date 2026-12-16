# pf_course_no_capability: The course defaults are served to whoever may enter the course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \mod_interactivevideo\local\coursestaff::require_staff(
            $context,
            ['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance']
        );
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
