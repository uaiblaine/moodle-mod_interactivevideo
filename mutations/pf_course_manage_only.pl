# PF_COURSE_MANAGE_ONLY: a user who may add the activity but not manage the course settings is refused the defaults.
BEGIN {
    $from = q~has_any_capability(['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance'], $context)~;
    $to = q~has_any_capability(['mod/interactivevideo:manage'], $context)~;
}
s/\Q$from\E/$to/;
