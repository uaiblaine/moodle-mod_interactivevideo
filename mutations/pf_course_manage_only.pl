# PF_COURSE_MANAGE_ONLY: a user who may add the activity but not manage the course settings is refused the defaults.
BEGIN {
    $from = q~['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance']~;
    $to = q~['mod/interactivevideo:manage']~;
}
s/\Q$from\E/$to/;
