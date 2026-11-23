# PF_COURSE_NO_CAPABILITY: the course defaults are served to anyone who may enter the course, a learner included.
BEGIN {
    $from = q~        if (!has_any_capability(['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance'], $context)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
