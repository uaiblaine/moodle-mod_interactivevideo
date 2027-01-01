# PF_COURSE_NO_CAPABILITY: the course defaults are served to anyone who may enter the course, a learner included.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff(
            $context,
            ['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance']
        );
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
